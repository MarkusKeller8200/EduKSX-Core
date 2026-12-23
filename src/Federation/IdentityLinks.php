<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use EduKSX\Core\Federation\Events\IdentityLinkChanged;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Verknüpfungen Identität → Konto in `identity_links` (docs/PLAN-OIDC-CLIENT-2026-12.md §2, Auflagen P1 und P5; #219).
 * Schlüssel ist Aussteller und Subjekt, bei Entra ergänzend `tid` und `oid` (KONZEPT-ANMELDUNG §4).
 *
 * @experimental
 */
final class IdentityLinks
{
    /** Gesperrt nach dem Lösen durch die Kontoverwaltung (VK4) oder ungeklärt nach einer Löschung beim Aussteller (VK10). */
    public const BLOCKS = 'identity_link_blocks';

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
        self::linkedTo($issuer, $accountId) ? $row->delete() : $row->update(['unclear_since' => null]);
    }

    /**
     * Verknüpfung anlegen, höchstens eine je Konto und Aussteller (KONZEPT-ANMELDUNG §4a, VK1). Abgewiesen wird eine schon
     * verknüpfte Identität (`already_linked`), ein schon verknüpftes Konto (`account_linked`), ein ungeklärtes Konto
     * (`link_ambiguous`), ein Konto, dessen Verknüpfung die Kontoverwaltung gelöst und noch nicht wieder freigegeben hat
     * (`relink_not_released`), und ein Notfallkonto (`link_refused`, VK5).
     */
    public static function link(Identity $identity, string $accountId): void
    {
        $accounts = Federation::accounts();
        if ($accounts instanceof ModeAccounts && ($account = $accounts->find($accountId)) !== null && $accounts->isEmergency($account)) {
            throw FederationFailed::because('link_refused');   // VK5, MX10
        }
        try {
            DB::transaction(function () use ($identity, $accountId): void {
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
                self::assertReleased($identity->issuer, $accountId);
                event(new IdentityLinkChanged($identity->issuer, $identity->subject, $accountId, true));
            });
        } catch (ErasureRegisterUnavailable $e) {
            Log::error('eduksx.federation.link_not_recorded', ['error' => $e->getMessage()]);   // Ruheregister nicht verfügbar (F108 m)

            throw FederationFailed::because('not_configured');
        } catch (UniqueConstraintViolationException) {
            throw FederationFailed::because(self::known($identity) ? 'already_linked' : 'account_linked');
        }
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
        if ($block->released_until === null || CarbonImmutable::parse((string) $block->released_until, 'UTC')->isPast()) {
            throw FederationFailed::because('relink_not_released');
        }
        DB::table(self::BLOCKS)->where('id', $block->id)->delete();
    }

    /**
     * Neue Verknüpfung sperren, bis die Kontoverwaltung sie freigibt; ein Vermerk «ungeklärt» entfällt damit.
     *
     * @internal `Access\LinkManagement`
     *
     * @param  string|null  $triggeredBy  Person, die das Konto geändert hat; sie gibt nicht selbst frei (VK14). Frühere Personen
     *                                    bleiben vermerkt, bis neu verknüpft ist.
     */
    public static function block(string $issuer, string $accountId, ?string $triggeredBy = null): void
    {
        self::assertBlocks();
        if ($triggeredBy !== null && ! self::knowsTrigger()) {
            throw new RuntimeException('Spalte triggered_by_ids fehlt in '.self::BLOCKS.': php artisan vendor:publish --tag=eduksx-federation-migrations, dann php artisan migrate.');
        }
        DB::transaction(function () use ($issuer, $accountId, $triggeredBy): void {
            $trigger = [];
            if (self::knowsTrigger()) {
                $known = DB::table(self::BLOCKS)->where('issuer', $issuer)->where('account_id', $accountId)->lockForUpdate()->value('triggered_by_ids');
                $people = array_values(array_unique([...self::people($known), ...($triggeredBy !== null ? [strtolower($triggeredBy)] : [])]));
                $trigger = ['triggered_by_ids' => $people === [] ? null : json_encode($people, JSON_THROW_ON_ERROR)];
            }
            DB::table(self::BLOCKS)->upsert([['id' => (string) Str::uuid7(), 'issuer' => $issuer, 'account_id' => $accountId, 'blocked_at' => CarbonImmutable::now(), 'released_until' => null, 'unclear_since' => null, ...$trigger]],
                ['account_id', 'issuer'], ['blocked_at', 'released_until', 'unclear_since', ...array_keys($trigger)]);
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
     * @throws FederationFailed `release_by_other`, wenn diese Person das Konto geändert hat (VK14)
     */
    public static function release(string $issuer, string $accountId, CarbonImmutable $until, string $by): bool
    {
        return self::blocksInstalled() && DB::transaction(function () use ($issuer, $accountId, $until, $by): bool {
            $block = DB::table(self::BLOCKS)->where('issuer', $issuer)->where('account_id', $accountId)->whereNull('unclear_since')->lockForUpdate()->first();
            if ($block !== null && in_array(strtolower($by), self::people($block->triggered_by_ids ?? null), true)) {
                throw FederationFailed::because('release_by_other');
            }

            return $block !== null && DB::table(self::BLOCKS)->where('id', $block->id)->update(['released_until' => $until]) === 1;
        });
    }

    private static function blocksInstalled(): bool
    {
        return Schema::hasTable(self::BLOCKS);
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
                DB::table(self::BLOCKS)->where('account_id', $accountId)->delete();
                if (self::knowsTrigger()) {
                    foreach (DB::table(self::BLOCKS)->whereNotNull('triggered_by_ids')->lockForUpdate()->get(['id', 'triggered_by_ids']) as $block) {
                        $people = self::people($block->triggered_by_ids);
                        $left = array_values(array_diff($people, [strtolower($accountId)]));
                        if ($left !== $people) {
                            DB::table(self::BLOCKS)->where('id', $block->id)->update(['triggered_by_ids' => $left === [] ? null : json_encode($left, JSON_THROW_ON_ERROR)]);
                        }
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
