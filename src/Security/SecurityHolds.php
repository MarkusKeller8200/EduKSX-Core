<?php

namespace EduKSX\Core\Security;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use EduKSX\Core\Data\Actor;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Halt im Sicherheitsprotokoll (#188, K4; DB-Standard A7a Regel 8, Rollenkonzept E40): Solange ein Sicherheitsvorfall,
 * ein Auskunftsgesuch oder ein Verfahren läuft, bleibt eine **benannte Auswahl** von Einträgen über die Frist hinaus
 * erhalten. Einen Halt für eine ganze Organisation gibt es nicht.
 *
 * - Ein Halt gehört zu einer Organisation, trägt eine Geschäftsnummer und ein Datum der Überprüfung (höchstens ein
 *   Jahr voraus; {@see extend()} verlängert nach erneuter Prüfung).
 * - Setzen, Verlängern und Aufheben stehen im Sicherheitsprotokoll, ohne Geschäftsnummer.
 * - Wird ein Konto gelöscht, während seine Einträge gehalten sind, bleiben sie bis zum Ende des Halts; beim
 *   Aufheben wird nachgeholt, was ohne Halt geschehen wäre (Bezug entfernen oder Eintrag leeren). Halten mehrere Halte
 *   denselben Eintrag, trägt jeder die Vormerkung; nachgeholt wird mit dem letzten (#410).
 * - Ein Halt dauert höchstens {@see MAX_YEARS} Jahre ab dem Setzen ({@see expire()} hebt ihn danach auf; wer länger
 *   braucht, setzt einen neuen Halt mit neuer Begründung). Ist die Überprüfung fällig, wirkt der Halt weiter; nach
 *   {@see ESCALATE_DAYS} Tagen meldet {@see escalate()} ihn als Ereignis {@see SecurityHoldOverdue} (F78 b).
 * - Der Baustein prüft keine Rechte: Die aufrufende Stelle stellt sicher, dass nur befugte Personen einen Halt
 *   setzen oder aufheben.
 *
 *     $hold = SecurityHolds::place($organizationId, 'ISV-2026-014', SecurityHolds::INCIDENT,
 *         ['target' => ['type' => 'account', 'id' => $accountId], 'from' => $from], now()->addMonths(3), $responsibleId);
 *     SecurityHolds::release($organizationId, $hold);
 *
 * @api
 */
final class SecurityHolds
{
    public const INCIDENT = 'incident';

    public const REQUEST = 'request';

    public const PROCEEDING = 'proceeding';

    public const KINDS = [self::INCIDENT, self::REQUEST, self::PROCEEDING];

    public const TABLE = 'security_holds';

    public const ENTRIES = 'security_hold_entries';

    /** Anträge auf einen Halt (Baustein `Access\AuditHolds`). */
    public const REQUESTS = 'security_hold_requests';

    /** Art des Ziels in den Einträgen zu einem Antrag. */
    public const REQUEST_TARGET = 'security_hold_request';

    /** Höchstdauer eines Halts in Jahren ab dem Setzen (Entscheid 18.12.2026, F78 b). */
    public const MAX_YEARS = 5;

    /** Tage nach der fälligen Überprüfung, bis der Halt dem Schulpräsidium gemeldet wird (F78 b). */
    public const ESCALATE_DAYS = 30;

    /** Geschäftsnummer: ein Aktenzeichen ohne Leerzeichen, damit kein Name hineingerät. */
    public const CASE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,99}$/';

    /** @var array<string, Closure(string, string, array<string, mixed>): int> Tabelle → Einträge unter den Halt nehmen */
    private static array $also = [];

    /**
     * Ein Halt erfasst auch Einträge eines weiteren Protokolls (Architektur KONZEPT-ROLLEN §8i DT7, #558). `$table` ordnet sie dem Halt über
     * `security_hold_id` zu; `$place` erhält Organisation, Halt und Auswahl und gibt die Anzahl zurück. Mit dem Halt fallen die Zeilen weg.
     *
     * @param  (Closure(string, string, array<string, mixed>): int)|null  $place
     */
    public static function alsoHold(string $table, ?Closure $place): void
    {
        unset(self::$also[$table]);
        if ($place !== null) {
            self::$also[$table] = $place;
        }
    }

    private static function alsoHeld(string $holdId, bool $delete = false): int
    {
        $count = 0;
        foreach (array_keys(self::$also) as $table) {
            if (Schema::hasTable($table)) {
                $rows = DB::table($table)->where('security_hold_id', $holdId);
                $count += $delete ? $rows->delete() : $rows->count();
            }
        }

        return $count;
    }

    /** Tabellen angelegt (Migration 2026_12_18_000800)? */
    public static function installed(): bool
    {
        return Schema::hasTable(self::ENTRIES) && Schema::hasTable(self::TABLE);
    }

    /**
     * Halt auf eine Auswahl setzen.
     *
     * @param  string  $caseRef  Geschäftsnummer des Vorfalls, Gesuchs oder Verfahrens; keine Namen
     * @param  array{event_ids?: list<string>, actor_id?: string, account_id?: string, target?: array{type: string, id: string}, from?: DateTimeInterface, to?: DateTimeInterface}  $select  Auswahl: einzelne Einträge, eine handelnde Person (UUID oder Kennung aus Ident, zeichengenau) oder ein Ziel, wahlweise mit Zeitraum; `account_id` ergänzt `actor_id` um das Konto derselben Person im Modul (#428)
     * @param  string|null  $responsibleId  Konto der verantwortlichen Person
     * @return string ID des Halts
     *
     * @throws InvalidArgumentException bei fehlender Auswahl, unbekannter Art oder einem Datum ausserhalb eines Jahres
     */
    public static function place(string $organizationId, string $caseRef, string $kind, array $select, DateTimeInterface $reviewOn, ?string $responsibleId = null, ?Actor $actor = null): string
    {
        self::assertInstalled();
        $organizationId = strtolower($organizationId);
        $caseRef = trim($caseRef);
        if (! Str::isUuid($organizationId) || preg_match(self::CASE_PATTERN, $caseRef) !== 1 || ! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Halt: Organisation, Geschäftsnummer (Buchstaben, Ziffern, Punkt, Strich, Schrägstrich; höchstens 100 Zeichen, keine Namen) und Art (incident, request, proceeding) sind Pflicht.');
        }
        $events = $select['event_ids'] ?? [];
        $actorId = $select['actor_id'] ?? null;
        $accountId = is_string($select['account_id'] ?? null) && Str::isUuid($select['account_id']) ? strtolower($select['account_id']) : null;
        $target = $select['target'] ?? null;
        if ($events === [] && $actorId === null && $target === null) {
            throw new InvalidArgumentException('Halt: Auswahl fehlt (Einträge, handelnde Person oder Ziel). Einen Halt für die ganze Organisation gibt es nicht.');
        }
        $review = self::reviewDate($reviewOn);

        $query = DB::table(SecurityLog::table())->where('organization_id', $organizationId)->whereNull('erased_at');
        if ($events !== []) {
            $query->whereIn('event_id', array_map(strtolower(...), $events));
        }
        $byRef = null;
        if ($actorId !== null) {
            if (Str::isUuid($actorId)) {
                $query->whereIn('actor_id', array_values(array_unique([strtolower($actorId), $accountId ?? strtolower($actorId)])));
            } elseif ($actorId === '' || strlen($actorId) > 255 || preg_match('/[@\s]/', $actorId) === 1) {
                throw new InvalidArgumentException('Halt: Die handelnde Person braucht eine UUID oder eine Kennung aus Ident ohne Leerzeichen und @.');
            } else {
                // Kennung aus Ident ohne UUID (HI3): steht zeichengenau in den Angaben (`by`); Vorauswahl hier (`%` und `_` weiten sie nur), genau unten
                $byRef = $actorId;
                $like = '%'.addcslashes(trim((string) json_encode($actorId, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '"'), '%_\\').'%';
                $query->where(function (Builder $q) use ($like, $accountId): void {
                    $q->where(fn (Builder $by) => $by->whereNull('actor_id')->whereRaw("cast(details as text) like ? escape '\\'", [$like]));
                    if ($accountId !== null) {
                        $q->orWhere('actor_id', $accountId);   // Anmeldungen über Ident stehen mit dem Konto im Modul (#428)
                    }
                });
            }
        }
        if ($target !== null && $target['type'] === SecurityLogReader::RECORD) {
            SecurityLogReader::whereRecord($query, $target['id']);   // Referenzen stehen in den Angaben, nicht als Ziel (#299)
        } elseif ($target !== null) {
            $query->where('target_type', $target['type'])->where('target_id', strtolower($target['id']));
        }
        if (isset($select['from'])) {
            $query->where('occurred_at', '>=', CarbonImmutable::instance($select['from'])->utc()->toDateTimeString());
        }
        if (isset($select['to'])) {
            $query->where('occurred_at', '<=', CarbonImmutable::instance($select['to'])->utc()->toDateTimeString());
        }
        $ids = $byRef === null ? $query->orderBy('id')->pluck('id')->all() : $query->orderBy('id')->get(['id', 'actor_id', 'details'])
            ->filter(function (object $row) use ($byRef): bool {
                if ($row->actor_id !== null) {
                    return true;   // über das Konto im Modul gefunden
                }
                $details = is_string($row->details) ? json_decode($row->details, true) : null;

                return is_array($details) && ($details['by'] ?? null) === $byRef;
            })->pluck('id')->all();
        if ($ids === [] && ($target === null || self::$also === [])) {
            throw new InvalidArgumentException('Halt: Die Auswahl trifft keinen Eintrag dieser Organisation.');
        }

        $holdId = (string) Str::uuid7();
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $also = DB::transaction(function () use ($holdId, $organizationId, $kind, $caseRef, $responsibleId, $review, $ids, $now, $select): int {
            DB::table(self::TABLE)->insert([
                'id' => $holdId, 'organization_id' => $organizationId, 'kind' => $kind, 'case_ref' => $caseRef,
                'responsible_id' => $responsibleId !== null && $responsibleId !== '' ? strtolower($responsibleId) : null,
                'review_on' => $review, 'released_at' => null, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $withClear = Schema::hasColumn(self::ENTRIES, 'clear_erasable');
            self::lockEvents($ids);
            foreach (array_chunk($ids, 200) as $chunk) {
                // Vormerkungen eines laufenden Halts auf denselben Eintrag übernehmen, sonst gehen sie mit ihm verloren (#410)
                $modes = $clear = [];
                foreach (DB::table(self::ENTRIES)->whereIn('security_event_id', $chunk)->get() as $entry) {
                    $event = (int) $entry->security_event_id;
                    $modes[$event] = self::mergeForget($modes[$event] ?? null, $entry->forget_mode !== null ? (string) $entry->forget_mode : null);
                    $clear[$event] = ($clear[$event] ?? false) || ($withClear && (bool) $entry->clear_erasable);
                }
                DB::table(self::ENTRIES)->insert(array_map(fn (mixed $id): array => [
                    'id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'security_hold_id' => $holdId,
                    'security_event_id' => (int) $id, 'forget_mode' => $modes[(int) $id] ?? null, 'created_at' => $now, 'updated_at' => $now,
                ] + ($withClear ? ['clear_erasable' => $clear[(int) $id] ?? false] : []), $chunk));
            }
            $also = array_sum(array_map(fn (Closure $place): int => $place($organizationId, $holdId, $select), self::$also));
            if ($ids === [] && $also === 0) {
                throw new InvalidArgumentException('Halt: Die Auswahl trifft keinen Eintrag dieser Organisation.');
            }

            return $also;
        });
        SecurityLog::step('security_log.hold_placed', ['type' => 'security_hold', 'id' => $holdId], 'ok', $organizationId,
            ['kind' => $kind, 'entries' => count($ids) + $also, 'review_on' => $review], null, $actor);

        return $holdId;
    }

    /**
     * Datum der Überprüfung neu setzen, nachdem der Halt erneut geprüft wurde.
     *
     * @throws InvalidArgumentException bei unbekanntem oder aufgehobenem Halt oder über die Höchstdauer hinaus
     */
    public static function extend(string $organizationId, string $holdId, DateTimeInterface $reviewOn, ?Actor $actor = null): void
    {
        self::assertInstalled();
        $review = self::reviewDate($reviewOn);
        $created = DB::table(self::TABLE)->where('id', strtolower($holdId))->where('organization_id', strtolower($organizationId))
            ->whereNull('released_at')->value('created_at');
        if (is_string($created) && $review > CarbonImmutable::parse($created, 'UTC')->addYears(self::MAX_YEARS)->toDateString()) {
            throw new InvalidArgumentException('Halt: Ein Halt dauert höchstens '.self::MAX_YEARS.' Jahre; danach braucht es einen neuen Halt mit neuer Begründung.');
        }
        $changed = DB::table(self::TABLE)->where('id', strtolower($holdId))->where('organization_id', strtolower($organizationId))
            ->whereNull('released_at')->update(['review_on' => $review, 'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString()]);
        if ($changed !== 1) {
            throw new InvalidArgumentException('Halt: unbekannt oder bereits aufgehoben.');
        }
        SecurityLog::step('security_log.hold_extended', ['type' => 'security_hold', 'id' => strtolower($holdId)], 'ok', strtolower($organizationId),
            ['review_on' => $review], null, $actor);
    }

    /**
     * Halt aufheben. Die Einträge fallen wieder unter ihre Frist; Einträge eines inzwischen gelöschten Kontos werden
     * sofort zur leeren Hülle.
     *
     * @return int Anzahl der freigegebenen Einträge
     *
     * @throws InvalidArgumentException bei unbekanntem oder aufgehobenem Halt
     */
    public static function release(string $organizationId, string $holdId, ?Actor $actor = null): int
    {
        return self::end($organizationId, $holdId, $actor, null);
    }

    /**
     * Halte aufheben, die die Höchstdauer von {@see MAX_YEARS} Jahren erreicht haben (für den täglichen Befehl).
     *
     * @return int Anzahl der aufgehobenen Halte
     */
    public static function expire(): int
    {
        if (! self::installed() || ! SecurityRetention::installed()) {
            return 0;
        }
        $limit = CarbonImmutable::now('UTC')->subYears(self::MAX_YEARS)->toDateTimeString();
        $count = 0;
        foreach (DB::table(self::TABLE)->whereNull('released_at')->where('created_at', '<=', $limit)->orderBy('created_at')->get(['id', 'organization_id']) as $row) {
            try {
                self::end((string) $row->organization_id, (string) $row->id, Actor::console(), 'max_duration');
                $count++;
            } catch (InvalidArgumentException) {
                // inzwischen von Hand aufgehoben
            }
        }

        return $count;
    }

    /**
     * Halte melden, deren Überprüfung seit {@see ESCALATE_DAYS} Tagen überfällig ist: einmal je fälligem Datum ein
     * Eintrag `security_log.hold_escalated` und das Ereignis {@see SecurityHoldOverdue} (für den täglichen Befehl).
     * Der Eintrag ist der Merker: Ist er nach seiner Frist geleert, wird ein immer noch überfälliger Halt erneut gemeldet.
     *
     * @return int Anzahl der neu gemeldeten Halte
     */
    public static function escalate(): int
    {
        if (! self::installed()) {
            return 0;
        }
        $limit = CarbonImmutable::now('UTC')->subDays(self::ESCALATE_DAYS)->toDateString();
        // der Eintrag bleibt bis zum Ende des Halts (DB-E25); als Merker zählt er zwölf Monate, danach wird erneut gemeldet
        $since = CarbonImmutable::now('UTC')->subDays(365)->toDateTimeString();
        $count = 0;
        foreach (DB::table(self::TABLE)->whereNull('released_at')->where('review_on', '<', $limit)->orderBy('review_on')->get(['id', 'organization_id', 'review_on']) as $row) {
            $review = substr((string) $row->review_on, 0, 10);
            $known = DB::table(SecurityLog::table())->where('organization_id', (string) $row->organization_id)
                ->where('action', 'security_log.hold_escalated')->where('target_type', 'security_hold')
                ->where('target_id', (string) $row->id)->where('occurred_at', '>=', max($review.' 00:00:00', $since))->exists();
            if ($known) {
                continue;   // für dieses Datum schon gemeldet; nach einer Verlängerung beginnt es neu
            }
            try {
                SecurityHoldOverdue::dispatch((string) $row->organization_id, (string) $row->id, $review);
            } catch (Throwable $e) {
                // die Meldung kam nicht an: kein Eintrag, der nächste Lauf versucht es wieder
                Log::warning('eduksx.security.hold_escalation_failed', ['exception' => $e::class]);

                continue;
            }
            SecurityLog::step('security_log.hold_escalated', ['type' => 'security_hold', 'id' => (string) $row->id], 'ok', (string) $row->organization_id,
                ['review_on' => $review], null, Actor::console());
            $count++;
        }

        return $count;
    }

    private static function end(string $organizationId, string $holdId, ?Actor $actor, ?string $cause): int
    {
        self::assertInstalled();
        $holdId = strtolower($holdId);
        $organizationId = strtolower($organizationId);
        $now = CarbonImmutable::now('UTC');
        [$released, $erased, $clearedCount] = DB::transaction(function () use ($holdId, $organizationId, $now): array {
            $changed = DB::table(self::TABLE)->where('id', $holdId)->where('organization_id', $organizationId)->whereNull('released_at')
                ->update(['released_at' => $now->toDateTimeString(), 'responsible_id' => null, 'updated_at' => $now->toDateTimeString()]);
            if ($changed !== 1) {
                throw new InvalidArgumentException('Halt: unbekannt oder bereits aufgehoben.');
            }
            self::lockEvents(DB::table(self::ENTRIES)->where('security_hold_id', $holdId)->pluck('security_event_id')->all());
            /** @var array<int, string> $pending Eintrag → was nach einer Kontolöschung nachzuholen ist */
            $pending = array_map(strval(...), DB::table(self::ENTRIES)->where('security_hold_id', $holdId)->whereNotNull('forget_mode')->pluck('forget_mode', 'security_event_id')->all());
            /** @var array<int, true> $clear Eintrag → leerbare Angabe nachholen (A7a Regel 10) */
            $clear = Schema::hasColumn(self::ENTRIES, 'clear_erasable')
                ? array_fill_keys(array_map(intval(...), DB::table(self::ENTRIES)->where('security_hold_id', $holdId)->where('clear_erasable', true)->pluck('security_event_id')->all()), true) : [];
            $released = DB::table(self::ENTRIES)->where('security_hold_id', $holdId)->delete() + self::alsoHeld($holdId, true);
            $kept = [];
            // nur nachholen, was kein anderer Halt mehr hält; dorthin geht der Vermerk über. place() übernimmt ihn schon beim
            // Setzen; hier zählt es für Halte von vor #410
            foreach (DB::table(self::ENTRIES)->whereIn('security_event_id', array_values(array_unique([...array_keys($pending), ...array_keys($clear)])))->get(['id', 'security_event_id', 'forget_mode']) as $still) {
                $event = (int) $still->security_event_id;
                $mode = $still->forget_mode !== null ? (string) $still->forget_mode : null;
                DB::table(self::ENTRIES)->where('id', $still->id)->update(['forget_mode' => self::mergeForget($mode, $pending[$event] ?? null)]
                    + (isset($clear[$event]) ? ['clear_erasable' => true] : []));
                $kept[$event] = true;
            }
            $pending = array_diff_key($pending, $kept);
            $clear = array_diff_key($clear, $kept);
            $clearedRows = $clear === [] ? 0
                : DB::table(SecurityLog::table())->whereIn('id', array_keys($clear))->whereNotNull('erasable_value')->update(['erasable_value' => null, 'erasable_salt' => null]);
            $erased = SecurityRetention::erase(array_keys(array_filter($pending, fn (string $mode): bool => $mode === 'erase')), $now);
            foreach (['actor_id' => ['actor', 'both'], 'target_id' => ['target', 'both']] as $column => $modes) {
                $ids = array_keys(array_filter($pending, fn (string $mode): bool => in_array($mode, $modes, true)));
                if ($ids !== [] && Schema::hasColumn(SecurityLog::table(), $column)) {
                    $salt = str_replace('_id', '_salt', $column);
                    DB::table(SecurityLog::table())->whereIn('id', $ids)->update([$column => null] + (Schema::hasColumn(SecurityLog::table(), $salt) ? [$salt => null] : []));
                }
            }

            // mit dem Halt enden auch seine bestätigten Anträge: Ab jetzt läuft die Frist der Einträge (DB-E25)
            SecurityRetention::end(['type' => 'security_hold', 'id' => $holdId], $now->toDateTimeString());
            if (Schema::hasTable(self::REQUESTS)) {
                foreach (DB::table(self::REQUESTS)->where('security_hold_id', $holdId)->where('state', 'confirmed')->pluck('id')->all() as $requestId) {
                    SecurityRetention::end(['type' => self::REQUEST_TARGET, 'id' => (string) $requestId], $now->toDateTimeString());
                }
            }

            return [$released, $erased, $clearedRows];
        });
        if ($clearedCount > 0) {
            // Nachweis wie beim Leeren ohne Halt (A7a Regel 10 e), damit die Summe zu `verify()['cleared']` passt
            SecurityLog::step('security_log.erasable_cleared', null, 'ok', null, ['cleared' => $clearedCount, 'deferred' => 0], null, Actor::system());
        }
        SecurityLog::step('security_log.hold_released', ['type' => 'security_hold', 'id' => $holdId], 'ok', $organizationId,
            ['entries' => $released, 'erased' => $erased] + ($clearedCount > 0 ? ['cleared' => $clearedCount] : []) + ($cause !== null ? ['cause' => $cause] : []), null, $actor);

        return $released;
    }

    /**
     * Laufende Halte einer Organisation.
     *
     * @return list<array{id: string, kind: string, case_ref: string, review_on: string, entries: int, overdue: bool}>
     */
    public static function open(string $organizationId): array
    {
        if (! self::installed()) {
            return [];
        }
        $today = CarbonImmutable::now('UTC')->toDateString();
        $list = [];
        foreach (DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->whereNull('released_at')->orderBy('review_on')->get() as $row) {
            $review = substr((string) $row->review_on, 0, 10);
            $list[] = [
                'id' => (string) $row->id, 'kind' => (string) $row->kind, 'case_ref' => (string) $row->case_ref, 'review_on' => $review,
                'entries' => DB::table(self::ENTRIES)->where('security_hold_id', $row->id)->count() + self::alsoHeld((string) $row->id), 'overdue' => $review < $today,
            ];
        }

        return $list;
    }

    /** Anzahl laufender Halte über alle Organisationen, deren Überprüfung fällig ist (für den täglichen Befehl). */
    public static function overdue(): int
    {
        return self::installed()
            ? DB::table(self::TABLE)->whereNull('released_at')->where('review_on', '<', CarbonImmutable::now('UTC')->toDateString())->count()
            : 0;
    }

    /**
     * Einträge für Schritte an ihren Halten sperren, immer in der gleichen Reihenfolge: Gleichzeitiges Setzen, Aufheben
     * und Vormerken laufen nacheinander, und keine Vormerkung geht dazwischen verloren (#410). Nur in einer Transaktion.
     *
     * @internal
     *
     * @param  array<mixed>  $ids
     */
    public static function lockEvents(array $ids): void
    {
        $ids = array_values(array_unique(array_map(intval(...), $ids)));
        sort($ids);
        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table(SecurityLog::table())->whereIn('id', $chunk)->orderBy('id')->lockForUpdate()->pluck('id');
        }
    }

    /**
     * Zwei Vormerkungen nach einer Kontolöschung zusammenführen: Das Leeren geht vor, handelnde Person und Ziel ergeben
     * beides.
     *
     * @internal
     */
    public static function mergeForget(?string $a, ?string $b): ?string
    {
        return match (true) {
            $a === null, $a === $b => $b,
            $b === null => $a,
            $a === 'erase', $b === 'erase' => 'erase',
            default => 'both',
        };
    }

    private static function reviewDate(DateTimeInterface $reviewOn): string
    {
        $date = CarbonImmutable::instance($reviewOn)->utc()->startOfDay();
        $today = CarbonImmutable::now('UTC')->startOfDay();
        if ($date <= $today || $date > $today->addYear()) {
            throw new InvalidArgumentException('Halt: Das Datum der Überprüfung liegt in der Zukunft und höchstens ein Jahr voraus.');
        }

        return $date->toDateString();
    }

    private static function assertInstalled(): void
    {
        if (! self::installed() || ! SecurityRetention::installed()) {
            throw new InvalidArgumentException('Halt: Tabellen fehlen (php artisan vendor:publish --tag=eduksx-security-migrations).');
        }
    }
}
