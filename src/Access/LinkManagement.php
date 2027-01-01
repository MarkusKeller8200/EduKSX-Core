<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\AccountLifecycle;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\FederatedSessions;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationAudit;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\LinkRequests;
use EduKSX\Core\Federation\LocalExit;
use EduKSX\Core\Federation\ManagesIdentityLinks;
use EduKSX\Core\Federation\ModeAccounts;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Federation\RedirectsLinks;
use EduKSX\Core\Federation\RetiresAccounts;
use EduKSX\Core\Security\PseudonymousKey;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

/**
 * Verknüpfungen lösen und nach dem Lösen wieder freigeben (KONZEPT-ANMELDUNG §4a, VK4 bis VK12; #453). Seite und Knopf
 * liefert das Modul; es setzt dafür am `AccountResolver` zusätzlich {@see ManagesIdentityLinks} um.
 *
 * - {@see unlinkOwn()}: die Person selbst, nur solange ihr ein anderer Anmeldeweg bleibt.
 * - {@see links()}, {@see unlinkFor()}, {@see release()}: die Kontoverwaltung, mit frischem zweitem Faktor und nie am eigenen
 *   Konto. Nach ihrem Lösen verknüpft die Person erst wieder nach der Freigabe ({@see RELEASE_DAYS} Tage gültig).
 * - {@see unlinkAfterChange()}: das Modul, wenn die Verwaltung oder ein Befehl auf dem Server etwas am Konto ändert, das neu klärt,
 *   wem es gehört, z. B. E-Mail-Adresse, zweiter Faktor oder Anmeldeweg (VK14; #477, #497).
 * - {@see linkRequest()}, {@see confirmLink()}, {@see allowNewAccount()}: eine weitere Person der Kontoverwaltung, wenn die Person ihr
 *   bisheriges Konto nach der Freigabe nicht selbst bestätigen kann und ihr den Code der Anfrage nennt (VK4 b; #500).
 * - {@see releaseTo()}, {@see agreeToTarget()}: zwei Personen, wenn die Identität irrtümlich mit dem falschen Konto verknüpft war (VK4 d).
 * - {@see ambiguous()}, {@see clarify()}: Konten mit mehreren Verknüpfungen zum selben Anbieter aus der Zeit vor #453. Sie
 *   ruhen, bis die Kontoverwaltung mit der Person geklärt hat, welche gilt, und die übrigen gelöst hat (VK8). Hat der Anbieter
 *   inzwischen eine gelöscht, ruht das Konto weiter, bis sie die verbliebene ausdrücklich bestätigt oder löst (VK10).
 *
 * Lösen beendet Claims, Sitzungen und «Angemeldet bleiben» aus dem Anbieter. Mit `eduksx.federation.backchannel_logout`
 * erkennt der Core die Sitzungen selbst; sonst beendet sie nur das Modul (`endingLink()`). Kann es niemand, wird nicht
 * gelöst (`not_configured`). Alles steht im Sicherheitsprotokoll, nie mit der Kennung der Identität (VK7). Fehler: {@see FederationFailed} mit festem Code.
 *
 * @experimental
 */
final class LinkManagement
{
    /** So lange gilt die Freigabe zum neuen Verknüpfen (VK4). */
    public const RELEASE_DAYS = 7;

    /** Anlass: Die Kontoverwaltung hat die E-Mail-Adresse geändert (VK14). */
    public const EMAIL_CHANGED = 'email_changed';

    /** Anlass: Der zweite Faktor wurde zurückgesetzt (VK14). */
    public const SECOND_FACTOR_RESET = 'second_factor_reset';

    /** Anlass: Die Kontoverwaltung hat das Konto auf Passwort umgestellt; braucht eine Geschäftsnummer (VK14 a). */
    public const PASSWORD_LOGIN = 'password_login';

    /** Anlass: Die Kontoverwaltung behält ein Konto, das Ident als gelöscht meldet (VK14 c). */
    public const KEPT = 'kept';

    /** Abschliessend; weitere Anlässe brauchen einen Entscheid im Konzept. */
    public const CAUSES = [self::EMAIL_CHANGED, self::SECOND_FACTOR_RESET, self::PASSWORD_LOGIN, self::KEPT];

    /** Zusätzliche Anlässe einzelner Module (`eduksx.module`), im Konzept genannt und ebenso abschliessend (VK14 b). */
    public const MODULE_CAUSES = [
        'registry' => ['municipality_changed', 'primary_administration_changed'],
    ];

    private const ATTEMPTS = 5;

    /**
     * Eigene Verknüpfung lösen (VK5). Als Bestätigung gilt eine frische Bestätigung mit dem zweiten Faktor
     * ({@see StepUp::isFresh()}) oder das Passwort, bei Verwaltungsrechten zusätzlich der zweite Faktor.
     *
     * @throws FederationFailed `unlink_by_management`, wenn nur die Kontoverwaltung lösen darf; `unlink_refused` bei
     *                          falscher Bestätigung, zu vielen Versuchen oder ohne Verknüpfung
     */
    public static function unlinkOwn(Request $request, string $provider, #[\SensitiveParameter] ?string $password = null, #[\SensitiveParameter] ?string $code = null): void
    {
        $accounts = self::accounts();
        $account = self::current($accounts);
        $accountId = (string) $account->getAuthIdentifier();
        $issuer = self::issuerOf($provider, $accountId);
        if (! StepUp::isFresh($request) && ! self::confirmed($accounts, $account, $password, $code)) {
            self::refuse($provider, $accountId, $accountId, 'unlink_refused', 'self');
        }
        if ($issuer === null || AuthMode::current() === 'federated' || IdentityLinks::ambiguous($issuer, $accountId) || ! $accounts->hasOtherLogin($account, $provider)) {
            self::refuse($provider, $accountId, $accountId, 'unlink_by_management', 'self');
        }
        $row = DB::table(Federation::TABLE)->where('issuer', $issuer)->where('account_id', $accountId)->first();
        if ($row === null) {
            self::refuse($provider, $accountId, $accountId, 'unlink_refused', 'self');
        }
        $current = $request->hasSession() && $request->session()->get(Federation::SESSION_PROVIDER) === $provider;
        if ($current) {
            IdentClaims::forget($request);   // zuerst: Nur mit dem Griff dieser Sitzung lässt sich das Refresh-Token widerrufen
        }
        self::remove($row, $provider, 'self', new Actor('user', $accountId), $accounts);
    }

    /**
     * Verknüpfungen eines Kontos für die Kontoverwaltung, ohne Kennung der Identität. Nicht speichern und nicht
     * exportieren (VK9).
     *
     * @return list<array{id: string, provider: ?string, linked_at: string}>
     */
    public static function links(Request $request, string $accountId): array
    {
        [$accounts, $manager] = self::manager($request);
        self::managed($accounts, $manager, $accountId, null);

        return array_values(DB::table(Federation::TABLE)->where('account_id', $accountId)->orderBy('linked_at')->orderBy('id')->get(['id', 'issuer', 'linked_at'])
            ->map(fn (stdClass $row): array => ['id' => (string) $row->id, 'provider' => self::providerOf((string) $row->issuer), 'linked_at' => (string) $row->linked_at])->all());
    }

    /**
     * Verknüpfung einer anderen Person lösen (VK5, VK6); `$linkId` aus {@see links()}. Bleibt dem Konto kein anderer zulässiger
     * Anmeldeweg, stellt die Kontoverwaltung zuerst einen her, z. B. mit dem Umstellen auf Passwort ({@see PASSWORD_LOGIN}); sperren
     * und Sitzungen beenden bleibt sofort möglich. Ausgenommen sind ruhende Konten (VK8, VK10): Dort klärt das Lösen, wem das Konto gehört.
     *
     * @throws FederationFailed `unlink_no_other_login`, `unlink_refused`, `not_configured`
     */
    public static function unlinkFor(Request $request, string $linkId): void
    {
        [$accounts, $manager] = self::manager($request);
        $row = Str::isUuid($linkId) ? DB::table(Federation::TABLE)->where('id', strtolower($linkId))->first() : null;
        if ($row === null) {
            throw FederationFailed::because('unlink_refused');
        }
        $provider = self::providerOf((string) $row->issuer);
        $account = self::managed($accounts, $manager, (string) $row->account_id, $provider);
        if ($provider !== null && ! IdentityLinks::ambiguous((string) $row->issuer, (string) $row->account_id) && ! $accounts->hasOtherLogin($account, $provider)) {
            self::refuse($provider, (string) $row->account_id, (string) $manager->getAuthIdentifier(), 'unlink_no_other_login', 'management');
        }
        self::remove($row, $provider, 'management', new Actor('user', (string) $manager->getAuthIdentifier()), $accounts);
        rescue(fn () => $accounts->linkChanged($account, (string) $provider, 'unlinked'));
    }

    /**
     * Alle Verknüpfungen eines Kontos lösen, weil sich etwas am Konto geändert hat (VK14; #477). Ohne eigene Bestätigung: Das
     * Modul sichert die Änderung selbst ab, nie schwächer als hier beim Lösen (frischer zweiter Faktor, Recht zur
     * Kontoverwaltung, nie am eigenen Konto), und ruft dies in derselben Transaktion auf:
     *
     *     DB::transaction(function () use ($konto, $verwaltung, $adresse): void {
     *         $konto->update(['email' => $adresse]);
     *         LinkManagement::unlinkAfterChange($konto->id, LinkManagement::EMAIL_CHANGED, $verwaltung->id);
     *     });
     *
     * Alles oder nichts. Danach verknüpft die Person erst nach der Freigabe neu, auch wenn vorher schon eine bestand; wer die
     * Änderung ausgelöst hat, gibt nicht selbst frei (`release_by_other`). Nach dem Abschluss ruft der Core `linkChanged()` auf.
     * Ändert sich die E-Mail-Adresse, benachrichtigt das Modul zusätzlich die bisherige Adresse; nur es kennt sie.
     * Beim Umstellen auf Passwort ({@see PASSWORD_LOGIN}) muss `hasOtherLogin()` danach zutreffen, sonst bleibt alles, wie es war.
     * Behält die Kontoverwaltung ein Konto, das Ident als gelöscht meldet ({@see KEPT}), hebt das Modul danach in derselben
     * Transaktion auch den Vermerk des Bestandsabgleichs auf (`IdentReconciliation::forgetAccount()`).
     * Besteht nur noch die Sperre, wird die Änderung dort vermerkt; ohne Verknüpfung und ohne Sperre geschieht nichts.
     *
     * @param  string  $cause  {@see CAUSES} oder ein Anlass dieses Moduls aus {@see MODULE_CAUSES}
     * @param  string  $actorId  Konto der handelnden Person, auch bei einem Befehl auf dem Server
     * @param  string|null  $serverReference  nur bei einem Befehl auf dem Server und dort Pflicht: Geschäftsnummer, ohne Namen
     * @param  bool  $sessionsEnded  Das Modul hat in derselben Transaktion schon alle Sitzungen des Kontos beendet; nötig, wenn der
     *                               Anbieter nicht mehr eingerichtet ist
     * @param  string|null  $reference  Geschäftsnummer der Änderung durch die Kontoverwaltung, ohne Namen; Pflicht bei {@see PASSWORD_LOGIN}
     * @return int Anzahl der gelösten Verknüpfungen
     *
     * @throws FederationFailed `unlink_no_other_login` beim Umstellen, `unlink_refused` am eigenen, unbekannten oder nicht verwalteten Konto; `not_configured`, wenn
     *                          niemand die Sitzungen beenden kann
     * @throws InvalidArgumentException bei einem anderen Anlass oder einer ungültigen Geschäftsnummer
     */
    public static function unlinkAfterChange(string $accountId, string $cause, string $actorId, ?string $serverReference = null, bool $sessionsEnded = false, ?string $reference = null): int
    {
        $module = config('eduksx.module');
        $causes = [...self::CAUSES, ...(is_string($module) ? self::MODULE_CAUSES[$module] ?? [] : [])];
        if (! in_array($cause, $causes, true)) {
            throw new InvalidArgumentException('Verknüpfung lösen: nur die Anlässe '.implode(', ', $causes).' (VK14).');
        }
        if ($serverReference !== null && $reference !== null) {
            throw new InvalidArgumentException('Verknüpfung lösen: nur eine Geschäftsnummer, auf dem Server serverReference.');
        }
        $number = $serverReference ?? $reference;
        if ($cause === self::PASSWORD_LOGIN && $number === null) {
            throw new InvalidArgumentException('Verknüpfung lösen beim Umstellen auf Passwort: Geschäftsnummer fehlt (VK14 a).');
        }
        if ($number !== null && preg_match(RoleRequest::REFERENCE_PATTERN, $number) !== 1) {
            throw new InvalidArgumentException('Verknüpfung lösen: Geschäftsnummer aus Buchstaben, Ziffern, Punkt, Schrägstrich und Bindestrich, höchstens 50 Zeichen, ohne Namen.');
        }
        $accounts = self::accounts();
        $account = $accounts->find($accountId);
        $actor = $accounts->find($actorId);
        $by = $serverReference === null ? 'management' : 'operator';
        if ($account === null || $actor === null) {
            throw FederationFailed::because('unlink_refused');   // ohne Eintrag: Die Angabe könnte eine Adresse statt einer ID sein (VK7)
        }
        if (strtolower($accountId) === strtolower($actorId) || $accounts->isLocked($actor) || ($by === 'management' && ! $accounts->mayManageLinks($actor, $account))) {
            self::refuse(null, $accountId, $actorId, 'unlink_refused', $by);
        }
        $extra = ['cause' => $cause] + ($number !== null ? ['reference' => $number] : []);
        $person = new Actor($by === 'operator' ? 'console' : 'user', $actorId);

        return DB::transaction(function () use ($accounts, $accountId, $actorId, $by, $extra, $person, $sessionsEnded, $cause): int {
            $blocks = IdentityLinks::blocks($accountId);
            $rows = DB::table(Federation::TABLE)->where('account_id', $accountId)->orderBy('linked_at')->orderBy('id')->lockForUpdate()->get();
            foreach ($rows as $row) {
                $key = self::providerOf((string) $row->issuer);
                $current = $cause === self::PASSWORD_LOGIN && $key !== null ? $accounts->find($accountId) : null;
                if ($current !== null && ! $accounts->hasOtherLogin($current, $key)) {
                    self::refuse($key, $accountId, $actorId, 'unlink_no_other_login', $by);   // der Modus lässt den Weg nicht zu (VK5)
                }
                self::remove($row, self::providerOf((string) $row->issuer), $by, $person, $accounts, $sessionsEnded, $extra);
                IdentityLinks::block((string) $row->issuer, $accountId, $actorId, (string) $row->subject, involved: [$actorId]);
            }
            $issuers = array_values(array_unique($rows->map(fn (stdClass $row): string => (string) $row->issuer)->all()));
            // auch bestehende Sperren: Wer das Konto seither ändert, gibt es ebenfalls nicht frei
            foreach (array_diff(array_map(strval(...), array_keys($blocks)), $issuers) as $issuer) {
                IdentityLinks::block($issuer, $accountId, $actorId, involved: [$actorId]);
            }
            $withdrawn = array_diff(array_map(strval(...), array_keys(array_filter($blocks))), $issuers);
            foreach ($withdrawn as $issuer) {
                FederationAudit::link('identity.release_withdrawn', self::providerOf($issuer), $accountId, $person, $by, $extra);
            }
            if ($cause === self::KEPT) {
                FederationAudit::link('identity.account_kept', null, $accountId, $person, $by, $extra);   // auch ohne Verknüpfung (VK14 c)
            }
            $providers = array_unique(array_map(fn (string $issuer): string => (string) self::providerOf($issuer), $issuers));
            DB::afterCommit(function () use ($accounts, $accountId, $providers): void {
                foreach ($providers as $provider) {
                    rescue(function () use ($accounts, $accountId, $provider): void {
                        $account = $accounts->find($accountId);
                        if ($account !== null) {
                            $accounts->linkChanged($account, $provider, 'unlinked');
                        }
                    });
                }
            });

            return $rows->count();
        });
    }

    /** Nach dem Lösen durch die Kontoverwaltung eine neue Verknüpfung befristet freigeben (VK4), nie durch die Person, deren Änderung am Konto sie gelöst hat (VK14). */
    public static function release(Request $request, string $accountId, string $provider): void
    {
        self::releaseAccount($request, $accountId, $provider, null);
    }

    /**
     * Die Identität war irrtümlich mit dem falschen Konto verknüpft (VK4 d, #500): befristet für ein anderes bestehendes Konto freigeben. Eine
     * zweite Person stimmt genau diesem Konto zu ({@see agreeToTarget()}), danach bestätigt es die Person selbst wie jede erste
     * Verknüpfung. Das bisherige Konto bleibt gesperrt, bis es mit {@see release()} für seine Person freigegeben wird.
     *
     * @throws FederationFailed `link_target_refused`, wenn das Zielkonto nicht zulässig ist; `not_configured` ohne {@see RedirectsLinks}
     */
    public static function releaseTo(Request $request, string $accountId, string $provider, string $targetAccountId): void
    {
        self::releaseAccount($request, $accountId, $provider, $targetAccountId);
    }

    private static function releaseAccount(Request $request, string $accountId, string $provider, ?string $targetId): void
    {
        [$accounts, $manager] = self::manager($request);
        $account = self::managed($accounts, $manager, $accountId, $provider);
        if ($targetId !== null) {
            $targetId = (string) self::target($accounts, $manager, $account, $targetId, $provider, [])->getAuthIdentifier();
        }
        try {
            $released = IdentityLinks::release(self::issuer($provider), $accountId, CarbonImmutable::now()->addDays(self::RELEASE_DAYS), (string) $manager->getAuthIdentifier(), $targetId);
        } catch (FederationFailed $e) {
            self::refuse($provider, $accountId, (string) $manager->getAuthIdentifier(), $e->reason, 'management');
        }
        if (! $released) {
            throw FederationFailed::because('unlink_refused');   // nichts gesperrt
        }
        if ($targetId !== null) {
            $case = ['case' => IdentityLinks::releaseFor(self::issuer($provider), $accountId)['case'] ?? ''];
            foreach ([$accountId, $targetId] as $id) {
                FederationAudit::link('identity.redirect_released', $provider, $id, new Actor('user', (string) $manager->getAuthIdentifier()), 'management', $case);
            }

            return;   // benachrichtigt wird mit der Zustimmung
        }
        FederationAudit::link('identity.relink_released', $provider, $accountId, new Actor('user', (string) $manager->getAuthIdentifier()), 'management');
        rescue(fn () => $accounts->linkChanged($account, $provider, 'released'));
    }

    /**
     * Anfrage zu einem Code ansehen, bevor entschieden wird (VK4 b, #500). `previous`: Die Anfrage kommt von der Identität, die von diesem
     * Konto gelöst wurde. Sonst ist es eine andere, z. B. nach einem neuen Konto in Ident; dann die Person besonders sorgfältig prüfen.
     *
     * `own_login`: Das Konto hat ein eigenes Anmeldemittel; dann bestätigt die Person selbst, {@see confirmLink()} weist ab.
     * `target`: Die Freigabe gilt nur für dieses andere Konto (VK4 d), dann entscheidet {@see agreeToTarget()}.
     *
     * @return array{previous: bool, own_login: bool, target: string|null, requested_at: string, expires_at: string}
     *
     * @throws FederationFailed wie {@see confirmLink()}
     */
    public static function linkRequest(Request $request, string $accountId, string $provider, #[\SensitiveParameter] string $code): array
    {
        return DB::transaction(function () use ($request, $accountId, $provider, $code): array {
            [$accounts, $account, , $row, $release, $previous] = self::requested($request, $accountId, $provider, $code);

            return ['previous' => $previous, 'own_login' => $accounts->hasOtherLogin($account, $provider), 'target' => $release['target'], 'requested_at' => (string) $row->requested_at,
                'expires_at' => CarbonImmutable::parse((string) $row->expires_at)->min($release['released_until'])->toDateTimeString()];
        });
    }

    /**
     * Verknüpfung mit dem bisherigen Konto anstelle der Person bestätigen (VK4 b, #500). Wer das tut, hat die Identität der Person ausserhalb des
     * Systems geprüft. Wirksam mit ihrer nächsten Anmeldung über den Anbieter, solange die Freigabe gilt.
     *
     * @param  bool  $otherIdentity  ausdrücklich auch, wenn die Anfrage nicht von der gelösten Identität kommt ({@see linkRequest()})
     *
     * @throws FederationFailed `link_request_unknown` bei unbekanntem oder abgelaufenem Code, ohne gültige Freigabe oder nach zu vielen Versuchen;
     *                          `confirm_by_other`, wenn diese Person gelöst, den Anlass ausgelöst oder freigegeben hat;
     *                          `confirm_by_person`, wenn das Konto ein eigenes Anmeldemittel hat: Dann bestätigt es die Person selbst;
     *                          `link_request_other_identity`; `unlink_refused` am eigenen oder nicht verwalteten Konto; `step_up_failed`
     */
    public static function confirmLink(Request $request, string $accountId, string $provider, #[\SensitiveParameter] string $code, bool $otherIdentity = false): void
    {
        self::decide($request, $accountId, $provider, $code, LinkRequests::ACCOUNT, $otherIdentity);
    }

    /**
     * Ausdrücklich ein neues Konto für diese Identität freigeben (VK4 a und b, #500). Es entsteht mit der nächsten Anmeldung nach den Regeln
     * des Moduls. Das bisherige bleibt gesperrt; das Modul prüft und löscht es ({@see RetiresAccounts}), Rechte gehen nicht über.
     *
     * @throws FederationFailed wie {@see confirmLink()}; `not_configured` ohne {@see RetiresAccounts}
     */
    public static function allowNewAccount(Request $request, string $accountId, string $provider, #[\SensitiveParameter] string $code): void
    {
        self::decide($request, $accountId, $provider, $code, LinkRequests::NEW_ACCOUNT, false);
    }

    /**
     * Der Freigabe für ein anderes bestehendes Konto zustimmen (VK4 d, #500), nie durch die Person, die sie erteilt hat. `$targetAccountId` ist
     * das Konto aus {@see linkRequest()}; ein anderes wird abgewiesen.
     *
     * @throws FederationFailed wie {@see confirmLink()}; `link_target_refused`, wenn das Konto nicht oder nicht mehr zulässig ist
     */
    public static function agreeToTarget(Request $request, string $accountId, string $provider, #[\SensitiveParameter] string $code, string $targetAccountId): void
    {
        [$accounts, $account, $target] = DB::transaction(function () use ($request, $accountId, $provider, $code, $targetAccountId): array {
            [$accounts, $account, $managerId, $row, $release, $previous] = self::requested($request, $accountId, $provider, $code);
            if (! $previous) {
                throw FederationFailed::because('link_request_other_identity');
            }
            if ($release['target'] === null || strtolower($release['target']) !== strtolower($targetAccountId)) {
                self::refuse($provider, $accountId, $managerId, 'link_target_refused', 'management');
            }
            $target = self::target($accounts, self::current($accounts), $account, $release['target'], $provider, $release['involved'] ?? []);
            LinkRequests::decide((string) $row->id, $accountId, LinkRequests::OTHER_ACCOUNT, $release['released_until'], $release['target']);
            foreach ([$accountId, $release['target']] as $id) {
                FederationAudit::link('identity.redirect_agreed', $provider, $id, new Actor('user', $managerId), 'management', ['case' => $release['case']]);
            }

            return [$accounts, $account, $target];
        });
        rescue(fn () => $accounts->linkChanged($account, $provider, 'corrected'));
        rescue(fn () => $accounts->linkChanged($target, $provider, 'target'));
    }

    /**
     * Zulässiges anderes Konto (VK4 d), sonst `link_target_refused` ohne Angabe, woran es liegt.
     *
     * @param  list<string>  $involved  Personen, die gelöst oder freigegeben haben: nie ihr eigenes Konto
     */
    private static function target(AccountResolver&ManagesIdentityLinks $accounts, Authenticatable $manager, Authenticatable $account, string $targetId, string $provider, array $involved): Authenticatable
    {
        if (! $accounts instanceof RedirectsLinks) {
            throw FederationFailed::because('not_configured');
        }
        $managerId = (string) $manager->getAuthIdentifier();
        $accountId = (string) $account->getAuthIdentifier();
        $target = $accounts->find($targetId);
        $id = $target === null ? '' : (string) $target->getAuthIdentifier();
        if ($target === null || in_array(strtolower($id), [strtolower($managerId), strtolower($accountId), ...$involved], true) || ! $accounts->mayManageLinks($manager, $target)
            || $accounts->isLocked($target) || ($accounts instanceof ModeAccounts && $accounts->isEmergency($target)) || ! $accounts->hasOtherLogin($target, $provider)
            || IdentityLinks::linkedTo(self::issuer($provider), $id) || ! $accounts->mayRedirectLink($account, $target)) {
            self::refuse($provider, $accountId, $managerId, 'link_target_refused', 'management');
        }

        return $target;
    }

    /** @param  LinkRequests::ACCOUNT|LinkRequests::NEW_ACCOUNT  $decision */
    private static function decide(Request $request, string $accountId, string $provider, #[\SensitiveParameter] string $code, string $decision, bool $otherIdentity): void
    {
        [$accounts, $account] = DB::transaction(function () use ($request, $accountId, $provider, $code, $decision, $otherIdentity): array {
            [$accounts, $account, $managerId, $row, $release, $previous] = self::requested($request, $accountId, $provider, $code);
            if ($decision === LinkRequests::NEW_ACCOUNT && ! $accounts instanceof RetiresAccounts) {
                throw FederationFailed::because('not_configured');
            }
            if ($release['target'] !== null) {
                self::refuse($provider, $accountId, $managerId, 'link_target_refused', 'management');   // nur für das andere Konto freigegeben (VK4 d)
            }
            if ($decision === LinkRequests::ACCOUNT && $accounts->hasOtherLogin($account, $provider)) {
                self::refuse($provider, $accountId, $managerId, 'confirm_by_person', 'management');   // nur ohne eigenes Anmeldemittel (VK4 b)
            }
            if (! $previous && ! $otherIdentity) {
                throw FederationFailed::because('link_request_other_identity');
            }
            LinkRequests::decide((string) $row->id, $accountId, $decision, $release['released_until']);
            if ($decision === LinkRequests::NEW_ACCOUNT) {
                IdentityLinks::endRelease(self::issuer($provider), $accountId);
            }
            FederationAudit::link($decision === LinkRequests::ACCOUNT ? 'identity.link_confirmed' : 'identity.new_account_allowed', $provider, $accountId, new Actor('user', $managerId), 'management', $previous ? [] : ['cause' => 'other_identity']);

            return [$accounts, $account];
        });
        rescue(fn () => $accounts->linkChanged($account, $provider, $decision === LinkRequests::ACCOUNT ? 'confirmed' : 'new_account'));
    }

    /**
     * Kann die angemeldete Person bei diesem Konto anstelle der Person entscheiden ({@see confirmLink()}, {@see allowNewAccount()},
     * {@see agreeToTarget()})? Nein ohne gültige Freigabe; wenn sie gelöst, freigegeben oder Schritt 2 des Bestandsabgleichs bestätigt
     * hat; und für alle, wenn sich nicht feststellen lässt, wer das war (Architektur VK4 b und h). Für die Anzeige: Entschieden wird
     * beim Schritt selbst.
     */
    public static function mayDecide(Request $request, string $accountId, string $provider): bool
    {
        [$accounts, $manager] = self::manager($request);
        self::managed($accounts, $manager, $accountId, $provider);
        $release = IdentityLinks::releaseFor(self::issuer($provider), $accountId);

        return $release !== null && self::uninvolved($release, (string) $manager->getAuthIdentifier());
    }

    /** @param  array{involved: list<string>|null, ...}  $release */
    private static function uninvolved(array $release, string $managerId): bool
    {
        $involved = $release['involved'];
        if ($involved === null || in_array(strtolower($managerId), $involved, true)) {
            return false;
        }

        // Personen im Betrieb stehen mit UUID; bei Konten mit anderen Kennungen lässt sich nicht feststellen, ob es dieselbe ist
        return Str::isUuid($managerId) || array_filter($involved, Str::isUuid(...)) === [];
    }

    /** @return array{0: AccountResolver&ManagesIdentityLinks, 1: Authenticatable, 2: string, 3: stdClass, 4: array{case: string, target: string|null, released_until: CarbonImmutable, involved: list<string>|null}, 5: bool} */
    private static function requested(Request $request, string $accountId, string $provider, #[\SensitiveParameter] string $code): array
    {
        [$accounts, $manager] = self::manager($request);
        $account = self::managed($accounts, $manager, $accountId, $provider);
        $managerId = (string) $manager->getAuthIdentifier();
        $issuer = self::issuer($provider);
        $release = IdentityLinks::releaseFor($issuer, $accountId);
        if ($release !== null && ! self::uninvolved($release, $managerId)) {
            self::refuse($provider, $accountId, $managerId, 'confirm_by_other', 'management');
        }
        $key = 'eduksx-federation-link-request:'.PseudonymousKey::of('eduksx-federation-link-request-tries', $managerId);
        $row = $release === null || RateLimiter::tooManyAttempts($key, self::ATTEMPTS) ? null : LinkRequests::byCode($issuer, $code);
        if ($release === null || $row === null) {
            DB::afterRollBack(fn () => RateLimiter::hit($key, 300));   // danach, sonst zählt ein Zähler in derselben Datenbank nicht
            self::refuse($provider, $accountId, $managerId, 'link_request_unknown', 'management');
        }

        return [$accounts, $account, $managerId, $row, $release, IdentityLinks::wasLinked($issuer, $accountId, (string) $row->identity_key)];
    }

    /**
     * Ein ruhendes Konto ist geklärt: Die eine verbliebene Verknüpfung gehört der Person, der das Konto gehört (VK8, VK10).
     * Nötig nur, wenn der Anbieter die übrigen gelöscht hat. Ohne Verknüpfung bleibt das Neuverknüpfen bis zur Freigabe gesperrt.
     */
    public static function clarify(Request $request, string $accountId, string $provider): void
    {
        [$accounts, $manager] = self::manager($request);
        self::managed($accounts, $manager, $accountId, $provider);
        if (! self::settle(self::issuer($provider), $accountId, 'management', new Actor('user', (string) $manager->getAuthIdentifier()))) {
            throw FederationFailed::because('unlink_refused');
        }
    }

    /**
     * Ruhende Konten, für die Kontoverwaltung: nur jene, die sie verwalten darf, und nur nach frischem Faktor. Nicht
     * speichern und nicht exportieren (VK9).
     *
     * @return list<array{account_id: string, provider: ?string, links: list<array{id: string, linked_at: string}>}>
     */
    public static function ambiguous(Request $request): array
    {
        [$accounts, $manager] = self::manager($request);

        return array_values(array_filter(self::allAmbiguous(), function (array $entry) use ($accounts, $manager): bool {
            $account = $accounts->find($entry['account_id']);

            return $account !== null && $accounts->mayManageLinks($manager, $account);
        }));
    }

    /**
     * Alle ruhenden Konten, nur interne IDs.
     *
     * @internal Prüfbefehl
     *
     * @return list<array{account_id: string, provider: ?string, links: list<array{id: string, linked_at: string}>}>
     */
    public static function allAmbiguous(): array
    {
        $pairs = DB::table(Federation::TABLE)->select('account_id', 'issuer')->groupBy('account_id', 'issuer')->havingRaw('count(*) > 1')->get();
        if (Schema::hasTable(IdentityLinks::BLOCKS)) {
            $pairs = $pairs->concat(DB::table(IdentityLinks::BLOCKS)->whereNotNull('unclear_since')->get(['account_id', 'issuer']));
        }
        $out = [];
        foreach ($pairs->unique(fn (stdClass $pair): string => $pair->account_id."\n".$pair->issuer)->sortBy('account_id') as $pair) {
            $links = DB::table(Federation::TABLE)->where('account_id', $pair->account_id)->where('issuer', $pair->issuer)->orderBy('linked_at')->orderBy('id')->get(['id', 'linked_at']);
            $out[] = [
                'account_id' => (string) $pair->account_id, 'provider' => self::providerOf((string) $pair->issuer),
                'links' => array_values($links->map(fn (stdClass $row): array => ['id' => (string) $row->id, 'linked_at' => (string) $row->linked_at])->all()),
            ];
        }

        return $out;
    }

    /**
     * Ruhendes Konto auf dem Server als geklärt vermerken; false, wenn nichts zu klären ist oder noch mehrere bestehen. Ruht
     * das Konto bei mehreren Anbietern, braucht es den Anbieter (Schlüssel oder Aussteller).
     *
     * @internal Prüfbefehl
     */
    public static function clarifyOnServer(string $accountId, ?string $provider = null): bool
    {
        if (! Schema::hasTable(IdentityLinks::BLOCKS)) {
            return false;
        }
        $issuers = DB::table(IdentityLinks::BLOCKS)->where('account_id', $accountId)->whereNotNull('unclear_since')->pluck('issuer')->map(strval(...))
            ->filter(fn (string $issuer): bool => $provider === null || $issuer === $provider || self::providerOf($issuer) === $provider)->values()->all();

        return count($issuers) === 1 && self::settle($issuers[0], $accountId, 'operator', Actor::console());
    }

    /** @param  'management'|'operator'  $by */
    private static function settle(string $issuer, string $accountId, string $by, Actor $actor): bool
    {
        return DB::transaction(function () use ($issuer, $accountId, $by, $actor): bool {
            $links = DB::table(Federation::TABLE)->where('issuer', $issuer)->where('account_id', $accountId)->lockForUpdate()->pluck('id')->all();
            if (count($links) > 1 || ! IdentityLinks::unclear($issuer, $accountId)) {
                return false;
            }
            IdentityLinks::clarify($issuer, $accountId);
            FederationAudit::link('identity.clarified', self::providerOf($issuer), $accountId, $actor, $by);

            return true;
        });
    }

    /**
     * Verknüpfung eines ruhenden Kontos auf dem Server lösen (VK8); false, wenn das Konto nicht ruht.
     *
     * @internal Prüfbefehl
     *
     * @param  bool  $sessionsEnded  der Betrieb hat die Sitzungen selbst beendet
     *
     * @throws FederationFailed `not_configured`, wenn weder Core noch Modul die Sitzungen beenden kann
     */
    public static function clear(string $linkId, bool $sessionsEnded = false): bool
    {
        $row = Str::isUuid($linkId) ? DB::table(Federation::TABLE)->where('id', strtolower($linkId))->first() : null;
        if ($row === null || ! IdentityLinks::ambiguous((string) $row->issuer, (string) $row->account_id)) {
            return false;
        }
        $accounts = Federation::accounts();
        self::remove($row, self::providerOf((string) $row->issuer), 'operator', Actor::console(), $accounts instanceof ManagesIdentityLinks ? $accounts : null, $sessionsEnded);

        return true;
    }

    /**
     * Nach dem Notausgang ohne Rückweg (AU4, #645): Verknüpfungen mit Ident eines freigegebenen Kontos auf dem Server lösen. Ohne diesen Weg
     * könnte sich niemand mehr anmelden, der es in der Oberfläche täte. Die Sitzungen hat der Notausgang beendet.
     *
     * @internal `eduksx:anmeldemodus --freigeben --verknuepfung-loesen`
     *
     * @return int Anzahl
     *
     * @throws FederationFailed `unlink_no_other_login`, wenn das Konto danach keinen Anmeldeweg hätte
     */
    public static function clearReleased(string $accountId, string $reference): int
    {
        if (! LocalExit::released($accountId)) {
            throw FederationFailed::because('unlink_refused');
        }
        $accounts = Federation::accounts();
        $links = $accounts instanceof ManagesIdentityLinks ? $accounts : null;
        $account = $accounts?->find($accountId);
        $count = 0;
        foreach (DB::table(Federation::TABLE)->where('account_id', $accountId)->orderBy('id')->get() as $row) {
            if (! IdentAccounts::isIdentIssuer((string) $row->issuer)) {
                continue;
            }
            $provider = self::providerOf((string) $row->issuer);
            if ($links !== null && $account !== null && $provider !== null && ! $links->hasOtherLogin($account, $provider)) {
                throw FederationFailed::because('unlink_no_other_login');
            }
            self::remove($row, $provider, 'operator', Actor::console(), $links, true, ['reference' => $reference]);
            $count++;
        }

        return $count;
    }

    /**
     * Ident löscht eine Identität eines ruhenden Kontos: Nur diese Verknüpfung entfällt, nie das Konto, und es ruht weiter,
     * bis es geklärt ist (VK10). False, wenn das Konto nicht ruht; dann gilt die Löschung dem Konto. Kann niemand die
     * Sitzungen aus dem Anbieter beenden, wird das Konto gesperrt; das beendet alle.
     *
     * @internal `Events\IdentAccountEvents`
     */
    public static function dropDeleted(string $issuer, string $subject, string $provider, AccountLifecycle $lifecycle): bool
    {
        $row = DB::table(Federation::TABLE)->where('issuer', $issuer)->where('subject', $subject)->first();
        if ($row === null || ! IdentityLinks::ambiguous($issuer, (string) $row->account_id)) {
            return false;
        }
        $accounts = Federation::accounts();
        $accounts = $accounts instanceof ManagesIdentityLinks ? $accounts : null;
        $lock = ! self::endsSessions($provider, $accounts);
        if ($lock) {
            $lifecycle->lock((string) $row->account_id);
            FederationAudit::lifecycle('account.locked_by_ident', $provider, 'account', (string) $row->account_id);
        }
        self::remove($row, $provider, 'provider', Actor::system(), $accounts, $lock);

        return true;
    }

    /**
     * Lösen in einer Transaktion: Scheitert das Beenden der Sitzungen, bleibt die Verknüpfung.
     *
     * @param  'self'|'management'|'operator'|'provider'  $by
     * @param  array{cause?: string, reference?: string}  $extra
     */
    private static function remove(stdClass $row, ?string $provider, string $by, Actor $actor, ?ManagesIdentityLinks $accounts, bool $sessionsEnded = false, array $extra = []): void
    {
        if (! $sessionsEnded && ! self::endsSessions($provider, $accounts)) {
            throw FederationFailed::because('not_configured');
        }
        $issuer = (string) $row->issuer;
        $accountId = (string) $row->account_id;
        DB::transaction(function () use ($row, $issuer, $accountId, $provider, $by, $actor, $accounts, $extra): void {
            $links = DB::table(Federation::TABLE)->where('issuer', $issuer)->where('account_id', $accountId)->orderBy('linked_at')->orderBy('id')->lockForUpdate()->get(['id', 'linked_at']);
            if (! IdentityLinks::drop((string) $row->id)) {
                throw FederationFailed::because('unlink_refused');   // inzwischen gelöst
            }
            if ($by === 'provider') {
                IdentityLinks::markUnclear($issuer, $accountId);
            } elseif ($by !== 'self' && $links->count() === 1) {
                IdentityLinks::block($issuer, $accountId, subject: (string) $row->subject, involved: $actor->type === 'user' && $actor->id !== null ? [$actor->id] : []);
            } elseif ($links->count() === 2) {
                IdentityLinks::clarify($issuer, $accountId);   // wer löst, hat geklärt, dass die andere gilt
            }
            IdentClaims::forgetSubject($issuer, (string) $row->subject);
            FederatedSessions::endSubject($issuer, (string) $row->subject);
            if ($provider !== null) {
                $accounts?->endingLink($accountId, $provider);
            }
            FederationAudit::link('identity.unlinked', $provider, $accountId, $actor, $by, $extra);
            $second = $links->get(1);
            if ($second !== null) {
                // Handlungen aus dieser Zeit lassen sich nicht eindeutig einer Person zuordnen (VK11)
                FederationAudit::link('identity.ambiguous', $provider, $accountId, Actor::system(), null, [
                    'from' => CarbonImmutable::parse((string) $second->linked_at)->toIso8601ZuluString(),
                    'until' => CarbonImmutable::now('UTC')->toIso8601ZuluString(),
                ]);
            }
        });
    }

    /** Kann der Core oder das Modul die Sitzungen aus diesem Anbieter beenden? */
    private static function endsSessions(?string $provider, ?ManagesIdentityLinks $accounts): bool
    {
        return FederatedSessions::enabled() || ($provider !== null && $accounts !== null);
    }

    private static function confirmed(AccountResolver $accounts, Authenticatable $account, #[\SensitiveParameter] ?string $password, #[\SensitiveParameter] ?string $code): bool
    {
        $key = 'eduksx-federation-unlink:'.hash('sha256', (string) $account->getAuthIdentifier());
        if ($password === null || $password === '' || RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
            return false;
        }
        RateLimiter::hit($key, 300);   // vor der Prüfung, damit gleichzeitige Versuche zählen
        if (! $accounts->verifyPassword($account, $password)
            || ($accounts->isPrivileged($account) && ($code === null || $code === '' || ! $accounts->verifySecondFactor($account, $code)))) {
            return false;
        }
        RateLimiter::clear($key);

        return true;
    }

    /** @return array{0: AccountResolver&ManagesIdentityLinks, 1: Authenticatable} */
    private static function manager(Request $request): array
    {
        $accounts = self::accounts();
        $manager = self::current($accounts);
        if (! StepUp::isFresh($request)) {
            throw FederationFailed::because('step_up_failed');
        }

        return [$accounts, $manager];
    }

    /** Konto, an dem die Kontoverwaltung handeln darf; unbekannt, fremd und eigenes ergeben dieselbe Antwort. */
    private static function managed(AccountResolver&ManagesIdentityLinks $accounts, Authenticatable $manager, string $accountId, ?string $provider): Authenticatable
    {
        $managerId = (string) $manager->getAuthIdentifier();
        $account = $accounts->find($accountId);
        if ($account === null) {
            throw FederationFailed::because('unlink_refused');   // ohne Eintrag: Die Angabe könnte eine Adresse statt einer ID sein (VK7)
        }
        if (strtolower($managerId) === strtolower($accountId) || ! $accounts->mayManageLinks($manager, $account)) {
            self::refuse($provider, $accountId, $managerId, 'unlink_refused', 'management');
        }

        return $account;
    }

    /** @param  'self'|'management'|'operator'  $by */
    private static function refuse(?string $provider, string $accountId, string $actorId, string $reason, string $by): never
    {
        $write = fn () => FederationAudit::link('identity.unlink_refused', $provider, $accountId, new Actor($by === 'operator' ? 'console' : 'user', $actorId), $by, ['reason' => $reason], 'denied');
        // die Abweisung bleibt im Protokoll, auch wenn das Modul seine Transaktion zurücknimmt, auf jeder Ebene
        $record = function () use (&$record, $write): void {
            $write();
            if (DB::transactionLevel() > 0) {
                DB::afterRollBack($record);
            }
        };
        $record();

        throw FederationFailed::because($reason);
    }

    private static function accounts(): AccountResolver&ManagesIdentityLinks
    {
        $accounts = Federation::accounts();

        return $accounts instanceof ManagesIdentityLinks ? $accounts : throw FederationFailed::because('not_configured');
    }

    /** Angemeldetes, nicht gesperrtes Konto. */
    private static function current(AccountResolver $accounts): Authenticatable
    {
        $id = Federation::currentAccount();
        $account = $id !== null ? $accounts->find($id) : null;

        return $account !== null && ! $accounts->isLocked($account) ? $account : throw FederationFailed::because('subject_mismatch');
    }

    private static function issuer(string $provider): string
    {
        return (Federation::provider($provider) ?? throw FederationFailed::because('unknown_provider'))->issuer;
    }

    /**
     * Aussteller zum Lösen. Ist der Anbieter ungültig eingetragen (#474), zählt die eine Verknüpfung des Kontos, die zu ihm
     * gehört; null, wenn das nicht eindeutig ist. Dann löst die Kontoverwaltung.
     */
    private static function issuerOf(string $provider, string $accountId): ?string
    {
        try {
            return self::issuer($provider);
        } catch (InvalidArgumentException) {
            $issuers = DB::table(Federation::TABLE)->where('account_id', $accountId)->distinct()->pluck('issuer')->map(strval(...))
                ->filter(fn (string $issuer): bool => self::providerOf($issuer) === $provider)->values()->all();

            return count($issuers) === 1 ? $issuers[0] : null;
        }
    }

    /**
     * Schlüssel des Anbieters zum Aussteller; null, wenn er nicht mehr eingerichtet ist. Bei ungültigen Einstellungen (#474)
     * zählt der dort stehende Aussteller, sonst der einzige ungültige Eintrag.
     */
    private static function providerOf(string $issuer): ?string
    {
        $invalid = [];
        foreach ((array) config('eduksx.federation.providers', []) as $key => $config) {
            $provider = rescue(fn (): ?Provider => Federation::provider((string) $key), null, false);
            if ($provider?->issuer === $issuer) {
                return (string) $key;
            }
            if ($provider === null && is_array($config)) {
                $invalid[(string) $key] = IdentAccounts::writtenIssuer($config);
            }
        }
        $written = array_search($issuer, $invalid, true);

        return $written !== false ? (string) $written : (count($invalid) === 1 ? (string) array_key_first($invalid) : null);
    }
}
