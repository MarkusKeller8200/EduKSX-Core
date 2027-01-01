<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Notausgang `eduksx:anmeldemodus local` für Module, die den Rückweg je Organisation nicht gehen können (KONZEPT-ANMELDUNG AU4,
 * #645). Mit dem Wechsel ist jedes Konto gesperrt, das mit Ident verknüpft ist oder war oder Verwaltungsrechte hat; offen bleiben
 * Notfallkonten und rein lokale Konten mit Grundrechten. Jedes gesperrte Konto wird einzeln freigegeben; verknüpfte melden sich
 * erst lokal an, wenn die Kontoverwaltung nach Prüfung der Identität die Verknüpfung gelöst hat (VK14 a).
 *
 * Ein schon vorher deaktiviertes Konto mit Verwaltungsrechten nennt das Modul nicht: Wer es wieder aktiviert, prüft es wie eine Freigabe.
 *
 * Die Sperre steht beim Core, weil solche Module ihre Konten nicht über ihn sperren. Sie endet auch mit der Rückkehr zu Ident.
 *
 * @experimental
 */
final class LocalExit
{
    public const TABLE = 'auth_local_holds';

    /** So viele Arbeitstage muss Ident ausgefallen sein (AU4). */
    public const WORKING_DAYS = 5;

    /** Ist das Konto noch nicht freigegeben? Dann führt auch eine Anmeldung über einen Anbieter nicht hinein. */
    public static function holds(string $accountId): bool
    {
        return self::state($accountId) === 'held';
    }

    /**
     * Gesperrt für die lokale Anmeldung: nicht freigegeben oder freigegeben, aber noch mit Ident verknüpft.
     *
     * @internal {@see AuthMode::allowsLocal()}
     */
    public static function blocksLocal(string $accountId): bool
    {
        $state = self::state($accountId);

        return $state === 'held' || ($state === 'released' && array_filter(self::issuersOf($accountId), IdentAccounts::isIdentIssuer(...)) !== []);
    }

    /**
     * Freigegeben: Die Kontoverwaltung darf die Verknüpfung lösen, das Konto meldet sich danach lokal an.
     *
     * @internal {@see AuthMode::returnsToLocal()}
     */
    public static function released(string $accountId): bool
    {
        return self::state($accountId) === 'released';
    }

    /**
     * Betrifft AU4 dieses Modul? Ja, wenn Ident eingetragen ist oder je ein Konto damit verknüpft war.
     *
     * @internal
     */
    public static function concerns(): bool
    {
        return IdentAccounts::issuer() !== null || IdentAccounts::misconfigured() || self::everLinked() !== [];
    }

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * Liegen zwischen dem Beginn (JJJJ-MM-TT) und heute mindestens fünf Arbeitstage (Montag bis Freitag)?
     *
     * @internal
     */
    public static function lasting(string $since): bool
    {
        $start = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $since) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $since, 'Europe/Zurich') : null;

        return $start instanceof CarbonImmutable && $start->format('Y-m-d') === $since
            && $start->addWeekdays(self::WORKING_DAYS)->lessThanOrEqualTo(CarbonImmutable::now('Europe/Zurich')->startOfDay());
    }

    /**
     * Konten sperren, in der Transaktion des Wechsels.
     *
     * @internal {@see AuthMode::switchToLocalByCommand()}
     *
     * @return int Anzahl
     */
    public static function hold(AccountResolver $accounts): int
    {
        $holds = array_fill_keys(self::everLinked(), 'linked');
        foreach ($accounts instanceof ModeAccounts ? $accounts->activeAccountIds() : [] as $id) {
            $account = isset($holds[$id]) ? null : $accounts->find($id);
            if ($account !== null && $accounts->isPrivileged($account)) {
                $holds[$id] = 'privileged';
            }
        }
        $now = CarbonImmutable::now();
        $rows = [];
        foreach ($holds as $id => $reason) {
            $account = $accounts->find((string) $id);
            if ($account !== null && ! ($accounts instanceof ModeAccounts && $accounts->isEmergency($account))) {
                $rows[strtolower((string) $id)] = ['id' => (string) Str::uuid7(), 'account_id' => (string) $id, 'reason' => $reason, 'held_at' => $now, 'released_at' => null];
            }
        }
        self::clear();
        foreach (array_chunk(array_values($rows), 500) as $chunk) {
            DB::table(self::TABLE)->insert($chunk);
        }

        return count($rows);
    }

    /**
     * @internal `eduksx:anmeldemodus --freigeben`
     *
     * @param  list<string>  $accountIds
     * @return list<string> nicht gesperrte oder unbekannte Konten; dann ist keines freigegeben
     */
    public static function release(array $accountIds): array
    {
        return DB::transaction(function () use ($accountIds): array {
            $open = DB::table(self::TABLE)->whereNull('released_at')->whereIn('account_id', $accountIds)->lockForUpdate()->pluck('account_id')->map(strval(...))->all();
            $missing = array_values(array_diff($accountIds, $open));
            if ($missing === []) {
                DB::table(self::TABLE)->whereIn('account_id', $open)->update(['released_at' => CarbonImmutable::now()]);
            }

            return $missing;
        });
    }

    /**
     * @internal
     *
     * @return list<string> noch gesperrte Konten
     */
    public static function held(): array
    {
        return self::installed() ? array_values(DB::table(self::TABLE)->whereNull('released_at')->orderBy('account_id')->pluck('account_id')->map(strval(...))->all()) : [];
    }

    /**
     * @internal
     *
     * @return list<string> freigegebene Konten, auch noch verknüpfte
     */
    public static function releasedAccounts(): array
    {
        return self::installed() ? array_values(DB::table(self::TABLE)->whereNotNull('released_at')->pluck('account_id')->map(strval(...))->all()) : [];
    }

    /**
     * Die Rückkehr zu Ident beendet alle Sperren: Danach meldet sich wieder nur lokal an, wer das im neuen Modus darf.
     *
     * @internal
     */
    public static function clear(): void
    {
        if (self::installed()) {
            DB::table(self::TABLE)->delete();
        }
    }

    /**
     * Das Konto ist gelöscht.
     *
     * @internal
     */
    public static function forgetAccount(string $accountId): void
    {
        if (self::installed()) {
            DB::table(self::TABLE)->whereIn('account_id', array_unique([$accountId, strtolower($accountId)]))->delete();
        }
    }

    /**
     * Erledigte Zeilen löschen: freigegeben und nicht mehr verknüpft, oder das Konto besteht nicht mehr.
     *
     * @internal `eduksx:anmeldemodus --prune`
     */
    public static function prune(): int
    {
        $accounts = Federation::accounts();
        if (! self::installed() || $accounts === null) {
            return 0;
        }
        $done = [];
        foreach (DB::table(self::TABLE)->get(['id', 'account_id']) as $row) {
            if (! self::holds((string) $row->account_id) && ! self::blocksLocal((string) $row->account_id) || $accounts->find((string) $row->account_id) === null) {
                $done[] = $row->id;
            }
        }
        foreach (array_chunk($done, 500) as $chunk) {
            DB::table(self::TABLE)->whereIn('id', $chunk)->delete();
        }

        return count($done);
    }

    /** @return 'held'|'released'|null */
    private static function state(string $accountId): ?string
    {
        if ($accountId === '' || ! KnownTables::has(self::TABLE)) {
            return null;
        }
        $row = DB::table(self::TABLE)->whereIn('account_id', array_unique([$accountId, strtolower($accountId)]))->first(['released_at']);

        return $row === null ? null : ($row->released_at === null ? 'held' : 'released');
    }

    /** @return list<string> */
    private static function issuersOf(string $accountId): array
    {
        return KnownTables::has(Federation::TABLE) ? array_values(DB::table(Federation::TABLE)->whereIn('account_id', array_unique([$accountId, strtolower($accountId)]))->distinct()->pluck('issuer')->map(strval(...))->all()) : [];
    }

    /**
     * Konten, die mit Ident verknüpft sind oder nach den Sperren und dem Sicherheitsprotokoll (1 Jahr) waren. Im Zweifel eines zu viel.
     *
     * @return list<string>
     */
    private static function everLinked(): array
    {
        $ids = [];
        foreach ([Federation::TABLE, IdentityLinks::BLOCKS] as $table) {
            if (KnownTables::has($table)) {
                $issuers = DB::table($table)->distinct()->pluck('issuer')->map(strval(...))->filter(IdentAccounts::isIdentIssuer(...))->values()->all();
                $ids = [...$ids, ...DB::table($table)->whereIn('issuer', $issuers)->distinct()->pluck('account_id')->map(strval(...))->all()];
            }
        }
        if (SecurityLog::installed()) {
            $others = [];
            foreach ((array) config('eduksx.federation.providers', []) as $key => $provider) {
                if ((is_array($provider) ? $provider['kind'] ?? null : null) !== ProviderKind::Ident->value && (string) $key !== config('eduksx.federation.ident_provider')) {
                    $others[] = (string) $key;
                }
            }
            $events = DB::table(SecurityLog::table())->whereIn('action', ['identity.linked', 'identity.unlinked'])->select(['actor_id', 'target_id', 'action', 'details'])->cursor();
            foreach ($events as $event) {
                $details = json_decode((string) $event->details, true);
                $id = $event->action === 'identity.linked' ? $event->actor_id : $event->target_id;
                if (is_string($id) && ! in_array(is_array($details) ? $details['provider'] ?? null : null, $others, true)) {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
