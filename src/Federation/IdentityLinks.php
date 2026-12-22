<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Verknüpfungen Identität → Konto in `identity_links` (docs/PLAN-OIDC-CLIENT-2026-12.md §2, Auflagen P1 und P5; #219).
 * Schlüssel ist Aussteller und Subjekt, bei Entra ergänzend `tid` und `oid` (KONZEPT-ANMELDUNG §4).
 *
 * @experimental
 */
final class IdentityLinks
{
    /** Gesperrtes Neuverknüpfen nach dem Lösen durch die Kontoverwaltung (VK4). */
    public const BLOCKS = 'identity_link_blocks';

    /**
     * Konto-ID zur Identität; null ohne Verknüpfung. Bei Entra müssen `tid` und `oid` zur gespeicherten passen. Hat das
     * Konto mehrere Verknüpfungen zum selben Aussteller, ruhen alle (`link_ambiguous`, KONZEPT-ANMELDUNG §4a VK8).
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

    /** Subjekt zu Aussteller und Konto-ID (Gegenrichtung zu {@see accountForSubject()}); null ohne Verknüpfung oder wenn mehrere bestehen. */
    public static function subjectForAccount(string $issuer, string $accountId): ?string
    {
        $subjects = DB::table(Federation::TABLE)->where('issuer', $issuer)->where('account_id', $accountId)->limit(2)->pluck('subject');

        return $subjects->count() === 1 ? (string) $subjects->first() : null;
    }

    /** Hat das Konto mehrere Verknüpfungen zum selben Aussteller (Bestand von vor #453)? */
    public static function ambiguous(string $issuer, string $accountId): bool
    {
        return DB::table(Federation::TABLE)->where('issuer', $issuer)->where('account_id', $accountId)->count() > 1;
    }

    /**
     * Verknüpfung anlegen, höchstens eine je Konto und Aussteller (KONZEPT-ANMELDUNG §4a, VK1). Abgewiesen wird eine schon
     * verknüpfte Identität (`already_linked`), ein schon verknüpftes Konto (`account_linked`) und ein Konto, dessen Verknüpfung
     * die Kontoverwaltung gelöst und noch nicht wieder freigegeben hat (`relink_not_released`).
     */
    public static function link(Identity $identity, string $accountId): void
    {
        try {
            DB::transaction(function () use ($identity, $accountId): void {
                if (! self::known($identity) && self::linkedTo($identity->issuer, $accountId)) {
                    throw FederationFailed::because('account_linked');   // auch solange die Migration mit dem Index fehlt
                }
                self::assertReleased($identity->issuer, $accountId);
                DB::table(Federation::TABLE)->insert([
                    'id' => (string) Str::uuid7(),
                    'issuer' => $identity->issuer,
                    'subject' => $identity->subject,
                    'account_id' => $accountId,
                    'tenant_id' => $identity->tenantId,
                    'object_id' => $identity->objectId,
                    'linked_at' => CarbonImmutable::now(),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw FederationFailed::because(self::known($identity) ? 'already_linked' : 'account_linked');
        }
    }

    private static function known(Identity $identity): bool
    {
        return DB::table(Federation::TABLE)->where('issuer', $identity->issuer)->where('subject', $identity->subject)->exists();
    }

    private static function linkedTo(string $issuer, string $accountId): bool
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
        if ($block->released_until === null || CarbonImmutable::parse((string) $block->released_until, 'UTC')->isPast()) {
            throw FederationFailed::because('relink_not_released');
        }
        DB::table(self::BLOCKS)->where('id', $block->id)->delete();
    }

    /**
     * Neue Verknüpfung sperren, bis die Kontoverwaltung sie freigibt.
     *
     * @internal `Access\LinkManagement`
     */
    public static function block(string $issuer, string $accountId): void
    {
        if (self::blocksInstalled()) {
            DB::table(self::BLOCKS)->upsert([['id' => (string) Str::uuid7(), 'issuer' => $issuer, 'account_id' => $accountId, 'blocked_at' => CarbonImmutable::now(), 'released_until' => null]], ['account_id', 'issuer'], ['blocked_at', 'released_until']);
        }
    }

    /**
     * Befristet freigeben; false ohne Sperre.
     *
     * @internal `Access\LinkManagement`
     */
    public static function release(string $issuer, string $accountId, CarbonImmutable $until): bool
    {
        return self::blocksInstalled() && DB::table(self::BLOCKS)->where('issuer', $issuer)->where('account_id', $accountId)->update(['released_until' => $until]) === 1;
    }

    private static function blocksInstalled(): bool
    {
        return Schema::hasTable(self::BLOCKS);
    }

    /** Verknüpfung einer Identität lösen. */
    public static function unlink(Identity $identity): int
    {
        return DB::table(Federation::TABLE)->where('issuer', $identity->issuer)->where('subject', $identity->subject)->delete();
    }

    /** Pflicht beim Löschen eines Kontos (Auflage P5): alle Verknüpfungen des Kontos entfernen. */
    public static function forgetAccount(string $accountId): int
    {
        if (self::blocksInstalled()) {
            DB::table(self::BLOCKS)->where('account_id', $accountId)->delete();
        }

        return DB::table(Federation::TABLE)->where('account_id', $accountId)->delete();
    }

    /** Ist das Konto mit einem Anbieter verknüpft? (Übergangsfrist AN5, #189) */
    public static function isLinked(string $accountId): bool
    {
        return DB::table(Federation::TABLE)->where('account_id', $accountId)->exists();
    }
}
