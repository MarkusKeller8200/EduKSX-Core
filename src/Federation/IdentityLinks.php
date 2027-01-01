<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use EduKSX\Core\Federation\Events\IdentityLinkChanged;
use EduKSX\Core\Security\PseudonymousKey;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

/**
 * Verknüpfungen Identität → Konto in `identity_links` (docs/PLAN-OIDC-CLIENT-2026-12.md §2, Auflagen P1 und P5; #219).
 * Schlüssel ist Aussteller und Subjekt, bei Entra ergänzend `tid` und `oid` (KONZEPT-ANMELDUNG §4).
 *
 * @experimental
 */
final class IdentityLinks
{
    /** @var (Closure(string): bool)|null */
    private static ?Closure $operatorCheck = null;

    /** Gesperrt nach dem Lösen durch die Kontoverwaltung (VK4) oder ungeklärt nach einer Löschung beim Aussteller (VK10). */
    public const BLOCKS = 'identity_link_blocks';

    /** Gelöste Identitäten zu den Sperren, nur als HMAC: Für sie entsteht bis zur Freigabe kein neues Konto (VK4, GR5; #497). */
    public const BLOCKED_IDENTITIES = 'identity_link_block_identities';

    /** So lange gilt die Sperre je Identität höchstens (VK4; Frist im Konzept noch zu prüfen). */
    public const IDENTITY_BLOCK_MONTHS = 12;

    /** Eigener Zweck, damit der Wert nie mit einem Verweis im Sicherheitsprotokoll oder in der Abmeldung übereinstimmt. */
    private const IDENTITY_PURPOSE = 'eduksx-identity-link-block';

    /**
     * Konto-ID zur Identität; null ohne Verknüpfung. Bei Entra müssen `tid` und `oid` zur gespeicherten passen. Hat das
     * Konto mehrere Verknüpfungen zum selben Aussteller oder ist es noch ungeklärt, ruhen alle (`link_ambiguous`,
     * KONZEPT-ANMELDUNG §4a VK8).
     */
    public static function accountFor(Identity $identity): ?string
    {
        $row = DB::table(Federation::TABLE)->where('issuer', $identity->issuer)->where('subject', $identity->subject)->first();
        if ($row === null) {
            return null;
        }
        if ($row->tenant_id !== $identity->tenantId || $row->object_id !== $identity->objectId) {
            throw FederationFailed::because('tenant');
        }
        if (self::ambiguous($identity->issuer, (string) $row->account_id)) {
            throw FederationFailed::because('link_ambiguous');
        }

        return (string) $row->account_id;
    }

    /**
     * Konto-ID zu Aussteller und Subjekt, für Ereignisse von Ident (#184); null ohne Verknüpfung. Ohne Prüfung von
     * `tid`/`oid`: Ident-Ereignisse kommen nie von Entra.
     */
    public static function accountForSubject(string $issuer, string $subject): ?string
    {
        $accountId = DB::table(Federation::TABLE)->where('issuer', $issuer)->where('subject', $subject)->value('account_id');

        return $accountId === null ? null : (string) $accountId;
    }

    /** Subjekt zu Aussteller und Konto-ID (Gegenrichtung zu {@see accountForSubject()}); null ohne Verknüpfung oder solange das Konto ruht. */
    public static function subjectForAccount(string $issuer, string $accountId): ?string
    {
        $subjects = DB::table(Federation::TABLE)->where('issuer', $issuer)->where('account_id', $accountId)->limit(2)->pluck('subject');

        return $subjects->count() === 1 && ! self::unclear($issuer, $accountId) ? (string) $subjects->first() : null;
    }

    /**
     * Ruht das Konto bei diesem Aussteller? So ist es bei mehreren Verknüpfungen (Bestand von vor #453) und danach, wenn der
     * Aussteller eine davon gelöscht hat, bis die Kontoverwaltung geklärt hat, wem das Konto gehört.
     */
    public static function ambiguous(string $issuer, string $accountId): bool
    {
        return DB::table(Federation::TABLE)->where('issuer', $issuer)->where('account_id', $accountId)->count() > 1 || self::unclear($issuer, $accountId);
    }

    /**
     * Wie {@see ambiguous()} für viele Konten auf einmal.
     *
     * @internal für den Bestandsabgleich
     *
     * @param  list<string>  $accountIds  höchstens 500
     * @return list<string>
     */
    public static function ambiguousAmong(string $issuer, array $accountIds): array
    {
        $several = DB::table(Federation::TABLE)->where('issuer', $issuer)->whereIn('account_id', $accountIds)->groupBy('account_id')->havingRaw('count(*) > 1')->pluck('account_id')->all();
        $unclear = self::blocksInstalled() ? DB::table(self::BLOCKS)->where('issuer', $issuer)->whereIn('account_id', $accountIds)->whereNotNull('unclear_since')->pluck('account_id')->all() : [];

        return array_values(array_unique(array_map(strval(...), [...$several, ...$unclear])));
    }

    /** Ruht das Konto bei irgendeinem Aussteller? Auch ohne eingerichteten Anbieter (Auskunft, VK11). */
    public static function ambiguousAnywhere(string $accountId): bool
    {
        $ids = array_unique([$accountId, strtolower($accountId)]);

        return (Schema::hasTable(Federation::TABLE) && DB::table(Federation::TABLE)->whereIn('account_id', $ids)->groupBy('issuer')->havingRaw('count(*) > 1')->select('issuer')->first() !== null)
            || (self::blocksInstalled() && DB::table(self::BLOCKS)->whereIn('account_id', $ids)->whereNotNull('unclear_since')->exists());
    }

    /** Ist zurzeit bei irgendeinem Aussteller offen, wem das Konto gehört? Auch ohne eingerichteten Anbieter (#658). */
    public static function unclearAnywhere(string $accountId): bool
    {
        return self::blocksInstalled() && DB::table(self::BLOCKS)->whereIn('account_id', array_unique([$accountId, strtolower($accountId)]))->whereNotNull('unclear_since')->exists();
    }

    /** Vermerk «ungeklärt» nach einer Löschung beim Aussteller (VK10). */
    public static function unclear(string $issuer, string $accountId): bool
    {
        return self::blocksInstalled() && DB::table(self::BLOCKS)->where('issuer', $issuer)->where('account_id', $accountId)->whereNotNull('unclear_since')->exists();
    }

    /**
     * Konto als ungeklärt vermerken. Ohne die Tabelle bricht der Aufruf ab, damit das Ruhen nie still endet.
     *
     * @internal `Access\LinkManagement`
     */
    public static function markUnclear(string $issuer, string $accountId): void
    {
        self::assertBlocks();
        $now = CarbonImmutable::now();
        DB::table(self::BLOCKS)->upsert([['id' => (string) Str::uuid7(), 'issuer' => $issuer, 'account_id' => $accountId, 'blocked_at' => $now, 'released_until' => null, 'unclear_since' => $now]], ['account_id', 'issuer'], ['released_until', 'unclear_since']);
    }

    /**
     * Vermerk aufheben: mit bestehender Verknüpfung ist damit alles geklärt, ohne sie bleibt das Neuverknüpfen gesperrt.
     *
     * @internal `Access\LinkManagement`
     */
    public static function clarify(string $issuer, string $accountId): void
    {
        if (! self::unclear($issuer, $accountId)) {
            return;
        }
        $row = DB::table(self::BLOCKS)->where('issuer', $issuer)->where('account_id', $accountId);
        if (! self::linkedTo($issuer, $accountId)) {
            $row->update(['unclear_since' => null]);

            return;
        }
        $row->delete();
        self::forgetIdentities($issuer, $accountId);
        LinkRequests::forgetAccount($accountId);   // verknüpft und geklärt: Kein früherer Entscheid gilt weiter
    }

    /**
     * Verknüpfung anlegen, höchstens eine je Konto und Aussteller (KONZEPT-ANMELDUNG §4a, VK1). Abgewiesen wird eine schon
     * verknüpfte Identität (`already_linked`), ein schon verknüpftes Konto (`account_linked`), ein ungeklärtes Konto
     * (`link_ambiguous`), ein Konto, dessen Verknüpfung die Kontoverwaltung gelöst und noch nicht wieder freigegeben hat
     * (`relink_not_released`), ein anderes als das bisherige Konto, solange die Identität gesperrt ist, auch nach der Freigabe
     * (`identity_blocked`, VK4 a), und ein Notfallkonto (`link_refused`, VK5).
     */
    public static function link(Identity $identity, string $accountId): void
    {
        self::connect($identity, $accountId, false);
    }

    /**
     * Wie {@see link()}, aber nur, wenn der Entscheid der Kontoverwaltung für dieses Konto beim Verknüpfen noch gilt (VK4 b, #500).
     *
     * @internal {@see FederatedLogin}
     */
    public static function linkConfirmed(Identity $identity, string $accountId): void
    {
        self::connect($identity, $accountId, true);
    }

    /**
     * Prüfung des Core: Hat dieses Konto lokal eine wirksame Betriebsrolle (KONZEPT-ROLLEN §8p PE3, #563)? Setzt der CoreServiceProvider.
     *
     * @internal
     *
     * @param  (Closure(string): bool)|null  $check
     */
    public static function operatorCheckUsing(?Closure $check): void
    {
        self::$operatorCheck = $check;
    }

    private static function connect(Identity $identity, string $accountId, bool $confirmed): void
    {
        $accounts = Federation::accounts();
        if ($accounts instanceof ModeAccounts && ($account = $accounts->find($accountId)) !== null && $accounts->isEmergency($account)) {
            throw FederationFailed::because('link_refused');   // VK5, MX10
        }
        if (! $identity->platformOperator && self::$operatorCheck !== null && IdentAccounts::isIdentIssuer($identity->issuer) && (self::$operatorCheck)($accountId)) {
            throw FederationFailed::because('operator_role_missing');   // sonst ruhte die Betriebsrolle, ohne dass Ident sie gibt (KONZEPT-ROLLEN §8p PE3)
        }
        try {
            DB::transaction(function () use ($identity, $accountId, $confirmed): void {
                if (! self::known($identity) && self::linkedTo($identity->issuer, $accountId)) {
                    throw FederationFailed::because('account_linked');   // auch solange die Migration mit dem Index fehlt
                }
                DB::table(Federation::TABLE)->insert([
                    'id' => (string) Str::uuid7(),
                    'issuer' => $identity->issuer,
                    'subject' => $identity->subject,
                    'account_id' => $accountId,
                    'tenant_id' => $identity->tenantId,
                    'object_id' => $identity->objectId,
                    'linked_at' => CarbonImmutable::now(),
                ]);
                // erst nach dem Einfügen: Es wartet auf ein gleichzeitiges Lösen, dessen Sperre vorher noch nicht sichtbar ist
                self::useRedirect($identity, $accountId);
                $previous = self::blockedAccounts($identity);
                if ($previous !== [] && ! in_array(strtolower($accountId), array_map(strtolower(...), $previous), true)) {
                    throw FederationFailed::because('identity_blocked');   // nur das bisherige Konto (VK4 a)
                }
                self::assertReleased($identity->issuer, $accountId);
                // erst mit der Sperre: Eine gleichzeitige neue Freigabe hebt den Entscheid auf
                if ($confirmed && strtolower((string) LinkRequests::decidedAccount($identity, LinkRequests::ACCOUNT)) !== strtolower($accountId)) {
                    throw FederationFailed::because('relink_not_released');
                }
                LinkRequests::forget($identity);
                LinkRequests::forgetAccount($accountId);   // auch Entscheide für andere Identitäten sind damit erledigt
                event(new IdentityLinkChanged($identity->issuer, $identity->subject, $accountId, true));
            });
        } catch (ErasureRegisterUnavailable $e) {
            Log::error('eduksx.federation.link_not_recorded', ['error' => $e->getMessage()]);   // Ruheregister nicht verfügbar (F108 m)

            throw FederationFailed::because('not_configured');
        } catch (UniqueConstraintViolationException) {
            throw FederationFailed::because(self::known($identity) ? 'already_linked' : 'account_linked');
        }
    }

    /**
     * Wie {@see link()} für ein Konto, das eben neu angelegt wurde. Hat die Kontoverwaltung dafür ein neues Konto freigegeben (VK4 b, #500),
     * geht das bisherige in die Prüfung ({@see RetiresAccounts}) und bleibt gesperrt; seine Rechte gehen nicht über. Ein eigener
     * Abschluss, der Konten anlegt, ruft das nach {@see assertMayOpenAccount()} in derselben Transaktion auf.
     */
    public static function linkNewAccount(Identity $identity, string $accountId): void
    {
        DB::transaction(function () use ($identity, $accountId): void {
            $previous = LinkRequests::decidedAccount($identity, LinkRequests::NEW_ACCOUNT);
            if ($previous !== null) {
                $accounts = Federation::accounts();
                DB::table(self::BLOCKS)->where('issuer', $identity->issuer)->where('account_id', $previous)->lockForUpdate()->first(['id']);
                // mit der Sperre erneut lesen: Eine gleichzeitige neue Freigabe hebt den Entscheid auf
                if (! $accounts instanceof RetiresAccounts || strtolower($previous) === strtolower($accountId) || LinkRequests::decidedAccount($identity, LinkRequests::NEW_ACCOUNT) !== $previous) {
                    throw FederationFailed::because('identity_blocked');
                }
                self::blockedIdentity($identity)->where('account_id', $previous)->delete();
                $accounts->retireAccount($previous);
                FederationAudit::link('identity.account_replaced', $identity->provider, $previous, Actor::system(), null);
            }
            self::link($identity, $accountId);
        });
    }

    /**
     * Bisheriges Konto, das nach dem Entscheid der Kontoverwaltung durch ein neues ersetzt wird (VK4 b, #500), sonst null. Verlangt das Modul
     * eindeutige Adressen, erkennt es damit beim Anlegen, dass die Adresse nur noch am bisherigen Konto steht, und gibt sie dort frei.
     */
    public static function replacedAccount(Identity $identity): ?string
    {
        return LinkRequests::decidedAccount($identity, LinkRequests::NEW_ACCOUNT);
    }

    /**
     * Irrtümlich verknüpftes Konto (VK4 d, #500): Haben zwei Personen der Kontoverwaltung genau diesem anderen Konto zugestimmt, steht das
     * bisherige nicht mehr im Weg. Es selbst bleibt gesperrt, bis die Kontoverwaltung es für seine Person freigibt.
     */
    private static function useRedirect(Identity $identity, string $accountId): void
    {
        $redirect = LinkRequests::redirect($identity);
        if ($redirect === null || strtolower($redirect['target']) !== strtolower($accountId)) {
            return;
        }
        $accounts = Federation::accounts();
        $previous = $accounts?->find($redirect['previous']);
        $target = $accounts?->find($accountId);
        $block = self::releasedBlock($identity->issuer, $redirect['previous']);
        if (! $accounts instanceof RedirectsLinks || $previous === null || $target === null || $block === null
            || strtolower((string) ($block->released_to_id ?? '')) !== strtolower($accountId) || ! $accounts->mayRedirectLink($previous, $target)) {
            return;   // danach gilt die Sperre
        }
        self::blockedIdentity($identity)->where('account_id', $redirect['previous'])->delete();
        self::endRelease($identity->issuer, $redirect['previous']);
        foreach ([$redirect['previous'], $accountId] as $id) {
            FederationAudit::link('identity.redirect_confirmed', $identity->provider, $id, Actor::system(), null, ['case' => (string) $block->id]);
        }
    }

    /** Sperre mit gültiger Freigabe, gesperrt bis zum Ende der Transaktion. */
    private static function releasedBlock(string $issuer, string $accountId): ?stdClass
    {
        $block = self::blocksInstalled() ? DB::table(self::BLOCKS)->where('issuer', $issuer)->where('account_id', $accountId)->whereNull('unclear_since')->lockForUpdate()->first() : null;

        return $block !== null && self::releaseValid($block->released_until) ? $block : null;
    }

    private static function known(Identity $identity): bool
    {
        return DB::table(Federation::TABLE)->where('issuer', $identity->issuer)->where('subject', $identity->subject)->exists();
    }

    /** @internal */
    public static function linkedTo(string $issuer, string $accountId): bool
    {
        return DB::table(Federation::TABLE)->where('issuer', $issuer)->where('account_id', $accountId)->exists();
    }

    /** Sperre nach dem Lösen durch die Kontoverwaltung (VK4): ohne gültige Freigabe abweisen, sonst verbrauchen. */
    private static function assertReleased(string $issuer, string $accountId): void
    {
        if (! self::blocksInstalled()) {
            return;
        }
        $block = DB::table(self::BLOCKS)->where('issuer', $issuer)->where('account_id', $accountId)->lockForUpdate()->first();
        if ($block === null) {
            return;
        }
        if ($block->unclear_since !== null) {
            throw FederationFailed::because('link_ambiguous');
        }
        if (! self::releaseValid($block->released_until) || ($block->released_to_id ?? null) !== null) {   // für ein anderes Konto freigegeben (VK4 d)
            throw FederationFailed::because('relink_not_released');
        }
        DB::table(self::BLOCKS)->where('id', $block->id)->delete();
        self::forgetIdentities($issuer, $accountId);
    }

    /**
     * Wurde die Verknüpfung dieser Identität gelöst (VK4)? `blocked`: noch nicht wieder freigegeben. `released`: freigegeben und noch
     * nicht genutzt; sie gilt nur für das bisherige Konto. Null: keine Sperre, ein neues Konto ist möglich (GR5).
     *
     * @internal {@see FederatedLogin}
     *
     * @param  bool  $lock  Sperren bis zum Ende der Transaktion festhalten, damit keine Freigabe während des Anlegens endet
     * @return 'blocked'|'released'|null
     */
    public static function identityBlock(Identity $identity, bool $lock = false): ?string
    {
        if (! self::identitiesInstalled() || ! self::blocksInstalled()) {
            return null;
        }
        // ausdrücklich freigegeben (VK4 b): Dieses Konto steht dem neuen nicht mehr im Weg
        $accounts = array_diff(self::blockedIdentity($identity)->where('expires_at', '>', CarbonImmutable::now())->pluck('account_id')->map(strval(...))->all(), array_filter([LinkRequests::decidedAccount($identity, LinkRequests::NEW_ACCOUNT)]));
        if ($accounts === []) {
            return null;
        }
        $blocks = DB::table(self::BLOCKS)->where('issuer', $identity->issuer)->whereIn('account_id', $accounts)->orderBy('id')->when($lock, fn (Builder $q): Builder => $q->lockForUpdate())->pluck('released_until');
        if ($blocks->isEmpty()) {
            return null;
        }

        return $blocks->contains(fn (mixed $until): bool => ! self::releaseValid($until)) ? 'blocked' : 'released';
    }

    /**
     * Darf für diese Identität ein neues Konto entstehen (VK4 a, GR5)? Auch nach der Freigabe nicht: Dann bestätigt die Person das
     * bisherige; ein neues erst, wenn jenes gelöscht, der Verweis abgelaufen oder ein neues ausdrücklich freigegeben ist (VK4 b). Ein eigener Abschluss (`Federation::completeUsing()`), der selbst
     * Konten anlegt, ruft das in derselben Transaktion vor dem Anlegen auf; `FederatedLogin` tut es von sich aus.
     *
     * @throws FederationFailed `identity_blocked`
     */
    public static function assertMayOpenAccount(Identity $identity): void
    {
        if (self::identityBlock($identity, DB::transactionLevel() > 0) !== null) {
            throw FederationFailed::because('identity_blocked');
        }
    }

    /**
     * Sperren eines Kontos für die Auskunft an die Person (VK4): Aussteller, Zeitpunkt und bis wann für eine gelöste Identität kein
     * neues Konto entsteht (null ohne solchen Verweis); `unclear`, solange offen ist, wem das Konto gehört. Der Verweis selbst sagt der Person nichts und fehlt darum.
     *
     * `decision` nennt einen noch nicht genutzten Entscheid der Kontoverwaltung (`account`, `new_account`, `other_account`; VK4 b und d), nie das andere Konto.
     *
     * @return list<array{issuer: string, blocked_at: string, released_until: string|null, unclear: bool, identity_until: string|null, decision: string|null}>
     */
    public static function blocksOf(string $accountId): array
    {
        if (! self::blocksInstalled()) {
            return [];
        }
        $ids = array_values(array_unique([$accountId, strtolower($accountId)]));
        $until = [];
        foreach (self::identitiesInstalled() ? DB::table(self::BLOCKED_IDENTITIES)->whereIn('account_id', $ids)->where('expires_at', '>', CarbonImmutable::now())->orderBy('expires_at')->get(['issuer', 'expires_at']) : [] as $row) {
            $until[(string) $row->issuer] = (string) $row->expires_at;
        }
        $decisions = LinkRequests::installed() ? DB::table(LinkRequests::TABLE)->whereIn('account_id', $ids)->where('expires_at', '>', CarbonImmutable::now())->pluck('decision', 'issuer')->all() : [];
        $out = [];
        foreach (DB::table(self::BLOCKS)->whereIn('account_id', $ids)->orderBy('blocked_at')->get(['issuer', 'blocked_at', 'released_until', 'unclear_since']) as $row) {
            $out[] = ['issuer' => (string) $row->issuer, 'blocked_at' => (string) $row->blocked_at, 'released_until' => $row->released_until === null ? null : (string) $row->released_until, 'unclear' => $row->unclear_since !== null, 'identity_until' => $until[(string) $row->issuer] ?? null, 'decision' => isset($decisions[(string) $row->issuer]) ? (string) $decisions[(string) $row->issuer] : null];
        }

        return $out;
    }

    /** Abgelaufene Verweise auf gelöste Identitäten löschen (täglicher Lauf, VK4); die Sperre des Kontos selbst bleibt. */
    public static function pruneIdentities(): int
    {
        if (self::blocksInstalled() && Schema::hasColumn(self::BLOCKS, 'released_to_id')) {
            DB::table(self::BLOCKS)->whereNotNull('released_to_id')->where('released_until', '<=', CarbonImmutable::now())->update(['released_until' => null, 'released_to_id' => null]);   // Angabe des anderen Kontos (VK4 d)
        }

        return self::identitiesInstalled() ? DB::table(self::BLOCKED_IDENTITIES)->where('expires_at', '<=', CarbonImmutable::now())->delete() : 0;
    }

    private static function blockedIdentity(Identity $identity): Builder
    {
        return DB::table(self::BLOCKED_IDENTITIES)->where('issuer', $identity->issuer)->whereIn('identity_key', self::identityKeys($identity));
    }

    /**
     * Verweise auf die Identität mit dem heutigen und den früheren App-Schlüsseln.
     *
     * @internal {@see LinkRequests}
     *
     * @return non-empty-list<string>
     */
    public static function identityKeys(Identity $identity): array
    {
        return PseudonymousKey::all(self::IDENTITY_PURPOSE, $identity->issuer."\n".$identity->subject);
    }

    /**
     * Stand der Sperre für den Entscheid der Kontoverwaltung (VK4 b, #500), gesperrt bis zum Ende der Transaktion; null ohne gültige Freigabe.
     *
     * @internal `Access\LinkManagement`
     *
     * `target`: nur für dieses andere Konto freigegeben; `involved` null: unbekannt, wer gelöst hat.
     *
     * @return array{case: string, target: string|null, released_until: CarbonImmutable, involved: list<string>|null}|null
     */
    public static function releaseFor(string $issuer, string $accountId): ?array
    {
        $block = self::releasedBlock($issuer, $accountId);
        if ($block === null) {
            return null;
        }

        return ['case' => (string) $block->id, 'target' => ($block->released_to_id ?? null) === null ? null : (string) $block->released_to_id, 'released_until' => CarbonImmutable::parse((string) $block->released_until),
            'involved' => ($block->involved_ids ?? null) === null ? null : array_values(array_unique([...self::people($block->involved_ids), ...self::people($block->triggered_by_ids ?? null)]))];
    }

    /**
     * Freigabe beenden, z. B. weil die Person ein neues Konto erhält: Das bisherige bleibt gesperrt.
     *
     * @internal `Access\LinkManagement`
     */
    public static function endRelease(string $issuer, string $accountId): void
    {
        DB::table(self::BLOCKS)->where('issuer', $issuer)->where('account_id', $accountId)->update(['released_until' => null] + (Schema::hasColumn(self::BLOCKS, 'released_to_id') ? ['released_to_id' => null] : []));
    }

    /**
     * War diese Anfrage von einer Identität, die von genau diesem Konto gelöst wurde?
     *
     * @internal `Access\LinkManagement`
     */
    public static function wasLinked(string $issuer, string $accountId, string $identityKey): bool
    {
        return self::identitiesInstalled() && DB::table(self::BLOCKED_IDENTITIES)->where('issuer', $issuer)->where('account_id', $accountId)->where('identity_key', $identityKey)->where('expires_at', '>', CarbonImmutable::now())->exists();
    }

    /** @return list<string> Konten, deren Verknüpfung mit dieser Identität gelöst wurde und die noch gesperrt sind, mit und ohne Freigabe */
    private static function blockedAccounts(Identity $identity): array
    {
        if (! self::identitiesInstalled() || ! self::blocksInstalled()) {
            return [];
        }
        $accounts = self::blockedIdentity($identity)->where('expires_at', '>', CarbonImmutable::now())->pluck('account_id')->all();

        return $accounts === [] ? [] : array_values(array_map(strval(...), DB::table(self::BLOCKS)->where('issuer', $identity->issuer)->whereIn('account_id', $accounts)->orderBy('id')->lockForUpdate()->pluck('account_id')->all()));
    }

    /**
     * Obergrenze für Einträge zu gelösten Verknüpfungen: 5 Jahre ab dem Lösen (VK4 h, DB-Standard B9, #557), auch für bestehende.
     *
     * @internal
     */
    public const KEEP_ENTRY_DAYS = 1825;

    /**
     * Muss dieser Eintrag im Sicherheitsprotokoll bleiben (VK4 h, #519)? Nur beim Lösen durch den Bestandsabgleich und solange das Konto
     * danach gesperrt ist. Ist der Anbieter nicht mehr eingerichtet, zählt jede Sperre des Kontos.
     *
     * @internal
     *
     * @param  array<string, mixed>  $details
     */
    public static function keepsEntry(string $accountId, array $details): bool
    {
        if (($details['cause'] ?? null) !== 'reconciliation') {
            return false;
        }
        $provider = $details['provider'] ?? null;
        // eine falsche Einrichtung hält das Löschen anderer Einträge nicht auf
        $issuer = is_string($provider) ? rescue(fn (): ?string => Federation::provider($provider)?->issuer, null, false) : null;

        return self::blocksInstalled() && DB::table(self::BLOCKS)->whereRaw('lower(account_id) = ?', [strtolower($accountId)])
            ->when($issuer !== null, fn (Builder $q): Builder => $q->where('issuer', $issuer))->exists();
    }

    private static function forgetIdentities(string $issuer, string $accountId): void
    {
        if (self::identitiesInstalled()) {
            DB::table(self::BLOCKED_IDENTITIES)->where('issuer', $issuer)->where('account_id', $accountId)->delete();
        }
    }

    /** Gespeichert in der Zeitzone des Moduls (#462). In der doppelten Stunde im Herbst gilt die frühere: Die Freigabe endet eher als später. */
    private static function releaseValid(mixed $until): bool
    {
        return $until !== null && ! CarbonImmutable::parse((string) $until)->isPast();
    }

    /**
     * Neue Verknüpfung sperren, bis die Kontoverwaltung sie freigibt; ein Vermerk «ungeklärt» entfällt damit.
     *
     * @internal `Access\LinkManagement`
     *
     * @param  string|list<string>|null  $triggeredBy  Personen, die das Konto geändert oder das Lösen bestätigt haben; sie geben
     *                                                 nicht selbst frei (VK14). Frühere bleiben vermerkt, bis neu verknüpft ist.
     * @param  string|null  $subject  gelöste Identität: Für sie entsteht bis zur Freigabe kein neues Konto (VK4). Gespeichert wird
     *                                nur ein HMAC.
     * @param  list<string>|null  $involved  Personen, die gelöst haben; sie bestätigen später nicht selbst (VK4 b). Null: unbekannt,
     *                                       dann bestätigt niemand
     * @param  CarbonImmutable|null  $unlinkedAt  Zeitpunkt des Lösens, wenn er früher liegt (Ruheregister); ab dann läuft die Frist
     */
    public static function block(string $issuer, string $accountId, string|array|null $triggeredBy = null, #[\SensitiveParameter] ?string $subject = null, ?CarbonImmutable $unlinkedAt = null, ?array $involved = null): void
    {
        self::assertBlocks();
        $triggeredBy = array_map(strtolower(...), (array) $triggeredBy);
        if ($subject !== null && ! self::identitiesInstalled()) {
            throw new RuntimeException('Tabelle '.self::BLOCKED_IDENTITIES.' fehlt: php artisan vendor:publish --tag=eduksx-federation-migrations, dann php artisan migrate.');
        }
        if ($triggeredBy !== [] && ! self::knowsTrigger()) {
            throw new RuntimeException('Spalte triggered_by_ids fehlt in '.self::BLOCKS.': php artisan vendor:publish --tag=eduksx-federation-migrations, dann php artisan migrate.');
        }
        $expires = ($unlinkedAt?->setTimezone(date_default_timezone_get()) ?? CarbonImmutable::now())->addMonthsNoOverflow(self::IDENTITY_BLOCK_MONTHS);
        DB::transaction(function () use ($issuer, $accountId, $triggeredBy, $subject, $expires, $involved): void {
            $trigger = [];
            if (self::knowsTrigger()) {
                $known = DB::table(self::BLOCKS)->where('issuer', $issuer)->where('account_id', $accountId)->lockForUpdate()->value('triggered_by_ids');
                $people = array_values(array_unique([...self::people($known), ...$triggeredBy]));
                $trigger = ['triggered_by_ids' => $people === [] ? null : json_encode($people, JSON_THROW_ON_ERROR)];
            }
            if (Schema::hasColumn(self::BLOCKS, 'involved_ids')) {
                $row = DB::table(self::BLOCKS)->where('issuer', $issuer)->where('account_id', $accountId)->lockForUpdate()->first(['involved_ids']);
                $known = $row === null ? [] : ($row->involved_ids === null ? null : self::people($row->involved_ids));
                $trigger['released_to_id'] = null;
                $trigger['involved_ids'] = $known === null || $involved === null ? null : json_encode(array_values(array_unique([...$known, ...array_map(strtolower(...), $involved)])), JSON_THROW_ON_ERROR);
            }
            LinkRequests::forgetAccount($accountId);   // ein früherer Entscheid galt für den Stand davor
            DB::table(self::BLOCKS)->upsert([['id' => (string) Str::uuid7(), 'issuer' => $issuer, 'account_id' => $accountId, 'blocked_at' => CarbonImmutable::now(), 'released_until' => null, 'unclear_since' => null, ...$trigger]],
                ['account_id', 'issuer'], ['blocked_at', 'released_until', 'unclear_since', ...array_keys($trigger)]);
            if ($subject !== null && $expires->isFuture()) {
                DB::table(self::BLOCKED_IDENTITIES)->upsert([[
                    'id' => (string) Str::uuid7(), 'account_id' => $accountId, 'issuer' => $issuer,
                    'identity_key' => PseudonymousKey::of(self::IDENTITY_PURPOSE, $issuer."\n".$subject),
                    'expires_at' => $expires,
                ]], ['account_id', 'issuer', 'identity_key'], ['expires_at']);
            }
        });
    }

    /**
     * Bestehende Sperren des Kontos, für die Dauer der Transaktion gesperrt: Aussteller → besteht eine noch nicht genutzte
     * Freigabe? Vor den Verknüpfungen lesen, dann überholt kein gleichzeitiges Verknüpfen.
     *
     * @internal `Access\LinkManagement`
     *
     * @return array<string, bool>
     */
    public static function blocks(string $accountId): array
    {
        $blocks = [];
        foreach (self::blocksInstalled() ? DB::table(self::BLOCKS)->where('account_id', $accountId)->orderBy('id')->lockForUpdate()->get(['issuer', 'released_until']) : [] as $row) {
            $blocks[(string) $row->issuer] = $row->released_until !== null;
        }

        return $blocks;
    }

    /** @return list<string> */
    private static function people(mixed $json): array
    {
        $people = is_string($json) ? json_decode($json, true) : null;

        return is_array($people) ? array_values(array_filter($people, is_string(...))) : [];
    }

    private static function knowsTrigger(): bool
    {
        return self::blocksInstalled() && Schema::hasColumn(self::BLOCKS, 'triggered_by_ids');
    }

    private static function assertBlocks(): void
    {
        if (! self::blocksInstalled()) {
            throw new RuntimeException('Tabelle '.self::BLOCKS.' fehlt: php artisan vendor:publish --tag=eduksx-federation-migrations, dann php artisan migrate.');
        }
    }

    /**
     * Befristet freigeben; false ohne Sperre oder solange das Konto ungeklärt ist.
     *
     * @internal `Access\LinkManagement`
     *
     * @param  string|null  $targetId  statt für das bisherige nur für dieses andere bestehende Konto (VK4 d)
     *
     * @throws FederationFailed `release_by_other`, wenn diese Person das Konto geändert oder das Lösen bestätigt hat (VK14)
     */
    public static function release(string $issuer, string $accountId, CarbonImmutable $until, string $by, ?string $targetId = null): bool
    {
        if ($targetId !== null && self::blocksInstalled() && ! Schema::hasColumn(self::BLOCKS, 'released_to_id')) {
            throw FederationFailed::because('not_configured');   // Migration zu #500 fehlt
        }

        return self::blocksInstalled() && DB::transaction(function () use ($issuer, $accountId, $until, $by, $targetId): bool {
            $block = DB::table(self::BLOCKS)->where('issuer', $issuer)->where('account_id', $accountId)->whereNull('unclear_since')->lockForUpdate()->first();
            if ($block !== null && in_array(strtolower($by), self::people($block->triggered_by_ids ?? null), true)) {
                throw FederationFailed::because('release_by_other');
            }

            if ($block === null) {
                return false;
            }
            $involved = ($block->involved_ids ?? null) === null ? [] : ['involved_ids' => json_encode(array_values(array_unique([...self::people($block->involved_ids), strtolower($by)])), JSON_THROW_ON_ERROR)];
            if ($targetId !== null || Schema::hasColumn(self::BLOCKS, 'released_to_id')) {
                $involved['released_to_id'] = $targetId;
            }
            LinkRequests::forgetAccount($accountId);   // die neue Freigabe braucht einen neuen Entscheid

            return DB::table(self::BLOCKS)->where('id', $block->id)->update(['released_until' => $until] + $involved) === 1;
        });
    }

    private static function blocksInstalled(): bool
    {
        return Schema::hasTable(self::BLOCKS);
    }

    private static function identitiesInstalled(): bool
    {
        return Schema::hasTable(self::BLOCKED_IDENTITIES);
    }

    /**
     * Verknüpfung einer Identität entfernen, ohne Protokoll und ohne Sitzungen zu beenden. Zum Lösen durch Personen dient
     * `Access\LinkManagement`. Eine Verknüpfung eines ruhenden Kontos entfernt sie nicht (`link_ambiguous`).
     */
    public static function unlink(Identity $identity): int
    {
        $accountId = self::accountForSubject($identity->issuer, $identity->subject);
        if ($accountId !== null && self::ambiguous($identity->issuer, $accountId)) {
            throw FederationFailed::because('link_ambiguous');
        }

        return self::remove(['issuer' => $identity->issuer, 'subject' => $identity->subject]);
    }

    /** Pflicht beim Löschen eines Kontos (Auflage P5): alle Verknüpfungen des Kontos entfernen. */
    public static function forgetAccount(string $accountId): int
    {
        return DB::transaction(function () use ($accountId): int {
            if (self::blocksInstalled()) {
                DB::table(self::BLOCKS)->where('account_id', $accountId)->delete();   // zuerst die Sperre, in derselben Reihenfolge wie beim Verknüpfen
            }
            if (self::identitiesInstalled()) {
                DB::table(self::BLOCKED_IDENTITIES)->where('account_id', $accountId)->delete();
            }
            LinkRequests::forgetAccount($accountId);
            LocalExit::forgetAccount($accountId);
            if (self::blocksInstalled() && Schema::hasColumn(self::BLOCKS, 'released_to_id')) {
                DB::table(self::BLOCKS)->where('released_to_id', $accountId)->update(['released_until' => null, 'released_to_id' => null]);
            }
            foreach (self::blocksInstalled() ? ['triggered_by_ids' => null, 'involved_ids' => '[]'] : [] as $column => $none) {
                if (! Schema::hasColumn(self::BLOCKS, $column)) {
                    continue;
                }
                foreach (DB::table(self::BLOCKS)->whereNotNull($column)->lockForUpdate()->get(['id', $column]) as $block) {
                    $people = self::people($block->{$column});
                    $left = array_values(array_diff($people, [strtolower($accountId)]));
                    if ($left !== $people) {
                        DB::table(self::BLOCKS)->where('id', $block->id)->update([$column => $left === [] ? $none : json_encode($left, JSON_THROW_ON_ERROR)]);
                    }
                }
            }

            return self::remove(['account_id' => $accountId]);
        });
    }

    /**
     * Genau diese Verknüpfung entfernen und melden; false, wenn sie inzwischen gelöst ist.
     *
     * @internal `Access\LinkManagement`
     */
    public static function drop(string $linkId): bool
    {
        return self::remove(['id' => $linkId]) === 1;
    }

    /** @param  array<string, string>  $where */
    private static function remove(array $where): int
    {
        return DB::transaction(function () use ($where): int {
            foreach (DB::table(Federation::TABLE)->where($where)->lockForUpdate()->get(['issuer', 'subject', 'account_id']) as $row) {
                event(new IdentityLinkChanged((string) $row->issuer, (string) $row->subject, (string) $row->account_id, false));
            }

            return DB::table(Federation::TABLE)->where($where)->delete();
        });
    }

    /** Ist das Konto mit einem Anbieter verknüpft? (Übergangsfrist AN5, #189) */
    public static function isLinked(string $accountId): bool
    {
        return DB::table(Federation::TABLE)->where('account_id', $accountId)->exists();
    }
}
