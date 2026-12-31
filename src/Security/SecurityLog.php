<?php

namespace EduKSX\Core\Security;

use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Data\DataChanges;
use EduKSX\Core\Data\Masking;
use EduKSX\Core\RequestId;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Sicherheitsprotokoll (DB-Standard A7, DB-E7, KONZEPT-PROTOKOLLIERUNG §3): Anmeldungen, Rechteänderungen, Debug ein
 * und aus, Exporte, Protokollpakete, Lesezugriffe auf besonders schützenswerte Daten (DB B11).
 *
 * - Einträge sind unveränderlich und **hash-verkettet**: jeder Eintrag trägt den Hash des vorherigen. verify() findet
 *   geänderte, gelöschte oder eingeschobene Einträge.
 * - Prüfpunkt (letzter Hash) täglich ausserhalb der Datenbank: Befehl `eduksx:sicherheitsprotokoll` schreibt ihn ins
 *   Protokoll (Protokollspeicher des Betriebs, Leitstand).
 * - Jeder Eintrag geht zusätzlich als Kopie ins Anwendungsprotokoll (`eduksx.security.<aktion>`): Aktion,
 *   Organisation, Art der handelnden Stelle und Zählwerte, keine Kennungen aus den Angaben. Bei der Anzeige eines geschützten
 *   Werts nur Aktion und Anzahl (#556).
 * - Angaben (`details`) werden maskiert; Inhalte, Tokens und Geheimnisse gehören nie hinein.
 * - Ziel (`target`) und Ergebnis (`result`) sind eigene Felder und Teil der Kette, sobald die Tabelle die Spalten
 *   dazu hat (Migration 2026_12_18_000500); ohne sie stehen beide in den Angaben.
 * - Fristen je Kategorie (DB-Standard B9, Rollenkonzept E40; {@see SecurityRetention}): Grundfrist 1 Jahr, Vorgänge
 *   der Rechteverwaltung 5 Jahre. Nach Ablauf macht `eduksx:sicherheitsprotokoll --prune` den Eintrag zur **leeren
 *   Hülle** (DB-Standard A7a): Hash und Löschmarke bleiben, der Inhalt ist gelöscht; Hüllen am Anfang der Kette
 *   werden entfernt. Ein Halt ({@see SecurityHolds}) nimmt eine Auswahl von Einträgen davon aus.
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
     * @param  array{name: string, value: string}|null  $erasable  leerbare Angabe (DB-Standard A7a Regel 10, DB-E34): steht
     *                                                             ausserhalb der Kette, in den Angaben nur ihr Verweis mit Salz;
     *                                                             {@see clearErasable()} leert sie, ohne die Kette zu brechen.
     *                                                             Ohne die Spalten (Migration 2026_12_19_000100) steht sie
     *                                                             unter ihrem Namen in den Angaben.
     * @return string event_id
     */
    public static function step(string $action, ?array $target, ?string $result, ?string $organizationId = null, array $details = [], ?string $reason = null, ?Actor $actor = null, ?array $erasable = null): string
    {
        return self::write($action, $organizationId, $details, $reason, $actor, $target, $result, $erasable);
    }

    /** Spalten für das Salz der Referenzen angelegt (Migration 2026_12_21_000200, E104)? */
    public static function refSaltInstalled(): bool
    {
        return Schema::hasColumn(self::table(), 'actor_salt');
    }

    /** Spalten für die leerbare Angabe angelegt (Migration 2026_12_19_000100)? */
    public static function erasableInstalled(): bool
    {
        return Schema::hasColumn(self::table(), 'erasable_value');
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  array{type: string, id: string}|null  $target
     * @param  array{name: string, value: string}|null  $erasable
     */
    private static function write(string $action, ?string $organizationId, array $details, ?string $reason, ?Actor $actor, ?array $target, ?string $result, ?array $erasable = null): string
    {
        if ($erasable !== null && (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $erasable['name']) !== 1 || $erasable['value'] === '' || strlen($erasable['value']) > 255)) {
            throw new InvalidArgumentException('Leerbare Angabe: Name in Kleinbuchstaben (höchstens 40 Zeichen) und ein Wert (höchstens 255 Zeichen).');
        }
        if (preg_match(self::ACTION_PATTERN, $action) !== 1 || strlen($action) > 60) {
            throw new InvalidArgumentException("Aktion «{$action}» passt nicht zum Muster (z. B. debug.enabled).");
        }
        if ($result !== null && ! in_array($result, self::RESULTS, true)) {
            throw new InvalidArgumentException('Ergebnis: nur ok, denied oder failed.');
        }
        if (str_starts_with($action, 'disclosure.')) {
            // Bekanntgaben (F89, #317): Pflichtangaben auch beim direkten Schreiben, nie Freitext
            $problems = $action === Disclosures::MADE ? Disclosures::problems($details, $organizationId, $reason)
                : ($reason !== null && $reason !== '' ? ['Kein Freitext bei Bekanntgaben.'] : []);
            if ($problems !== []) {
                throw new InvalidArgumentException('Bekanntgabe abgewiesen (F89): '.implode(' ', $problems));
            }
        }
        if ($target !== null && (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $target['type']) !== 1 || $target['id'] === '' || strlen($target['id']) > 255)) {
            throw new InvalidArgumentException('Ziel: Art in Kleinbuchstaben (höchstens 40 Zeichen) und eine ID (höchstens 255 Zeichen).');
        }
        $actor ??= DataChanges::actor();
        // Ausnahmen nur mit der Klasse: Ihre Meldung kann Werte enthalten, und die Einträge lassen sich nicht ändern (#458)
        array_walk_recursive($details, function (mixed &$value): void {
            $value = $value instanceof \Throwable ? $value::class : $value;
        });
        $details = Masking::fromConfig()->array($details);
        $reason = $reason !== null && $reason !== '' ? mb_substr(Masking::text($reason), 0, 500) : null;
        $requestId = RequestId::fromContext();
        $eventId = (string) Str::uuid7();
        $erasableColumns = [];
        if ($erasable !== null) {
            $value = strtolower($erasable['value']);
            if (self::erasableInstalled()) {
                // A7a Regel 10: im Hash nur der Verweis; Wert und Salz liegen ausserhalb und werden zusammen geleert
                $salt = bin2hex(random_bytes(16));
                $details['erasable'] = [$erasable['name'] => self::erasableRef($salt, $erasable['name'], $value)];
                $erasableColumns = ['erasable_value' => $value, 'erasable_salt' => $salt];
            } else {
                $details[$erasable['name']] = $value;
            }
        }

        // E104: Referenz mit Salz je Eintrag; mit dem Salz geleert, lässt sie sich nicht mehr nachrechnen
        $salted = self::refSaltInstalled();
        $actorSalt = $salted && $actor->id !== null ? bin2hex(random_bytes(16)) : null;
        $row = [
            'event_id' => $eventId,
            'occurred_at' => now()->utc()->toDateTimeString(),
            'organization_id' => $organizationId !== null ? strtolower($organizationId) : null,
            'action' => $action,
            'actor_type' => mb_substr($actor->type, 0, 20),
            'actor_id' => $actor->id !== null ? strtolower($actor->id) : null,
            'actor_ref' => $actor->id !== null ? self::actorRef($eventId, strtolower($actor->id), $actorSalt) : null,
            'reason' => $reason,
            'details' => $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'request_id' => is_string($requestId) ? mb_substr($requestId, 0, 100) : null,
        ] + $erasableColumns + ($salted ? ['actor_salt' => $actorSalt] : []);

        if ($target !== null || $result !== null) {
            if (Schema::hasColumn(self::table(), 'hash_version')) {
                $targetSalt = $salted && $target !== null ? bin2hex(random_bytes(16)) : null;
                $row += [
                    'target_type' => $target['type'] ?? null,
                    'target_id' => $target !== null ? strtolower($target['id']) : null,
                    'target_ref' => $target !== null ? self::actorRef($eventId, strtolower($target['id']), $targetSalt) : null,
                    'result' => $result,
                    'hash_version' => 2,
                ] + ($salted ? ['target_salt' => $targetSalt] : []);
            } else {
                // Tabelle ohne die neuen Spalten: Ziel und Ergebnis stehen in den Angaben, die Kette bleibt beim bisherigen Format
                $details = [...$details, ...($target !== null ? ['target_type' => $target['type'], 'target_id' => strtolower($target['id'])] : []), ...($result !== null ? ['result' => $result] : [])];
                $row['details'] = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        // Gleichzeitige Einträge: previous_hash ist eindeutig – wer verliert, hängt sich an den neuen letzten Eintrag
        for ($attempt = 1; ; $attempt++) {
            try {
                DB::transaction(function () use (&$row, $target, $result): void {
                    if (DB::connection()->getDriverName() === 'pgsql') {
                        // Einträge der Reihe nach: Die Zeilensperre allein lässt Wartende den alten letzten Eintrag lesen, bis alle Versuche verbraucht sind (Lasttest #619)
                        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['eduksx-security-log|'.self::table()]);
                    }
                    $last = DB::table(self::table())->orderByDesc('id')->lockForUpdate()->value('hash');
                    $row['previous_hash'] = is_string($last) ? $last : null;
                    $row['hash'] = self::hash($row);
                    DB::table(self::table())->insert($row);
                    if ($target !== null) {
                        SecurityRetention::ended((string) $row['action'], $target, (string) $row['occurred_at'], $result);
                    }
                });
                break;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }
                usleep(random_int(1_000, 20_000));
            }
        }

        if (($details['display'] ?? null) === true) {
            // Anzeige eines geschützten Werts (KONZEPT-PROTOKOLLIERUNG §3a, #556): beim Betrieb nur Zeitpunkt, Art und Anzahl
            Log::info('eduksx.security.'.$action, ['details' => ['display' => true, 'count' => is_int($details['repeated'] ?? null) ? $details['repeated'] : 1]]);

            return $eventId;
        }
        $counts = array_filter($details, fn (mixed $v): bool => is_int($v) || is_float($v) || is_bool($v));
        Log::info('eduksx.security.'.$action, array_filter([
            'security_event_id' => $eventId,
            'organization_id' => $row['organization_id'],
            'actor_type' => $row['actor_type'],
            // nur Zählwerte: Kennungen blieben in der Kopie stehen, wenn der Eintrag geleert oder ein Konto vergessen wird
            'details' => $counts === [] ? null : $counts,
        ], fn (mixed $v): bool => $v !== null));

        return $eventId;
    }

    /**
     * Kette prüfen, vom ältesten verbliebenen Eintrag an. Eine leere Hülle (A7a) gilt, wenn sie an ihren Vorgänger
     * anschliesst und keinen Inhalt mehr trägt; `erased` nennt ihre Anzahl, `broken_at` bei einer Hülle `#<id>`.
     *
     * Eine leerbare Angabe (A7a Regel 10) wird nachgerechnet, solange sie da ist; `cleared` nennt die Anzahl der
     * geleerten Angaben, die sich wie die Hüllen mit den Nachweisen `security_log.erasable_cleared` abgleichen lässt.
     *
     * @return array{valid: bool, entries: int, erased: int, cleared: int, last_event_id: ?string, last_hash: ?string, broken_at: ?string}
     */
    public static function verify(): array
    {
        $previous = null;
        $count = 0;
        $last = null;
        $broken = null;
        $erased = 0;
        $cleared = 0;
        DB::table(self::table())->orderBy('id')->chunk(500, function ($rows) use (&$previous, &$count, &$last, &$broken, &$erased, &$cleared): bool {
            foreach ($rows as $row) {
                $data = (array) $row;
                $linked = $count === 0 || $data['previous_hash'] === $previous;
                if (($data['erased_at'] ?? null) !== null || $data['event_id'] === null) {
                    // Hülle: nur Verkettung und Leere prüfen, der Inhalt ist gelöscht
                    $empty = ($data['erased_at'] ?? null) !== null;
                    foreach ([...SecurityRetention::CONTENT, ...SecurityRetention::CONTENT_V2, ...SecurityRetention::CONTENT_ERASABLE, ...SecurityRetention::CONTENT_SALTS] as $field) {
                        $empty = $empty && ($data[$field] ?? null) === null;
                    }
                    if (! $linked || ! $empty || ! is_string($data['hash']) || strlen($data['hash']) !== 64) {
                        $broken = '#'.(is_scalar($data['id']) ? (string) $data['id'] : '?');

                        return false;
                    }
                    $previous = $data['hash'];
                    $count++;
                    $erased++;

                    continue;
                }
                $actorOk = self::refOk($data, 'actor') && self::refOk($data, 'target');
                $erasable = self::erasableState($data);
                if (! $linked || ! $actorOk || $erasable === null || ! hash_equals((string) $data['hash'], self::hash($data))) {
                    $broken = (string) $data['event_id'];

                    return false;
                }
                $cleared += $erasable === 'cleared' ? 1 : 0;
                $previous = (string) $data['hash'];
                $last = (string) $data['event_id'];
                $count++;
            }

            return true;
        });

        return [
            'valid' => $broken === null,
            'entries' => $count,
            'erased' => $erased,
            'cleared' => $cleared,
            'last_event_id' => $last,
            'last_hash' => $broken === null ? $previous : null,
            'broken_at' => $broken,
        ];
    }

    /**
     * Prüfpunkt für die Ablage ausserhalb der Datenbank (A7): Prüfung, letzter Hash und Anzahl der Hüllen als
     * Protokolleintrag. Die Anzahl der Hüllen lässt sich ausserhalb mit den Löschnachweisen vergleichen.
     *
     * @return array{valid: bool, entries: int, erased: int, cleared: int, last_event_id: ?string, last_hash: ?string, broken_at: ?string}
     */
    public static function checkpoint(): array
    {
        $result = self::verify();
        $result['valid']
            ? Log::info('eduksx.security.checkpoint', $result)
            : Log::critical('eduksx.security.chain_broken', $result);

        return $result;
    }

    /**
     * Löschlauf nach Frist (DB-Standard A7a, B9): Abgelaufene Einträge werden zur leeren Hülle, Hüllen am Anfang der
     * Kette werden entfernt, Einträge unter einem Halt bleiben. Ohne `$days` gelten die Fristen je Kategorie
     * ({@see SecurityRetention}), mit `$days` diese eine Frist ab Ereignis. Jeder Lauf mit Wirkung steht als
     * `security_log.pruned` im Protokoll: Anzahl je Kategorie, ohne IDs.
     *
     * Ohne die Spalte `erased_at` (Migration 2026_12_18_000800 nicht veröffentlicht) löscht der Lauf wie bisher
     * ganze Einträge nach der Grundfrist.
     *
     * @return int Anzahl der geleerten bzw. gelöschten Einträge
     */
    public static function prune(?int $days = null): int
    {
        if (SecurityRetention::installed()) {
            return SecurityRetention::run($days);
        }
        $days ??= SecurityRetention::days('security');

        return DB::table(self::table())->where('occurred_at', '<', now()->utc()->subDays($days)->toDateTimeString())->delete();
    }

    /** @var array<string, Closure(string): mixed> */
    private static array $forgetting = [];

    /**
     * Schritt, der vor dem Vergessen eines Kontos läuft (z. B. offene Zähler dieses Kontos verwerfen); null entfernt ihn.
     *
     * @param  (Closure(string): mixed)|null  $step  erhält die Kennung des Kontos in Kleinbuchstaben
     * @param  string  $name  Name des Schritts; ein zweiter Aufruf mit demselben Namen ersetzt ihn
     */
    public static function forgetting(?Closure $step, string $name = 'default'): void
    {
        if ($step === null) {
            unset(self::$forgetting[$name]);

            return;
        }
        self::$forgetting[$name] = $step;
    }

    /**
     * Kontolöschung: Bezug auf die Person entfernen, als handelnde Person und als Ziel; die Pseudonyme `actor_ref`
     * und `target_ref` halten die Kette gültig. Einträge, in deren Angaben oder Begründung das Konto noch steht,
     * werden zur leeren Hülle, auch wenn ihre Frist noch läuft (#188, K5). Einträge unter einem Halt bleiben bis
     * zu dessen Ende; beim Aufheben wird genau das nachgeholt ({@see SecurityHolds::release()}). Der Lauf steht als
     * `security_log.forgotten` im Protokoll: nur Anzahlen, kein Konto.
     *
     * @return int Anzahl der geänderten Einträge
     */
    public static function forget(string $actorId): int
    {
        return self::forgetReference($actorId, false);
    }

    /**
     * Wie {@see forget()} für eine Kennung aus Ident (`sub`, E102 b, Core #320): Es zählt nur die Kennung in genau
     * dieser Schreibweise, und die Schritte von {@see forgetting()} laufen nicht (sie kennen nur lokale Konten;
     * Anträge vergisst der Aufrufer selbst).
     *
     * @return int Anzahl der geänderten Einträge
     */
    public static function forgetIdentSubject(string $subject): int
    {
        return self::forgetReference($subject, true);
    }

    private static function forgetReference(string $actorId, bool $exact): int
    {
        $id = $exact ? $actorId : strtolower($actorId);
        if ($id === '') {
            return 0;
        }
        // E104: ohne Salz und ohne Hüllen bliebe die Referenz nachrechenbar; dann wird nicht still weitergemacht
        if (! self::refSaltInstalled() || ! SecurityRetention::installed()) {
            throw new LogicException('Konto vergessen braucht die Migrationen des Sicherheitsprotokolls bis 2026_12_21_000200 (E104): vendor:publish --tag=eduksx-security-migrations, dann migrate.');
        }
        if (! $exact) {
            foreach (self::$forgetting as $step) {
                $step($id);
            }
        }
        $table = self::table();
        $withTarget = Schema::hasColumn($table, 'hash_version');
        // Löschmarke und Salz sind oben geprüft
        $holds = SecurityHolds::installed();
        // `actor_id` ist eine UUID-Spalte in Kleinschrift: andere Kennungen können dort nicht stehen
        $uuid = Str::isUuid($id) && $id === strtolower($id);

        return DB::transaction(function () use ($id, $table, $withTarget, $holds, $uuid, $exact): int {
            /** @var array<int, string> $held Eintrag → was beim Aufheben des Halts nachzuholen ist */
            $held = [];
            $heldNow = fn (): array => $holds ? array_map(intval(...), DB::table(SecurityHolds::ENTRIES)->distinct()->pluck('security_event_id')->all()) : [];
            SecurityHolds::lockEvents($heldNow());
            $heldIds = $heldNow();   // nach der Sperre: ein eben beendeter Halt zählt nicht mehr (#410)
            $erase = [];
            $like = '%'.addcslashes(strtolower($id), '%_\\').'%';
            $candidates = DB::table($table)->whereNull('erased_at')->where(function ($q) use ($like, $uuid): void {
                $q->whereRaw("lower(cast(details as text)) like ? escape '\\'", [$like]);
                if ($uuid) {
                    $q->orWhereRaw("lower(reason) like ? escape '\\'", [$like]);
                }
            })->get(['id', 'details', 'reason']);
            foreach ($candidates as $row) {
                $details = is_string($row->details) ? json_decode($row->details, true) : null;
                $inReason = $uuid && is_string($row->reason) && str_contains(strtolower($row->reason), $id);
                if (! $inReason && ! (is_array($details) && self::mentions($details, $id, $exact))) {
                    continue;
                }
                if (in_array((int) $row->id, $heldIds, true)) {
                    $held[(int) $row->id] = 'erase';
                } else {
                    $erase[] = (int) $row->id;
                }
            }
            // E104: Einträge aus der Zeit vor dem Salz liessen die Referenz nachrechnen; sie werden zur Hülle
            foreach ([['actor_id', 'actor_salt', $uuid], ['target_id', 'target_salt', $withTarget]] as [$column, $saltColumn, $applies]) {
                if (! $applies) {
                    continue;
                }
                foreach (DB::table($table)->where($column, $id)->whereNull($saltColumn)->whereNull('erased_at')->pluck('id')->all() as $rowId) {
                    if (in_array((int) $rowId, $heldIds, true)) {
                        $held[(int) $rowId] = 'erase';
                    } elseif (! in_array((int) $rowId, $erase, true)) {
                        $erase[] = (int) $rowId;
                    }
                }
            }
            $count = SecurityRetention::erase($erase);

            foreach ([['actor_id', 'actor', $uuid], ['target_id', 'target', $withTarget]] as [$column, $mode, $applies]) {
                if (! $applies) {
                    continue;
                }
                foreach ($heldIds === [] ? [] : DB::table($table)->where($column, $id)->whereIn('id', $heldIds)->pluck('id')->all() as $rowId) {
                    $held[(int) $rowId] = match ($held[(int) $rowId] ?? null) {
                        null, $mode => $mode,
                        'erase' => 'erase',
                        default => 'both',
                    };
                }
                $count += DB::table($table)->where($column, $id)->when($heldIds !== [], fn ($q) => $q->whereNotIn('id', $heldIds))
                    ->update([$column => null, $mode.'_salt' => null]);
            }

            foreach ($held as $rowId => $mode) {
                foreach (DB::table(SecurityHolds::ENTRIES)->where('security_event_id', $rowId)->get(['id', 'forget_mode']) as $entry) {
                    DB::table(SecurityHolds::ENTRIES)->where('id', $entry->id)
                        ->update(['forget_mode' => SecurityHolds::mergeForget($entry->forget_mode !== null ? (string) $entry->forget_mode : null, $mode)]);
                }
            }
            if ($holds) {
                DB::table(SecurityHolds::TABLE)->where('responsible_id', $id)->update(['responsible_id' => null]);
            }
            if ($count > 0 || $held !== []) {
                // Nachweis ohne Konto: Damit lässt sich die Anzahl der Hüllen ausserhalb der Datenbank abgleichen
                self::step('security_log.forgotten', null, 'ok', null, ['erased' => count($erase), 'cleared' => $count - count($erase), 'deferred' => count($held)], null, Actor::system());
            }

            return $count;
        });
    }

    /**
     * Steht die Kennung als Wert in den Angaben (auch verschachtelt)? Schlüsselnamen zählen nicht; eine Zahl zählt
     * nur unter einem Schlüssel, der eine Kennung nennt (`id`, `…_id`, `by`), sonst träfe sie jeden Zählwert.
     *
     * @param  array<array-key, mixed>  $details
     */
    private static function mentions(array $details, string $id, bool $exact = false): bool
    {
        foreach ($details as $key => $value) {
            if (is_array($value)) {
                if (self::mentions($value, $id, $exact)) {
                    return true;
                }

                continue;
            }
            $names = is_string($value) || ((is_int($value) || is_float($value)) && preg_match('/(^|_)(id|by)$/', (string) $key) === 1);
            if ($names && ($exact ? (string) $value : strtolower((string) $value)) === $id) {
                return true;
            }
        }

        return false;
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

    /**
     * Leerbare Angabe leeren (DB-Standard A7a Regel 10, DB-E34): Wert und Salz werden leer, der Verweis in der Kette
     * bleibt und lässt sich nicht mehr nachrechnen. Erfasst alle Einträge mit Inhalt, deren Aktion mit
     * `$actionPrefix` beginnt, in der Organisation und mit genau diesem Wert. Einträge unter einem Halt werden
     * vorgemerkt und beim Aufheben geleert ({@see SecurityHolds}). Ein Lauf mit Wirkung steht als
     * `security_log.erasable_cleared` im Protokoll: nur Anzahlen, ohne Wert.
     *
     * @param  list<string>  $values
     * @return array{cleared: int, deferred: int}
     */
    public static function clearErasable(string $actionPrefix, ?string $organizationId, array $values): array
    {
        $values = array_values(array_unique(array_map(strtolower(...), array_filter($values, fn (string $v): bool => $v !== ''))));
        if ($values === [] || $actionPrefix === '' || ! self::installed() || ! self::erasableInstalled()) {
            return ['cleared' => 0, 'deferred' => 0];
        }
        $like = addcslashes($actionPrefix, '%_\\').'%';

        return DB::transaction(function () use ($like, $organizationId, $values): array {
            $ids = [];
            foreach (array_chunk($values, 500) as $chunk) {
                $query = self::withContent()->whereIn('erasable_value', $chunk)->whereRaw("action like ? escape '\\'", [$like]);
                if ($organizationId !== null) {
                    $query->where('organization_id', strtolower($organizationId));
                }
                $ids = [...$ids, ...array_map(intval(...), $query->pluck('id')->all())];
            }

            return self::clearErasableIds($ids);
        });
    }

    /**
     * Nach einer Wiederherstellung (A7a Regel 9 und 10 f): Angaben leeren, deren Wert auf eine der gelöschten IDs
     * endet («<ressource>/<id>»). Aufgerufen von `ErasureRegister::apply()`.
     *
     * @internal
     *
     * @param  list<string>  $ids
     * @param  string  $actionPrefix  nur Einträge dieser Aktionen (heute die eingeschränkte Bearbeitung)
     * @return array{cleared: int, deferred: int}
     */
    public static function clearErasableEndingWith(array $ids, string $actionPrefix = 'access.processing.'): array
    {
        $ids = array_values(array_unique(array_map(strtolower(...), array_filter($ids, fn (string $v): bool => $v !== ''))));
        if ($ids === [] || ! self::installed() || ! self::erasableInstalled()) {
            return ['cleared' => 0, 'deferred' => 0];
        }
        $wanted = array_fill_keys($ids, true);

        return DB::transaction(function () use ($wanted, $actionPrefix): array {
            // wenige Zeilen tragen einen Wert: lesen und genau vergleichen statt «like» mit führendem Platzhalter
            $rows = [];
            $like = addcslashes($actionPrefix, '%_\\').'%';
            foreach (self::withContent()->whereNotNull('erasable_value')->whereRaw("action like ? escape '\\'", [$like])
                ->orderBy('id')->lazy(500) as $row) {
                $value = (string) $row->erasable_value;
                $slash = strrpos($value, '/');
                if ($slash !== false && isset($wanted[substr($value, $slash + 1)])) {
                    $rows[] = (int) $row->id;
                }
            }

            return self::clearErasableIds($rows);
        });
    }

    /** Einträge mit Inhalt. Ohne die Spalte `erased_at` (Migration 2026_12_18_000800 fehlt) gibt es keine Hüllen (#404). */
    private static function withContent(): Builder
    {
        return DB::table(self::table())->when(SecurityRetention::installed(), fn (Builder $q) => $q->whereNull('erased_at'));
    }

    /**
     * Einträge zur Hülle machen; Einträge unter einem Halt werden vorgemerkt (wie bei der Kontolöschung). Für ältere
     * Einträge, die eine leerbare Angabe noch im verketteten Inhalt tragen (A7a Regel 10 h).
     *
     * @internal
     *
     * @param  list<int>  $ids
     * @return array{erased: int, deferred: int}
     */
    public static function eraseOrDefer(array $ids): array
    {
        if ($ids === [] || ! SecurityRetention::installed()) {
            return ['erased' => 0, 'deferred' => 0];
        }

        return DB::transaction(function () use ($ids): array {
            SecurityHolds::lockEvents($ids);
            $held = SecurityHolds::installed() ? array_map(intval(...), DB::table(SecurityHolds::ENTRIES)->whereIn('security_event_id', $ids)->distinct()->pluck('security_event_id')->all()) : [];
            if ($held !== []) {
                DB::table(SecurityHolds::ENTRIES)->whereIn('security_event_id', $held)->update(['forget_mode' => 'erase']);
            }
            $erased = SecurityRetention::erase(array_values(array_diff($ids, $held)));
            if ($erased > 0 || $held !== []) {
                // Nachweis ohne Wert (A7a Regel 6): damit lässt sich die Anzahl der Hüllen abgleichen
                self::step('security_log.erasable_cleared', null, 'ok', null, ['erased' => $erased, 'deferred' => count($held)], null, Actor::system());
            }

            return ['erased' => $erased, 'deferred' => count($held)];
        });
    }

    /**
     * @param  array<int>  $ids
     * @return array{cleared: int, deferred: int}
     */
    private static function clearErasableIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return ['cleared' => 0, 'deferred' => 0];
        }
        $table = self::table();
        SecurityHolds::lockEvents($ids);
        $held = SecurityHolds::installed() ? array_map(intval(...), DB::table(SecurityHolds::ENTRIES)->whereIn('security_event_id', $ids)->distinct()->pluck('security_event_id')->all()) : [];
        if ($held !== []) {
            DB::table(SecurityHolds::ENTRIES)->whereIn('security_event_id', $held)
                // ohne die Spalte (Migration 2026_12_22_000100 fehlt) als Hülle vormerken, damit der Halt trotzdem vorgeht (#404)
                ->update(Schema::hasColumn(SecurityHolds::ENTRIES, 'clear_erasable') ? ['clear_erasable' => true] : ['forget_mode' => 'erase']);
        }
        $cleared = 0;
        foreach (array_chunk(array_values(array_diff($ids, $held)), 500) as $chunk) {
            $cleared += DB::table($table)->whereIn('id', $chunk)->whereNotNull('erasable_value')->update(['erasable_value' => null, 'erasable_salt' => null]);
        }
        if ($cleared > 0 || $held !== []) {
            // Nachweis ohne Wert (A7a Regel 6, 10 e)
            self::step('security_log.erasable_cleared', null, 'ok', null, ['cleared' => $cleared, 'deferred' => count($held)], null, Actor::system());
        }

        return ['cleared' => $cleared, 'deferred' => count($held)];
    }

    /**
     * Zustand der leerbaren Angabe eines Eintrags: `none` (keine), `present` (Verweis passt zu Wert und Salz),
     * `cleared` (geleert, Verweis bleibt) oder null (Fehler: Verweis passt nicht, Wert ohne Salz, Salz ohne Wert).
     *
     * @param  array<string, mixed>  $data
     */
    private static function erasableState(array $data): ?string
    {
        $value = $data['erasable_value'] ?? null;
        $salt = $data['erasable_salt'] ?? null;
        if (($value === null) !== ($salt === null)) {
            return null;
        }
        $details = is_string($data['details'] ?? null) ? json_decode((string) $data['details'], true) : null;
        $refs = is_array($details) && is_array($details['erasable'] ?? null) ? $details['erasable'] : null;
        if ($refs === null) {
            return $value === null ? 'none' : null;
        }
        if (count($refs) !== 1) {
            return null;
        }
        $name = (string) array_key_first($refs);
        $ref = $refs[$name];
        if (! is_string($ref)) {
            return null;
        }
        if ($value === null) {
            return 'cleared';
        }

        return hash_equals($ref, self::erasableRef((string) $salt, $name, (string) $value)) ? 'present' : null;
    }

    private static function erasableRef(string $salt, string $name, string $value): string
    {
        return hash_hmac('sha256', $name.'|'.$value, $salt);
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

    /**
     * Referenz einer Kennung im Eintrag. Mit Salz (E104): HMAC, nach dem Leeren des Salzes nicht nachrechenbar; ohne
     * Salz das frühere Verfahren für Einträge aus der Zeit vor der Migration 2026_12_21_000200.
     */
    private static function actorRef(string $eventId, string $actorId, ?string $salt = null): string
    {
        return $salt !== null ? hash_hmac('sha256', $eventId.'|'.$actorId, $salt) : hash('sha256', $eventId.'|'.$actorId);
    }

    /**
     * Referenz nachrechnen, solange die Kennung da ist. Ein Salz ohne Kennung ist ein Bruch (es wird mit ihr geleert).
     *
     * @param  array<string, mixed>  $data
     */
    private static function refOk(array $data, string $kind): bool
    {
        $id = $data[$kind.'_id'] ?? null;
        $salt = $data[$kind.'_salt'] ?? null;
        if ($id === null) {
            return $salt === null;
        }

        return hash_equals((string) ($data[$kind.'_ref'] ?? ''), self::actorRef((string) $data['event_id'], strtolower((string) $id), is_string($salt) ? $salt : null));
    }
}
