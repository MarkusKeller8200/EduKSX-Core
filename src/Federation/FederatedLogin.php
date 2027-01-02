<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\SignInEnvironment;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Security\PseudonymousKey;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Setzt die Anmeldung über OIDC zusammen (docs/PLAN-OIDC-CLIENT-2026-12.md §2 und §3 Regeln 2, 3, 8, 9; #219):
 *
 * 1. Verknüpfte Identität: Konto des Moduls laden; gesperrt → abgewiesen; Konto weg → Verknüpfung gelöst, abgewiesen.
 * 2. Ohne Verknüpfung: das Modul darf ein Konto anlegen, wenn es eine Zuweisung kennt (`AccountResolver::provision`,
 *    mit Profilangaben `ProvisionsWithProfile`).
 * 3. Sonst einmalige Bestätigung mit dem lokalen Passwort (bei Verwaltungsrechten zusätzlich zweiter Faktor), danach
 *    Verknüpfung. Bis dahin liegt nur der Schlüssel der Identität (Anbieter, Aussteller, Subjekt, bei Entra `tid`/`oid`)
 *    höchstens 10 Minuten verschlüsselt in der Sitzung; nie `acr`, `amr` oder `sid`, auch nicht der Faktor des Anbieters
 *    (nach der Bestätigung gilt die Anmeldung deshalb als ohne Faktor des Anbieters). Das Subjekt ist für die
 *    Verknüpfung nötig (begründete Ausnahme von «nie `subject` in der Sitzung», Datenschutzprüfung Etappe 4).
 *
 * Vor der Bestätigung meldet sich die Person beim Anbieter neu an, wenn dort nur eine schon offene Sitzung galt (#426).
 *
 * Eine gleiche E-Mail-Adresse verknüpft nie. Mit `eduksx.federation.link_label` liegt sie bis zur Bestätigung im selben
 * verschlüsselten Eintrag, nur zur Anzeige für die Person ({@see pendingLabel()}, #455).
 *
 * @experimental
 */
final class FederatedLogin
{
    /** @var (Closure(string): void)|null */
    private static ?Closure $profileTaken = null;

    /**
     * @internal meldet ein neues Konto mit Angaben aus Ident (FA9, #686); setzt der Core beim Start
     *
     * @param  (Closure(string): void)|null  $callback
     */
    public static function profileTakenUsing(?Closure $callback): void
    {
        self::$profileTaken = $callback;
    }

    public const SESSION = 'eduksx.federation.link';

    public const TTL = 600;

    /** Anfrage-Attribut: Für diese Anmeldung entsteht nie ein Konto, z. B. für Gäste aus Ident (GR5). */
    public const NO_ACCOUNT = 'eduksx.federation.no_account';

    /** Anfrage-Attribut: Die Person hat ihr Konto beim Anbieter eben ausdrücklich gewählt; genügt nur bei Google (#426). */
    public const CHOSEN = 'eduksx.federation.account_chosen';

    /** Anfrage-Attribut: Die Anmeldung verlangte eine bestimmte Organisation, eine Wiederholung verlangt sie wieder (#426, #439). */
    public const ORGANIZATION_REQUESTED = 'eduksx.federation.organization_requested';

    /** Tabellen des Bestandsabgleichs (Bereich Events, #310); hier nur gelesen, damit Federation nicht auf Events verweist. */
    private const RECONCILIATION_MARKS = 'ident_reconciliation_marks';

    private const RECONCILIATION_SETTINGS = 'ident_reconciliation_settings';

    /** Vermerke ohne Organisation, {@see RestsAccounts}: Konto ruht bzw. verliert später die Verknüpfung (#488). */
    private const REST_SCOPE = '00000000-0000-0000-0000-000000000001';

    private const LINK_SCOPE = '00000000-0000-0000-0000-000000000002';

    /** @param  array<string, ?string>  $profile  freigegebene Profilangaben (ProfileClaims), gehen nur an syncProfile() und provisionWithProfile() */
    public static function complete(Request $request, Identity $identity, AccountResolver $accounts, #[\SensitiveParameter] array $profile = [], ?ModuleAssignment $assignment = null): Response
    {
        if (self::reconciliationBlocks($identity, null)) {
            throw FederationFailed::because('account_locked');   // Pflichtlauf nach dem Zurückspielen offen (#310)
        }
        $accountId = IdentityLinks::accountFor($identity);
        if ($accountId !== null) {
            $account = $accounts->find($accountId);
            if ($account === null) {
                IdentityLinks::forgetAccount($accountId);
                FederationAudit::record('identity.unlinked', $identity->provider, $accountId, 'account_missing');

                throw FederationFailed::because('account_missing');
            }
            if (self::reconciliationBlocks($identity, $accountId)) {
                throw FederationFailed::because('account_locked');
            }
            if ($assignment !== null && $accounts instanceof RestsAccounts) {
                self::wake($accounts, $identity, $accountId);   // vor isLocked(): Das Ruhen endet mit einer geltenden Rolle (GR8)
                $account = $accounts->find($accountId) ?? throw FederationFailed::because('account_missing');
                if (IdentityLinks::accountFor($identity) !== $accountId) {
                    throw FederationFailed::because('account_missing');   // der Abgleich hat die Verknüpfung eben gelöst
                }
            }
            if (self::locked($accounts, $account) || ($assignment === null && self::linkEnding($identity, $accountId))) {
                throw FederationFailed::because('account_locked');
            }

            return self::login($request, $accounts, $account, $identity, $profile);
        }

        $confirmed = self::confirmedByManagement($identity, $accounts);
        if ($confirmed !== null) {
            return self::login($request, $accounts, $confirmed, $identity, $profile);
        }
        if ($request->attributes->get(self::NO_ACCOUNT) === true || Federation::loginOnly(Federation::provider($identity->provider))) {
            return self::await($request, $identity, null);   // nur bestehende Konten (OA4 c, GR5, #487)
        }
        if ($accounts instanceof ProvisionsWithProfile && ProfileClaims::onDemand(Federation::provider($identity->provider))) {
            // Name und Adresse gibt es erst nach dem Hinweis (FA8, #489); ohne Hinweis bleibt nur das Verknüpfen. Nach dem Lösen und
            // der Freigabe auch: Die Person bestätigt ihr bisheriges Konto und wählt nicht (VK4 a)
            $notice = self::notice($identity, $accounts, $assignment);
            if ($notice === null || IdentityLinks::identityBlock($identity) === 'released') {
                return self::await($request, $identity, null);
            }
            IdentityLinks::assertMayOpenAccount($identity);
            AccountOffer::open($request, $identity, $notice);

            return redirect()->route('eduksx.federation.account');
        }

        return self::provision($request, $identity, $accounts, $profile, $assignment);
    }

    /**
     * Konto nach der bestätigten Hinweisseite anlegen (FA8, #489) und die Person der ersten Anfrage anmelden. Die Angaben der zweiten
     * gehen nur an `provisionWithProfile()`. Gibt es das Konto dem Modul nach schon, folgt die Bestätigung wie beim Verknüpfen.
     *
     * @internal
     *
     * @param  Identity  $second  Identität der zweiten Anfrage; nennt dieselbe Person und Organisation
     * @param  array<string, ?string>  $profile
     */
    public static function createAccount(Request $request, AccountOffer $offer, Identity $second, AccountResolver $accounts, #[\SensitiveParameter] array $profile, ?ModuleAssignment $assignment): Response
    {
        $first = $offer->identity;
        if ($first->provider !== $second->provider || ! hash_equals($first->issuer, $second->issuer) || ! hash_equals($first->subject, $second->subject)) {
            throw FederationFailed::because('subject_mismatch');
        }
        if ($first->organizationId === null || $first->organizationId !== $second->organizationId) {
            throw FederationFailed::because('organization_mismatch');
        }
        if (IdentityLinks::accountFor($first) !== null) {
            return self::complete($request, $first, $accounts);   // inzwischen verknüpft, z. B. in einem anderen Fenster
        }
        if (self::reconciliationBlocks($first, null)) {
            throw FederationFailed::because('account_locked');
        }
        if (self::notice($first, $accounts, $assignment) === null) {
            throw FederationFailed::because('account_not_allowed');
        }
        if (IdentityLinks::identityBlock($first) === 'released') {
            return self::linkInstead($request, $offer);   // inzwischen gelöst und freigegeben (VK4 a)
        }
        IdentityLinks::assertMayOpenAccount($first);

        return self::provision($request, $first, $accounts, $profile, $assignment, $offer->logout, $offer->notice);
    }

    /** Statt eines neuen Kontos das bisherige verknüpfen (Hinweisseite, #489). */
    public static function linkInstead(Request $request, AccountOffer $offer): Response
    {
        AccountOffer::close($request);
        $request->attributes->set(self::ORGANIZATION_REQUESTED, true);

        return self::await($request, $offer->identity, null, $offer->logout, $offer->openedAt);
    }

    /** Hinweis des Moduls; null, wenn kein Konto entstehen darf. Verlangt eine Rolle in einer Organisation (GR5). */
    private static function notice(Identity $identity, AccountResolver $accounts, ?ModuleAssignment $assignment): ?AccountNotice
    {
        return $accounts instanceof OffersAccount && $assignment !== null && $assignment->organizationId !== null && $assignment->roles !== [] && $assignment->opensAccount
            ? $accounts->accountNotice($identity, $assignment) : null;
    }

    /**
     * @param  array<string, ?string>  $profile
     * @param  array<mixed>|null  $logout
     * @param  AccountNotice|null  $created  nach der Hinweisseite: danach die übernommenen Angaben zeigen
     */
    private static function provision(Request $request, Identity $identity, AccountResolver $accounts, #[\SensitiveParameter] array $profile, ?ModuleAssignment $assignment, ?array $logout = null, ?AccountNotice $created = null): Response
    {
        $block = $created === null && ($assignment === null || $assignment->opensAccount) ? IdentityLinks::identityBlock($identity) : null;
        if ($block !== null) {
            // Legt das Modul Konten an, wird bis zur Freigabe abgewiesen; sonst und danach führt die Bestätigung zum bisherigen Konto,
            // ein zweites entsteht nie (VK4 a, #497)
            if ($block === 'blocked' && $assignment !== null && $accounts instanceof ProvisionsWithProfile) {
                IdentityLinks::assertMayOpenAccount($identity);
            }

            return self::await($request, $identity, null, $logout);
        }
        // Profilangaben nur mit Zuweisung zum Modul: ohne sie entsteht kein Datensatz (KONZEPT-ANMELDUNG §4, #414)
        // Anlegen und Verknüpfen zusammen: nie ein Konto ohne Verknüpfung zurücklassen, das keine Löschung aus Ident erreicht
        $account = $assignment !== null && ! $assignment->opensAccount ? null : self::withoutValues($profile, fn (): ?Authenticatable => DB::transaction(function () use ($accounts, $identity, $profile, $assignment): ?Authenticatable {
            IdentityLinks::assertMayOpenAccount($identity);   // erneut und mit Sperre: Die Verknüpfung kann eben gelöst worden sein (#497)
            $account = $accounts instanceof ProvisionsWithProfile
                ? ($assignment !== null ? $accounts->provisionWithProfile($identity, $profile, $assignment) : null)
                : $accounts->provision($identity);
            if ($account !== null) {
                if (self::locked($accounts, $account)) {
                    throw FederationFailed::because('account_locked');
                }
                IdentityLinks::linkNewAccount($identity, (string) $account->getAuthIdentifier());
                if ($accounts instanceof RefreshesProfile && $profile !== [] && ProfileClaims::onDemand(Federation::provider($identity->provider))) {
                    self::$profileTaken === null ? null : (self::$profileTaken)((string) $account->getAuthIdentifier());   // FA9, #686
                }
            }

            return $account;
        }));
        if ($account !== null) {
            FederationAudit::record('identity.linked', $identity->provider, (string) $account->getAuthIdentifier(), organizationId: $identity->organizationId);
            $response = self::login($request, $accounts, $account, $identity, $created !== null ? [] : $profile, $logout);

            return $created !== null ? self::showCreated($request, $account, $created, $response) : $response;
        }

        return self::await($request, $identity, null, $logout);
    }

    /**
     * Angaben zur Person beim Speichern: Eine Meldung der Datenbank kann ihre Werte nennen, z. B. eine schon vergebene Adresse. Sie wird
     * darum durch einen festen Grund ohne die ursprüngliche Ausnahme ersetzt; im Anwendungsprotokoll steht nur ihr Code (#489).
     *
     * @internal
     *
     * @template T
     *
     * @param  array<string, ?string>  $profile
     * @param  Closure(): T  $save
     * @return T
     */
    public static function withoutValues(#[\SensitiveParameter] array $profile, Closure $save): mixed
    {
        try {
            return $save();
        } catch (PDOException $e) {
            if ($profile === []) {
                throw $e;
            }
            $code = (string) $e->getCode();
        }
        Log::error('Angaben aus der Anmeldung konnten nicht gespeichert werden.', ['sqlstate' => preg_match('/^[0-9A-Z]{1,5}$/', $code) === 1 ? $code : null]);

        throw FederationFailed::because('account_not_saved');
    }

    /** Nach dem Anlegen zuerst die Seite mit den übernommenen Angaben, danach das Ziel des Moduls (GR6). */
    private static function showCreated(Request $request, Authenticatable $account, AccountNotice $notice, Response $response): Response
    {
        if (! $response instanceof RedirectResponse || Federation::currentAccount() !== (string) $account->getAuthIdentifier()) {
            return $response;   // das Modul zeigt selbst eine Seite oder meldet erst nach seinem eigenen Faktor an
        }
        $request->session()->put(AccountOffer::SESSION_CREATED, ['account' => (string) $account->getAuthIdentifier(), 'to' => $response->getTargetUrl(), 'correction' => $notice->correction, 'at' => CarbonImmutable::now()->getTimestamp()]);

        return $response->setTargetUrl(route('eduksx.federation.account.created'));
    }

    /**
     * Identität mit dem angemeldeten Konto verknüpfen ({@see Federation::startLink()}, #419): legt nie ein
     * Konto an und wechselt nie die Person. Danach bestätigt die Person das Konto mit dem Passwort wie beim ersten Mal.
     */
    public static function link(Request $request, Identity $identity, AccountResolver $accounts, string $accountId): Response
    {
        $account = Federation::currentAccount() === $accountId ? $accounts->find($accountId) : null;
        if ($account === null) {
            throw FederationFailed::because('subject_mismatch');   // inzwischen abgemeldet oder jemand anderes angemeldet
        }
        if (self::locked($accounts, $account) || self::reconciliationBlocks($identity, $accountId)) {
            throw FederationFailed::because('account_locked');
        }
        $linked = IdentityLinks::accountFor($identity);
        if ($linked === $accountId) {
            return self::login($request, $accounts, $account, $identity);
        }
        if ($linked !== null) {
            throw FederationFailed::because('already_linked');
        }

        return self::await($request, $identity, $accountId);
    }

    /**
     * Identität bis zur Bestätigung merken; mit `$accountId` lässt sich nur dieses Konto bestätigen.
     *
     * @param  array<mixed>|null  $logout  Angaben für die Abmeldung, wenn die Anmeldung schon vorher begann
     * @param  int|null  $since  Beginn der Frist, wenn die Anmeldung schon vorher begann
     */
    private static function await(Request $request, Identity $identity, ?string $accountId, ?array $logout = null, ?int $since = null): Response
    {
        if ($accountId === null && ! self::renewed($request, $identity)) {
            return Federation::startConfirmation($request, $identity, $request->attributes->get(self::ORGANIZATION_REQUESTED) === true ? $identity->organizationId : null);
        }
        $request->session()->put(self::SESSION, Crypt::encryptString((string) json_encode([
            'provider' => $identity->provider,
            'issuer' => $identity->issuer,
            'subject' => $identity->subject,
            'tenant_id' => $identity->tenantId,
            'object_id' => $identity->objectId,
            'at' => $since ?? CarbonImmutable::now()->getTimestamp(),
        ] + ($accountId !== null ? ['account' => $accountId] : [])
            + ($identity->platformOperator ? ['operator' => true] : [])   // nur ja oder nein, bis das Verknüpfen abgeschlossen ist (#563)
            + (($handle = self::keepOrganization($identity)) !== null ? ['organization' => $handle] : [])
            + (is_string($label = $request->attributes->get(Federation::LINK_LABEL)) ? ['label' => $label] : [])   // nur zur Anzeige (#455)
            // Abmeldung vom Anbieter während der Bestätigung (#415), nur HMAC-Werte
            + (FederatedSessions::enabled() ? ['logout' => $logout ?? FederatedSessions::describe($identity)] : []))));

        return redirect()->route('eduksx.federation.link');
    }

    /** Hat sich die Person für diese Anmeldung beim Anbieter neu angemeldet (`auth_time` nach dem Start) bzw. bei Google das Konto gewählt (#426)? */
    private static function renewed(Request $request, Identity $identity): bool
    {
        return $identity->freshFactor || ($request->attributes->get(self::CHOSEN) === true && Federation::provider($identity->provider)?->kind === ProviderKind::Google);
    }

    /**
     * Merkmal der Identität für die wiederholte Anmeldung (#426): Nur dieselbe Person kommt danach direkt zur Bestätigung. Pseudonym, damit
     * das Subjekt nicht in der Sitzung steht.
     *
     * @internal
     */
    public static function confirmationMark(Identity $identity): string
    {
        return PseudonymousKey::of('eduksx-federation-confirmation', $identity->provider.'|'.$identity->issuer.'|'.$identity->subject);
    }

    /**
     * Organisation bis zur Bestätigung für das Protokoll merken (#428): verschlüsselt im Cache, in der Sitzung steht nur ein
     * zufälliger Griff (Auflage Q7: nie als UUID in der Sitzung).
     */
    private static function keepOrganization(Identity $identity): ?string
    {
        if ($identity->organizationId === null) {
            return null;
        }
        $handle = Str::random(40);
        Cache::put(self::organizationKey($handle), Crypt::encryptString($identity->organizationId), self::TTL);

        return $handle;
    }

    /** Gemerkte Organisation einmal lesen und löschen; null, wenn keine mehr da ist. */
    private static function keptOrganization(mixed $handle): ?string
    {
        $value = is_string($handle) ? Cache::pull(self::organizationKey($handle)) : null;
        try {
            return is_string($value) ? Crypt::decryptString($value) : null;
        } catch (DecryptException) {
            return null;
        }
    }

    private static function organizationKey(string $handle): string
    {
        return 'eduksx.federation.link_organization.'.hash('sha256', $handle);
    }

    /**
     * Bestandsabgleich (#310): Konto aus Ident mit Vermerk «unknown» oder offener Pflichtlauf nach dem Zurückspielen
     * (§4.2). Gilt nur für den Anbieter für Ident; andere Anbieter, lokale Anmeldung und Notfallkonten bleiben.
     */
    private static function reconciliationBlocks(Identity $identity, ?string $accountId): bool
    {
        $key = config('eduksx.federation.ident_provider');
        if (! is_string($key) || $key !== $identity->provider || ! Schema::hasTable(self::RECONCILIATION_MARKS)) {
            return false;
        }
        if (DB::table(self::RECONCILIATION_SETTINGS)->where('id', 1)->whereNotNull('restore_pending_at')->exists()) {
            return true;
        }

        return $accountId !== null && DB::table(self::RECONCILIATION_MARKS)->where('account_id', $accountId)->where('organization_id', '00000000-0000-0000-0000-000000000000')->exists();
    }

    /** Löst der Bestandsabgleich die Verknüpfung bald, meldet sich nur noch an, wer wieder eine Rolle hat (BA17, #497). */
    private static function linkEnding(Identity $identity, string $accountId): bool
    {
        return config('eduksx.federation.ident_provider') === $identity->provider && ! Federation::loginOnly(Federation::provider($identity->provider)) && Schema::hasTable(self::RECONCILIATION_MARKS)
            && DB::table(self::RECONCILIATION_MARKS)->whereRaw('lower(account_id) = ?', [strtolower($accountId)])->where('organization_id', self::LINK_SCOPE)->exists();
    }

    /** Ruhen und angekündigtes Lösen der Verknüpfung aufheben (GR8, BA17). */
    private static function wake(AccountResolver&RestsAccounts $accounts, Identity $identity, string $accountId): void
    {
        if (! Schema::hasTable(self::RECONCILIATION_MARKS)) {
            $accounts->wake($accountId);

            return;
        }
        $rested = DB::transaction(function () use ($accounts, $accountId): bool {
            // zuerst die Vermerke: Beendet der Abgleich das Ruhen gerade, wartet die Anmeldung hier auf sein Ergebnis
            $marks = fn () => DB::table(self::RECONCILIATION_MARKS)->whereRaw('lower(account_id) = ?', [strtolower($accountId)]);
            $rested = $marks()->where('organization_id', self::REST_SCOPE)->delete() > 0;
            $marks()->where('organization_id', self::LINK_SCOPE)->delete();
            if ($accounts->find($accountId) !== null) {
                $accounts->wake($accountId);
            }

            return $rested;
        });
        if ($rested) {
            FederationAudit::lifecycle('account.released_by_reconciliation', $identity->provider, 'account', $accountId, null, ['origin' => 'reconciliation']);
        }
    }

    /**
     * Die Kontoverwaltung hat die Verknüpfung mit dem bisherigen Konto bestätigt (VK4 b, #500): jetzt anlegen. Null ohne Entscheid.
     */
    private static function confirmedByManagement(Identity $identity, AccountResolver $accounts): ?Authenticatable
    {
        $accountId = LinkRequests::decidedAccount($identity, LinkRequests::ACCOUNT);
        $account = $accountId === null ? null : $accounts->find($accountId);
        if ($accountId === null || $account === null) {
            return null;
        }
        if (self::reconciliationBlocks($identity, $accountId) || self::locked($accounts, $account)) {
            throw FederationFailed::because('account_locked');
        }
        try {
            IdentityLinks::linkConfirmed($identity, $accountId);
        } catch (FederationFailed $e) {
            FederationAudit::record('identity.link_refused', $identity->provider, $accountId, $e->reason);

            throw $e;
        }
        FederationAudit::record('identity.linked', $identity->provider, $accountId, organizationId: $identity->organizationId);

        return $account;
    }

    /** Kann die Person die Kontoverwaltung um die Bestätigung bitten (VK4 b)? Nur mit `eduksx.federation.link_requests`. */
    public static function mayRequestConfirmation(Request $request): bool
    {
        $data = self::pendingData($request);

        return $data !== null && config('eduksx.federation.link_requests') === true && ! isset($data['account']) && LinkRequests::installed() && Federation::accounts() instanceof ManagesIdentityLinks;
    }

    /**
     * Die Person kann ihr bisheriges Konto nicht selbst bestätigen, z. B. ohne Passwort (VK4 b, #500): Code, den sie der Kontoverwaltung
     * nennt; diese entscheidet mit `Access\LinkManagement::confirmLink()` oder `allowNewAccount()`. Der Code gilt höchstens 7 Tage, nur für
     * diese Identität und nur einmal anzeigen. Danach meldet sich die Person neu über den Anbieter an.
     *
     * @throws FederationFailed `link_expired` ohne offene Bestätigung, `link_refused` ohne Kontoverwaltung oder wenn schon entschieden ist
     */
    public static function requestConfirmation(Request $request): string
    {
        $identity = self::pending($request) ?? throw FederationFailed::because('link_expired');

        return (self::mayRequestConfirmation($request) ? LinkRequests::open($identity) : null) ?? throw FederationFailed::because('link_refused');
    }

    /** Wartet eine Identität auf die Bestätigung? */
    public static function pending(Request $request): ?Identity
    {
        $data = self::pendingData($request);

        return $data === null ? null : new Identity((string) $data['provider'], (string) $data['issuer'], (string) $data['subject'], tenantId: $data['tenant_id'] ?? null, objectId: $data['object_id'] ?? null, platformOperator: ($data['operator'] ?? false) === true);
    }

    /**
     * Bezeichnung des Kontos beim Anbieter für die Bestätigungsseite (#455), solange die Verknüpfung offen ist; null ohne
     * `eduksx.federation.link_label` oder ohne bestätigte Angabe. Nur anzeigen, nie speichern oder zuordnen.
     */
    public static function pendingLabel(Request $request): ?string
    {
        $label = self::pendingData($request)['label'] ?? null;

        return is_string($label) ? $label : null;
    }

    /**
     * Offene Verknüpfung abbrechen, z. B. weil die Person das falsche Konto sieht (#455): Alle Angaben dazu sind weg, und die
     * nächste Anmeldung beginnt beim Anbieter neu, damit dort nicht dieselbe Sitzung wieder gilt.
     */
    public static function cancel(Request $request): void
    {
        $data = self::pendingData($request);
        if ($data === null) {
            return;
        }
        self::keptOrganization($data['organization'] ?? null);
        $request->session()->forget(self::SESSION);
        $request->session()->put(Federation::SESSION_REAUTHENTICATE, (string) $data['provider']);
    }

    /** @return array<string, mixed>|null */
    private static function pendingData(Request $request): ?array
    {
        try {
            $data = json_decode(Crypt::decryptString((string) $request->session()->get(self::SESSION, '')), true);
        } catch (DecryptException) {
            $data = null;
        }
        if (! is_array($data) || CarbonImmutable::now()->getTimestamp() - (int) ($data['at'] ?? 0) > self::TTL
            || (is_array($data['logout'] ?? null) && FederatedSessions::enabled() && FederatedSessions::loggedOut($data['logout']))
            || (isset($data['account']) && Federation::currentAccount() !== $data['account'])) {   // nur für das Konto, aus dem das Verknüpfen begann (#455)
            $request->session()->forget(self::SESSION);

            return null;
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /** Bestätigung prüfen, verknüpfen und anmelden; wirft `link_expired` oder `link_refused`, erst danach die Gründe aus {@see IdentityLinks::link()}. */
    public static function confirm(Request $request, AccountResolver $accounts, string $login, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $code): Response
    {
        return self::confirmed($request, $accounts, fn (): Authenticatable => LinkPolicy::confirm($accounts, $login, $password, $code));
    }

    /**
     * Wie {@see confirm()}, aber mit dem Passkey des bisherigen Kontos (PP8, #424). Unter der Passkey-Pflicht der einzige Weg; sonst steht er
     * neben dem Passwort offen. Optionen dazu: {@see Passkeys::linkOptions()}.
     */
    public static function confirmWithPasskey(Request $request, AccountResolver $accounts, string $response): Response
    {
        return self::confirmed($request, $accounts, fn (): Authenticatable => LinkPolicy::confirmWithPasskey($accounts, $request, $response));
    }

    /** @param  Closure(): Authenticatable  $prove */
    private static function confirmed(Request $request, AccountResolver $accounts, Closure $prove): Response
    {
        $data = self::pendingData($request);
        $identity = self::pending($request);
        if ($data === null || $identity === null) {
            throw FederationFailed::because('link_expired');
        }
        try {
            $account = $prove();
            $only = $data['account'] ?? null;
            if ($only !== null && ((string) $account->getAuthIdentifier() !== $only || Federation::currentAccount() !== $only)) {
                throw FederationFailed::because('link_refused');   // nur das Konto, aus dem das Verknüpfen begann (#419)
            }
        } catch (FederationFailed $e) {
            FederationAudit::record('identity.link_refused', $identity->provider, null, $e->reason);

            throw $e;
        }
        try {
            IdentityLinks::link($identity, (string) $account->getAuthIdentifier());
        } catch (FederationFailed $e) {
            FederationAudit::record('identity.link_refused', $identity->provider, (string) $account->getAuthIdentifier(), $e->reason);   // zweite Verknüpfung (VK3)

            throw $e;
        }
        $organizationId = self::keptOrganization($data['organization'] ?? null);
        FederationAudit::record('identity.linked', $identity->provider, (string) $account->getAuthIdentifier(), organizationId: $organizationId);
        $request->session()->forget(self::SESSION);
        $request->session()->regenerate();

        return self::login($request, $accounts, $account, $identity, logout: is_array($data['logout'] ?? null) ? $data['logout'] : null, organizationId: $organizationId);
    }

    /**
     * Anmelden, Profil abgleichen (#184 F2, nur mit ProfileSync und Freigabe; nach `confirm()` erst bei der nächsten
     * Anmeldung), Anbieter der Sitzung merken (für das
     * Abmelden, nur der Schlüssel) und protokollieren.
     *
     * @param  array<string, ?string>  $profile
     * @param  array<mixed>|null  $logout  Angaben für eine spätere Abmeldung beim Anbieter aus der offenen Bestätigung
     * @param  string|null  $organizationId  Organisation aus der offenen Bestätigung, nur für das Protokoll (#428)
     */
    private static function login(Request $request, AccountResolver $accounts, Authenticatable $account, Identity $identity, #[\SensitiveParameter] array $profile = [], ?array $logout = null, ?string $organizationId = null): Response
    {
        if ($profile !== [] && $accounts instanceof ProfileSync) {
            self::withoutValues($profile, fn () => $accounts->syncProfile($account, $profile));
        }
        if (Federation::currentAccount() !== (string) $account->getAuthIdentifier()) {
            StepUp::forget($request);   // Bestätigung einer anderen Person in diesem Browser gilt nicht weiter (#427)
        }
        $response = $accounts->login($request, $account, $identity);
        $request->session()->forget(self::SESSION);   // keine offene Bestätigung einer früheren Anmeldung übrig lassen
        $request->session()->put(Federation::SESSION_PROVIDER, $identity->provider);
        OpenLogin::remember($identity->provider);   // bis Ident die Abmeldung bestätigt (#538)
        FederatedSessions::begin($request, $identity, $logout);   // nur HMAC-Werte von sid und sub (#415)
        // nur das Ergebnis, nie acr/amr (R6, #353); ohne Beleg verlangt das Modul seinen eigenen Faktor
        if ($identity->providerFactor) {
            $request->session()->put(Federation::SESSION_FACTOR, (string) $account->getAuthIdentifier());
        } else {
            $request->session()->forget(Federation::SESSION_FACTOR);
        }
        AuthMode::rememberProbe($request, $identity->provider, (string) $account->getAuthIdentifier());
        FederationAudit::record('login.succeeded', $identity->provider, (string) $account->getAuthIdentifier(), providerFactor: $identity->providerFactor, organizationId: $identity->organizationId ?? $organizationId);
        if (Federation::provider($identity->provider)?->isIdent() !== true) {
            SignInEnvironment::succeeded($request, (string) $account->getAuthIdentifier());   // bei EduKSX-Ident meldet Ident selbst (#385)
        }

        return $response;
    }

    /** Vom Modul gesperrt oder nach dem Notausgang noch nicht freigegeben (AU4, #645)? */
    private static function locked(AccountResolver $accounts, Authenticatable $account): bool
    {
        return $accounts->isLocked($account) || LocalExit::holds((string) $account->getAuthIdentifier());
    }
}
