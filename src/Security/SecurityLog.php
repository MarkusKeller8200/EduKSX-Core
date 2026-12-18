<?php

namespace EduKSX\Core\Security;

use EduKSX\Core\Data\Actor;
use EduKSX\Core\Data\DataChanges;
use EduKSX\Core\Data\Masking;
use EduKSX\Core\RequestId;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Sicherheitsprotokoll (DB-Standard A7, DB-E7, KONZEPT-PROTOKOLLIERUNG §3): Anmeldungen, Rechteänderungen, Debug ein
 * und aus, Exporte, Protokollpakete, Lesezugriffe auf besonders schützenswerte Daten (DB B11).
 *
 * - Einträge sind unveränderlich und **hash-verkettet**: jeder Eintrag trägt den Hash des vorherigen. verify() findet
 *   geänderte, gelöschte oder eingeschobene Einträge.
 * - Prüfpunkt (letzter Hash) täglich ausserhalb der Datenbank: Befehl `eduksx:sicherheitsprotokoll` schreibt ihn ins
 *   Protokoll (Protokollspeicher des Betriebs, Leitstand).
 * - Jeder Eintrag geht zusätzlich als Kopie ins Anwendungsprotokoll (`eduksx.security.<aktion>`).
 * - Angaben (`details`) werden maskiert; Inhalte, Tokens und Geheimnisse gehören nie hinein.
 * - Ziel (`target`) und Ergebnis (`result`) sind eigene Felder und Teil der Kette, sobald die Tabelle die Spalten
 *   dazu hat (Migration 2026_12_18_000500); ohne sie stehen beide in den Angaben.
 * - Frist 1 Jahr (DB-E15), danach löscht `eduksx:sicherheitsprotokoll --prune`; die Kette beginnt dann beim ältesten
 *   verbliebenen Eintrag.
 *
 *     SecurityLog::record('roles.changed', $organizationId, ['user_id' => $id, 'role' => 'editor'], 'Antrag 12');
 *
 * @api
 */
final class SecurityLog
{
    /** Aktionen: Kleinbuchstaben, mit Punkt gegliedert, z. B. `debug.enabled`, `logs.package_created`. */
    public const ACTION_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/';

    /** Ergebnis eines Schritts (#188): ausgeführt, von einer Regel abgelehnt, technisch gescheitert. */
    public const RESULTS = ['ok', 'denied', 'failed'];

    private const ATTEMPTS = 5;

    /**
     * @param  array<string, mixed>  $details  IDs und Kennzahlen, keine Inhalte
     * @return string event_id
     */
    public static function record(string $action, ?string $organizationId = null, array $details = [], ?string $reason = null, ?Actor $actor = null): string
    {
        return self::write($action, $organizationId, $details, $reason, $actor, null, null);
    }

    /**
     * Schritt mit Ziel und Ergebnis festhalten (#188). Beide Angaben gehören zur Kette (Hash-Version 2).
     *
     * @param  array{type: string, id: string}|null  $target  Ziel des Schritts: Art (z. B. `assignment`, `account`) und stabile ID
     * @param  string|null  $result  {@see RESULTS}: `ok`, `denied` (von einer Regel abgelehnt) oder `failed` (technisch gescheitert)
     * @param  array<string, mixed>  $details  IDs und Kennzahlen, keine Inhalte
     * @return string event_id
     */
    public static function step(string $action, ?array $target, ?string $result, ?string $organizationId = null, array $details = [], ?string $reason = null, ?Actor $actor = null): string
    {
        return self::write($action, $organizationId, $details, $reason, $actor, $target, $result);
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  array{type: string, id: string}|null  $target
     */
    private static function write(string $action, ?string $organizationId, array $details, ?string $reason, ?Actor $actor, ?array $target, ?string $result): string
    {
        if (preg_match(self::ACTION_PATTERN, $action) !== 1 || strlen($action) > 60) {
            throw new InvalidArgumentException("Aktion «{$action}» passt nicht zum Muster (z. B. debug.enabled).");
        }
        if ($result !== null && ! in_array($result, self::RESULTS, true)) {
            throw new InvalidArgumentException('Ergebnis: nur ok, denied oder failed.');
        }
        if ($target !== null && (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $target['type']) !== 1 || $target['id'] === '' || strlen($target['id']) > 255)) {
            throw new InvalidArgumentException('Ziel: Art in Kleinbuchstaben (höchstens 40 Zeichen) und eine ID (höchstens 255 Zeichen).');
        }
        $actor ??= DataChanges::actor();
        $details = Masking::fromConfig()->array($details);
        $reason = $reason !== null && $reason !== '' ? mb_substr(Masking::text($reason), 0, 500) : null;
        $requestId = RequestId::fromContext();
        $eventId = (string) Str::uuid7();

        $row = [
            'event_id' => $eventId,
            'occurred_at' => now()->utc()->toDateTimeString(),
            'organization_id' => $organizationId !== null ? strtolower($organizationId) : null,
            'action' => $action,
            'actor_type' => mb_substr($actor->type, 0, 20),
            'actor_id' => $actor->id !== null ? strtolower($actor->id) : null,
            'actor_ref' => $actor->id !== null ? self::actorRef($eventId, strtolower($actor->id)) : null,
            'reason' => $reason,
            'details' => $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'request_id' => is_string($requestId) ? mb_substr($requestId, 0, 100) : null,
        ];

        if ($target !== null || $result !== null) {
            if (Schema::hasColumn(self::table(), 'hash_version')) {
                $row += [
                    'target_type' => $target['type'] ?? null,
                    'target_id' => $target !== null ? strtolower($target['id']) : null,
                    'target_ref' => $target !== null ? self::actorRef($eventId, strtolower($target['id'])) : null,
                    'result' => $result,
                    'hash_version' => 2,
                ];
            } else {
                // Tabelle ohne die neuen Spalten: Ziel und Ergebnis stehen in den Angaben, die Kette bleibt beim bisherigen Format
                $details = [...$details, ...($target !== null ? ['target_type' => $target['type'], 'target_id' => strtolower($target['id'])] : []), ...($result !== null ? ['result' => $result] : [])];
                $row['details'] = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        // Gleichzeitige Einträge: previous_hash ist eindeutig – wer verliert, hängt sich an den neuen letzten Eintrag
        for ($attempt = 1; ; $attempt++) {
            try {
                DB::transaction(function () use (&$row): void {
                    $last = DB::table(self::table())->orderByDesc('id')->lockForUpdate()->value('hash');
                    $row['previous_hash'] = is_string($last) ? $last : null;
                    $row['hash'] = self::hash($row);
                    DB::table(self::table())->insert($row);
                });
                break;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }
                usleep(random_int(1_000, 20_000));
            }
        }

        Log::info('eduksx.security.'.$action, array_filter([
            'security_event_id' => $eventId,
            'organization_id' => $row['organization_id'],
            'actor_type' => $row['actor_type'],
            'details' => $details === [] ? null : $details,
        ], fn (mixed $v): bool => $v !== null));

        return $eventId;
    }

    /**
     * Kette prüfen, vom ältesten verbliebenen Eintrag an.
     *
     * @return array{valid: bool, entries: int, last_event_id: ?string, last_hash: ?string, broken_at: ?string}
     */
    public static function verify(): array
    {
        $previous = null;
        $count = 0;
        $last = null;
        $broken = null;
        DB::table(self::table())->orderBy('id')->chunk(500, function ($rows) use (&$previous, &$count, &$last, &$broken): bool {
            foreach ($rows as $row) {
                $data = (array) $row;
                $linked = $count === 0 || $data['previous_hash'] === $previous;
                $actorOk = $data['actor_id'] === null || hash_equals((string) $data['actor_ref'], self::actorRef((string) $data['event_id'], strtolower((string) $data['actor_id'])));
                $actorOk = $actorOk && (($data['target_id'] ?? null) === null || hash_equals((string) ($data['target_ref'] ?? ''), self::actorRef((string) $data['event_id'], strtolower((string) $data['target_id']))));
                if (! $linked || ! $actorOk || ! hash_equals((string) $data['hash'], self::hash($data))) {
                    $broken = (string) $data['event_id'];

                    return false;
                }
                $previous = (string) $data['hash'];
                $last = (string) $data['event_id'];
                $count++;
            }

            return true;
        });

        return [
            'valid' => $broken === null,
            'entries' => $count,
            'last_event_id' => $last,
            'last_hash' => $broken === null ? $previous : null,
            'broken_at' => $broken,
        ];
    }

    /**
     * Prüfpunkt für die Ablage ausserhalb der Datenbank (A7): Prüfung und letzter Hash als Protokolleintrag.
     *
     * @return array{valid: bool, entries: int, last_event_id: ?string, last_hash: ?string, broken_at: ?string}
     */
    public static function checkpoint(): array
    {
        $result = self::verify();
        $result['valid']
            ? Log::info('eduksx.security.checkpoint', $result)
            : Log::critical('eduksx.security.chain_broken', $result);

        return $result;
    }

    /** Einträge älter als die Frist löschen (DB-E15: 1 Jahr). */
    public static function prune(?int $days = null): int
    {
        $days ??= (int) config('eduksx.security_log.retention_days', 365);

        return DB::table(self::table())->where('occurred_at', '<', now()->utc()->subDays($days)->toDateTimeString())->delete();
    }

    /**
     * Kontolöschung: Bezug auf die Person entfernen, als handelnde Person und als Ziel; die Pseudonyme `actor_ref`
     * und `target_ref` halten die Kette gültig.
     */
    public static function forget(string $actorId): int
    {
        $count = DB::table(self::table())->where('actor_id', strtolower($actorId))->update(['actor_id' => null]);
        if (Schema::hasColumn(self::table(), 'hash_version')) {
            $count += DB::table(self::table())->where('target_id', strtolower($actorId))->update(['target_id' => null]);
        }

        return $count;
    }

    /** Tabelle angelegt (Migration veröffentlicht)? */
    public static function installed(): bool
    {
        return Schema::hasTable(self::table());
    }

    public static function table(): string
    {
        return (string) config('eduksx.security_log.table', 'security_events');
    }

    /** @param  array<string, mixed>  $row */
    private static function hash(array $row): string
    {
        $fields = ['event_id', 'occurred_at', 'organization_id', 'action', 'actor_type', 'actor_ref', 'reason', 'details', 'request_id', 'previous_hash'];
        if (($row['hash_version'] ?? null) !== null) {
            // Version 2: Ziel und Ergebnis gehören zur Kette; ältere Einträge behalten ihre Feldliste
            $fields = [...$fields, 'target_type', 'target_ref', 'result', 'hash_version'];
        }
        $values = [];
        foreach ($fields as $field) {
            $value = $row[$field] ?? null;
            $values[] = $value === null ? null : (string) $value;
        }

        return hash('sha256', (string) json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function actorRef(string $eventId, string $actorId): string
    {
        return hash('sha256', $eventId.'|'.$actorId);
    }
}
