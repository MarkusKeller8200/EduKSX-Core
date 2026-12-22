<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Federation\Events\IdentityLinkChanged;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Verknüpfungen Identität → Konto in `identity_links` (docs/PLAN-OIDC-CLIENT-2026-12.md §2, Auflagen P1 und P5; #219).
 * Schlüssel ist Aussteller und Subjekt, bei Entra ergänzend `tid` und `oid` (KONZEPT-ANMELDUNG §4).
 *
 * @experimental
 */
final class IdentityLinks
{
    /** Konto-ID zur Identität; null ohne Verknüpfung. Bei Entra müssen `tid` und `oid` zur gespeicherten passen. */
    public static function accountFor(Identity $identity): ?string
    {
        $row = DB::table(Federation::TABLE)->where('issuer', $identity->issuer)->where('subject', $identity->subject)->first();
        if ($row === null) {
            return null;
        }
        if ($row->tenant_id !== $identity->tenantId || $row->object_id !== $identity->objectId) {
            throw FederationFailed::because('tenant');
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

    /** Subjekt zu Aussteller und Konto-ID (Gegenrichtung zu {@see accountForSubject()}); null ohne Verknüpfung. */
    public static function subjectForAccount(string $issuer, string $accountId): ?string
    {
        $subject = DB::table(Federation::TABLE)->where('issuer', $issuer)->where('account_id', $accountId)->orderBy('linked_at')->value('subject');

        return $subject === null ? null : (string) $subject;
    }

    /** Verknüpfung anlegen; eine schon verknüpfte Identität wird abgewiesen (`already_linked`). */
    public static function link(Identity $identity, string $accountId): void
    {
        $accounts = Federation::accounts();
        $account = $accounts instanceof ModeAccounts ? $accounts->find($accountId) : null;
        if ($account !== null && $accounts->isEmergency($account)) {
            throw FederationFailed::because('link_refused');   // ein Notfallkonto wird nie verknüpft (MX10)
        }
        try {
            DB::transaction(function () use ($identity, $accountId): void {
                DB::table(Federation::TABLE)->insert([
                    'id' => (string) Str::uuid7(),
                    'issuer' => $identity->issuer,
                    'subject' => $identity->subject,
                    'account_id' => $accountId,
                    'tenant_id' => $identity->tenantId,
                    'object_id' => $identity->objectId,
                    'linked_at' => CarbonImmutable::now(),
                ]);
                event(new IdentityLinkChanged($identity->issuer, $identity->subject, $accountId, true));
            });
        } catch (UniqueConstraintViolationException) {
            throw FederationFailed::because('already_linked');
        }
    }

    /** Verknüpfung einer Identität lösen. */
    public static function unlink(Identity $identity): int
    {
        return self::remove(['issuer' => $identity->issuer, 'subject' => $identity->subject]);
    }

    /** Pflicht beim Löschen eines Kontos (Auflage P5): alle Verknüpfungen des Kontos entfernen. */
    public static function forgetAccount(string $accountId): int
    {
        return self::remove(['account_id' => $accountId]);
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
