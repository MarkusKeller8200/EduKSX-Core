<?php

namespace EduKSX\Core\Security;

use DateTimeInterface;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

/**
 * Sicherheitsprotokoll lesen (#188, K3, K6): immer für genau eine Organisation oder nur die Einträge ohne
 * Organisation (Plattformkontext, #329), gefiltert und seitenweise, ohne leere Hüllen. Einen Weg, der mehrere
 * Organisationen zugleich liest, gibt es nicht. Das Protokoll einer Organisation liest er nur mit Zweck und Geschäftsnummer
 * ({@see AuditPurpose}, #436). Der Baustein prüft kein Recht und protokolliert nichts: Aufgerufen wird er über
 * `Access\AuditLog` (lokaler Betrieb) oder von einer Stelle, die Recht und Protokoll selbst
 * sicherstellt.
 *
 * @experimental
 */
final class SecurityLogReader
{
    public const PER_PAGE = 50;

    public const MAX_ROWS = 5000;

    /**
     * Arten der handelnden Stelle, nach denen sich filtern lässt (#515). `operator` ist der Betrieb der Plattform. Eine
     * Art ausserhalb der Liste wird abgewiesen, damit ein Tippfehler nicht wie «keine Einträge» aussieht. Eine Seite des
     * Moduls antwortet darauf mit 422, wie bei jedem ungültigen Filter.
     */
    public const ACTOR_TYPES = ['user', 'account', 'admin', 'editor', 'guest', 'service', 'module', 'operator', 'console', 'system'];

    /** An- und Abmeldungen und erneute Bestätigungen (Anfang der Aktion): nur auf ausdrückliche Wahl im Export, nie zur Kontrolle von Arbeits- oder Präsenzzeiten (AI3, #436). */
    public const SIGN_INS = ['login.', 'logout.', 'session.', 'breakglass.login', 'auth.login', 'auth.logout', 'auth.session_', 'mfa.step_up', 'step_up.'];

    /**
     * Einträge einer Organisation, neueste zuerst.
     *
     * @param  AuditPurpose  $purpose  Zweck und Geschäftsnummer (AI3); wer liest, hält beides im eigenen Eintrag fest
     * @param  array{action?: string, actor_type?: value-of<self::ACTOR_TYPES>, actor_id?: string, target?: array{type: string, id: string}, result?: string, from?: DateTimeInterface, to?: DateTimeInterface}  $filter  `action`: Anfang der Aktion
     * @return array{entries: list<array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}>, page: int, more: bool}
     *
     * @throws InvalidArgumentException bei unbekanntem Filter
     */
    public static function page(string $organizationId, AuditPurpose $purpose, array $filter = [], int $page = 1, int $perPage = self::PER_PAGE): array
    {
        return self::paged(self::query($organizationId, $filter), $page, $perPage);
    }

    /** @return array{entries: list<array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}>, page: int, more: bool} */
    private static function paged(Builder $query, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(200, $perPage));
        $rows = $query->orderByDesc('id')->offset(($page - 1) * $perPage)->limit($perPage + 1)->get()->all();
        $more = count($rows) > $perPage;

        return ['entries' => array_map(self::entry(...), array_slice($rows, 0, $perPage)), 'page' => $page, 'more' => $more];
    }

    /**
     * Alle Treffer für einen Export, älteste zuerst, höchstens {@see MAX_ROWS}.
     *
     * @param  AuditPurpose  $purpose  Zweck und Geschäftsnummer (AI3)
     * @param  array{action?: string, actor_type?: value-of<self::ACTOR_TYPES>, actor_id?: string, target?: array{type: string, id: string}, result?: string, from?: DateTimeInterface, to?: DateTimeInterface}  $filter
     * @param  bool  $signIns  auch An- und Abmeldungen ({@see SIGN_INS}); nur auf ausdrückliche Wahl
     * @return array{entries: list<array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}>, complete: bool}
     */
    public static function all(string $organizationId, AuditPurpose $purpose, array $filter = [], bool $signIns = false): array
    {
        $query = self::query($organizationId, $filter);
        foreach ($signIns ? [] : self::SIGN_INS as $prefix) {
            $query->whereRaw("action not like ? escape '\\'", [str_replace('_', '\\_', $prefix).'%']);
        }
        $rows = $query->orderBy('id')->limit(self::MAX_ROWS + 1)->get()->all();

        return ['entries' => array_map(self::entry(...), array_slice($rows, 0, self::MAX_ROWS)), 'complete' => count($rows) <= self::MAX_ROWS];
    }

    /**
     * Alle Einträge einer Organisation ohne Obergrenze, älteste zuerst, für die Herausgabe nach ihrer Löschung (AI8).
     *
     * @return Generator<int, array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}>
     *
     * @internal
     */
    public static function whole(string $organizationId): Generator
    {
        foreach (self::query($organizationId, [])->lazyById(1000) as $row) {
            yield self::entry($row);
        }
    }

    /**
     * Einträge ohne Organisation (Plattformkontext: z. B. Anmeldung, Konto, Rollen der Plattform, Befehle), neueste
     * zuerst. Nie Einträge einer Organisation (#329).
     *
     * @param  array{action?: string, actor_type?: value-of<self::ACTOR_TYPES>, actor_id?: string, target?: array{type: string, id: string}, result?: string, from?: DateTimeInterface, to?: DateTimeInterface}  $filter
     * @return array{entries: list<array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}>, page: int, more: bool}
     *
     * @throws InvalidArgumentException bei unbekanntem Filter
     */
    public static function platformPage(array $filter = [], int $page = 1, int $perPage = self::PER_PAGE): array
    {
        return self::paged(self::query(null, $filter), $page, $perPage);
    }

    /**
     * Alle Treffer ohne Organisation für einen Export, älteste zuerst, höchstens {@see MAX_ROWS}.
     *
     * @param  array{action?: string, actor_type?: value-of<self::ACTOR_TYPES>, actor_id?: string, target?: array{type: string, id: string}, result?: string, from?: DateTimeInterface, to?: DateTimeInterface}  $filter
     * @return array{entries: list<array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}>, complete: bool}
     */
    public static function platformAll(array $filter = []): array
    {
        $rows = self::query(null, $filter)->orderBy('id')->limit(self::MAX_ROWS + 1)->get()->all();

        return ['entries' => array_map(self::entry(...), array_slice($rows, 0, self::MAX_ROWS)), 'complete' => count($rows) <= self::MAX_ROWS];
    }

    /** Art des Ziels für einen Datensatz: Seine Referenz steht in den Angaben unter `records` (E77 k, B11), nicht als Ziel. */
    public const RECORD = 'record';

    /**
     * Nur Einträge, deren Angaben diese Referenz (UUID oder ULID) unter `records` nennen.
     *
     * @internal
     */
    public static function whereRecord(Builder $query, string $reference): Builder
    {
        $reference = strtolower($reference);
        if (! Str::isUuid($reference) && ! Str::isUlid($reference)) {
            throw new InvalidArgumentException('Protokoll: Ein Datensatz hat eine interne Referenz (UUID oder ULID), nie einen Namen.');
        }

        return $query->whereRaw('lower(cast(details as text)) like ?', ['%"records"%"'.$reference.'"%']);
    }

    /** Arten von Zielen, die ein Konto meinen. */
    public const ACCOUNT_TARGETS = ['account'];

    /**
     * Auskunft: Einträge, in denen dieses Konto handelnde Person oder Ziel ist, neueste zuerst. Ohne Angaben,
     * Begründung und Gegenseite, damit nichts über Dritte hinausgeht. Ein Konto ohne UUID steht als handelnde Person
     * in den Angaben (`by`) und wird dort als ganzer Wert gesucht. Der Umfang steht in `scope`: nur diese Organisation.
     * Einträge ohne Organisation liefert der Plattformbetrieb zu ({@see platformSubject()}), Einträge anderer
     * Organisationen geben diese selbst heraus (#434).
     *
     * Mit Ident Konto und Kennungen zusammen übergeben, sonst fehlt ein Teil (`Federation\IdentAccounts::of()`).
     *
     * @param  AuditPurpose  $purpose  Zweck und Geschäftsnummer (AI3)
     * @param  list<string>  $subjects  Kennungen aus Ident zum selben Konto, zeichengenau
     * @return array{entries: list<array{occurred_at: string, action: string, role: string, result: string|null, repeated?: int, window_from?: string, last_at?: string}>, complete: bool, scope: 'organization'} `role`: `actor` oder `target`; `complete` false: mehr als {@see MAX_ROWS} Einträge
     */
    public static function subject(string $organizationId, AuditPurpose $purpose, string $accountId, array $subjects = []): array
    {
        if (! Str::isUuid($organizationId)) {
            throw new InvalidArgumentException('Protokoll: Die Organisation ist Pflicht.');
        }

        return [...self::disclosure($organizationId, $accountId, $subjects), 'scope' => 'organization'];
    }

    /**
     * Auskunft zu einem Datensatz (#299): Zugriffe auf Felder mit erhöhtem Schutz, Notfallzugriffe und Bekanntgaben, deren Angaben seine
     * interne Referenz nennen, neueste zuerst. Ohne Inhalt und ohne die handelnde Person: Genannt ist nur ihre Art; ob die Auskunft
     * Mitarbeitende nennt, ist offen (EduKSX-Architektur #22). Abfragen über viele Datensätze ohne Referenz (`AccessCheck::scopes()`)
     * lassen sich keinem Datensatz zuordnen und fehlen.
     *
     * @param  AuditPurpose  $purpose  Zweck und Geschäftsnummer (AI3)
     * @param  string  $reference  interne Referenz, UUID oder ULID, nie ein Name
     * @return array{entries: list<array{occurred_at: string, action: string, by: string, ability: string|null, category: string|null, recipient: string|null, field: string|null, purpose: string|null, result: string|null, repeated?: int, window_from?: string, last_at?: string}>, complete: bool} `category`: Zweckkategorie des Rechts (E77 k); `recipient`: Kategorie der empfangenden Stelle bei einer Bekanntgabe
     *
     * @throws InvalidArgumentException ohne gültige Referenz
     */
    public static function record(string $organizationId, AuditPurpose $purpose, string $reference): array
    {
        if (! Str::isUuid($organizationId)) {
            throw new InvalidArgumentException('Protokoll: Die Organisation ist Pflicht.');
        }
        $rows = self::whereRecord(self::query($organizationId, []), $reference)->orderByDesc('id')->limit(self::MAX_ROWS + 1)->get()->all();
        $entries = [];
        foreach (array_slice($rows, 0, self::MAX_ROWS) as $row) {
            $details = json_decode((string) ($row->details ?? ''), true);
            $details = is_array($details) ? $details : [];
            if (! is_array($details['records'] ?? null) || ! in_array(strtolower($reference), array_map(strtolower(...), array_filter($details['records'], is_string(...))), true)) {
                continue;
            }
            $text = fn (string $key): ?string => is_string($details[$key] ?? null) && $details[$key] !== '' ? $details[$key] : null;
            $entries[] = [
                'occurred_at' => self::time((string) $row->occurred_at), 'action' => (string) $row->action, 'by' => (string) $row->actor_type,
                'ability' => $text('ability'), 'category' => $text('category'), 'recipient' => $text('recipient_category'), 'field' => $text('field'), 'purpose' => $text('purpose'),
                'result' => isset($row->result) ? (string) $row->result : null, ...self::repetition($row),
            ];
        }

        return ['entries' => $entries, 'complete' => count($rows) <= self::MAX_ROWS];
    }

    /**
     * Auskunft über die Einträge ohne Organisation (#329), in derselben Form wie {@see subject()}. Der Plattformbetrieb
     * liefert diesen Teil der Schule, die Auskunft gibt (#434); Einträge von Organisationen enthält er nie.
     *
     * @param  list<string>  $subjects  Kennungen aus Ident zum selben Konto, zeichengenau
     * @return array{entries: list<array{occurred_at: string, action: string, role: string, result: string|null, repeated?: int, window_from?: string, last_at?: string}>, complete: bool, scope: 'platform'}
     */
    public static function platformSubject(string $accountId, array $subjects = []): array
    {
        return [...self::platformDisclosure($accountId, $subjects, false), 'scope' => 'platform'];
    }

    /**
     * @param  list<string>  $subjects
     * @param  bool  $everywhere  auch Einträge von Organisationen
     * @return array{entries: list<array{occurred_at: string, action: string, role: string, result: string|null, repeated?: int, window_from?: string, last_at?: string}>, complete: bool}
     */
    private static function platformDisclosure(string $accountId, array $subjects, bool $everywhere): array
    {
        // Schritte zu den Plattformrollen des Kontos über die Zuweisungen (Architektur RO16 PP9, #343): das Protokoll
        // nennt dort nur die Zuweisung; kein neues Feld, keine Kennungen der beantragenden oder bestätigenden Person
        $ids = [];
        $complete = true;
        if ($accountId !== '' && Schema::hasTable(self::PLATFORM_ASSIGNMENTS)) {
            $ids = array_values(array_map(strval(...), DB::table(self::PLATFORM_ASSIGNMENTS)
                ->where(fn ($q) => $q->whereIn('subject', $subjects)->when(! self::exact(strtolower($accountId), $subjects), fn ($o) => $o->orWhereRaw('lower(subject) = ?', [strtolower($accountId)])))->pluck('id')->all()));
            // Zuweisungen, die vor ihren Einträgen gelöscht werden, machen die Auskunft unvollständig (Auflage G8)
            $complete = (int) config('eduksx.access_assignments.retention_years', 5) * 365 >= SecurityRetention::days('roles');
        }
        $result = self::disclosure(null, $accountId, $subjects, $ids, $everywhere);

        return ['entries' => $result['entries'], 'complete' => $result['complete'] && $complete];
    }

    /**
     * Auskunft an die Person selbst (#658), in derselben Form wie {@see subject()}: Einträge aller Organisationen und solche ohne
     * Organisation. Geschlossene Protokolle gelöschter Organisationen (AI8) fehlen.
     *
     * @internal für `Disclosure\PersonalData`, das die Ausgabe festhält
     *
     * @param  list<string>  $subjects  Kennungen aus Ident zum selben Konto, zeichengenau
     * @return array{entries: list<array{occurred_at: string, action: string, role: string, result: string|null, repeated?: int, window_from?: string, last_at?: string}>, complete: bool}
     */
    public static function own(string $accountId, array $subjects = []): array
    {
        return self::platformDisclosure($accountId, $subjects, true);
    }

    /**
     * Hat dieses Konto den Schritt selbst getan (als UUID oder als Angabe `by`)? Kennungen aus Ident zeichengenau.
     *
     * @param  list<string>  $uuids
     * @param  list<string>  $subjects
     */
    private static function actedBy(stdClass $row, string $id, array $uuids, array $subjects): bool
    {
        if (isset($row->actor_id)) {
            return in_array((string) $row->actor_id, $uuids, true);
        }
        $details = json_decode((string) ($row->details ?? ''), true);
        $by = is_array($details) ? ($details['by'] ?? null) : null;

        return is_string($by) && (in_array($by, $subjects, true) || (strtolower($by) === $id && ! self::exact($id, $subjects)));
    }

    /** Zuweisungen der Plattformrollen (Access, #321); nur über den Tabellennamen, ohne Abhängigkeit vom Bereich. */
    private const PLATFORM_ASSIGNMENTS = 'access_platform_assignments';

    /**
     * @param  list<string>  $subjects  Kennungen aus Ident zum selben Konto
     * @param  list<string>  $assignmentIds  Zuweisungen von Plattformrollen dieses Kontos (nur ohne Organisation, PP9)
     * @return array{entries: list<array{occurred_at: string, action: string, role: string, result: string|null, repeated?: int, window_from?: string, last_at?: string}>, complete: bool}
     */
    private static function disclosure(?string $organizationId, string $accountId, array $subjects = [], array $assignmentIds = [], bool $everywhere = false): array
    {
        $id = strtolower($accountId);
        if ($id === '') {
            return ['entries' => [], 'complete' => true];
        }
        $subjects = array_values(array_filter($subjects, fn (string $subject): bool => $subject !== ''));
        $ids = array_values(array_unique([$id, ...array_map(strtolower(...), $subjects)]));   // Ziele stehen nur klein geschrieben im Protokoll, dort trennt die Schreibweise nicht
        $uuids = array_values(array_filter($ids, Str::isUuid(...)));   // `actor_id` ist eine UUID-Spalte
        $withTarget = Schema::hasColumn(SecurityLog::table(), 'hash_version');
        $assignmentIds = array_values(array_filter(array_map(strtolower(...), $assignmentIds), Str::isUuid(...)));
        $rows = ($everywhere ? self::everywhere() : self::query($organizationId, []))->where(function ($q) use ($ids, $uuids, $withTarget, $assignmentIds): void {
            $q->whereIn('actor_id', $uuids);
            foreach (array_diff($ids, $uuids) as $reference) {
                $q->orWhere(fn ($by) => $by->whereNull('actor_id')->whereRaw("lower(cast(details as text)) like ? escape '\\'", [self::byPattern($reference)]));
            }
            if ($withTarget) {
                $q->orWhere(fn ($t) => $t->whereIn('target_type', self::ACCOUNT_TARGETS)->whereIn('target_id', $ids));
                if ($assignmentIds !== []) {
                    $q->orWhere(fn ($t) => $t->where('target_type', 'platform_assignment')->whereIn('target_id', $assignmentIds));
                }
            }
        })->orderByDesc('id')->limit(self::MAX_ROWS + 1)->get()->all();

        $entries = [];
        foreach (array_slice($rows, 0, self::MAX_ROWS) as $row) {
            $role = match (true) {
                in_array($row->target_id ?? null, $ids, true) && in_array($row->target_type ?? null, self::ACCOUNT_TARGETS, true) => 'target',
                self::actedBy($row, $id, $uuids, $subjects) => 'actor',
                ($row->target_type ?? null) === 'platform_assignment' && in_array($row->target_id ?? null, $assignmentIds, true) => 'subject',
                default => null,   // nur die Schreibweise der Kennung stimmt überein: eine andere Person
            };
            if ($role !== null) {
                $entries[] = [
                    'occurred_at' => self::time((string) $row->occurred_at),
                    'action' => (string) $row->action,
                    'role' => $role,
                    'result' => isset($row->result) ? (string) $row->result : null,
                    ...self::repetition($row),
                ];
            }
        }

        return ['entries' => $entries, 'complete' => count($rows) <= self::MAX_ROWS];
    }

    /**
     * Ist die Angabe selbst eine Kennung aus Ident? Dann gilt sie zeichengenau, sonst ohne Unterschied der Schreibweise.
     *
     * @param  list<string>  $subjects
     */
    private static function exact(string $id, array $subjects): bool
    {
        return in_array($id, array_map(strtolower(...), $subjects), true);
    }

    /** Suchmuster für `"by":"…"` in den Angaben, klein geschrieben. */
    private static function byPattern(string $reference): string
    {
        $json = (string) json_encode(['by' => $reference], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return '%'.addcslashes(substr($json, 1, -1), '%_\\').'%';   // ohne die Klammern des Objekts
    }

    /** Einträge aller Organisationen und solche ohne; geschlossene Protokolle (AI8) bleiben zu. */
    private static function everywhere(): Builder
    {
        $query = DB::table(SecurityLog::table());
        if (SecurityRetention::installed()) {
            $query->whereNull('erased_at');
        }
        $closed = ClosedAudits::closed();

        return $closed === [] ? $query : $query->where(fn ($q) => $q->whereNull('organization_id')->orWhereNotIn('organization_id', $closed));
    }

    /**
     * @param  string|null  $organizationId  null: nur Einträge ohne Organisation
     * @param  array<string, mixed>  $filter
     */
    private static function query(?string $organizationId, array $filter): Builder
    {
        if ($organizationId !== null && ! Str::isUuid($organizationId)) {
            throw new InvalidArgumentException('Protokoll: Die Organisation ist Pflicht.');
        }
        if (array_diff(array_keys($filter), ['action', 'actor_type', 'actor_id', 'target', 'result', 'from', 'to']) !== []) {
            throw new InvalidArgumentException('Protokoll: unbekannter Filter.');
        }
        if ($organizationId !== null) {
            ClosedAudits::assertReadable($organizationId);
        }
        $table = SecurityLog::table();
        $query = $organizationId === null
            ? DB::table($table)->whereNull('organization_id')
            : DB::table($table)->where('organization_id', strtolower($organizationId));
        if (SecurityRetention::installed()) {
            $query->whereNull('erased_at');
        }
        if (array_key_exists('action', $filter)) {
            $action = $filter['action'];
            if (! is_string($action) || preg_match('/^[a-z][a-z0-9_.]{0,59}$/D', $action) !== 1) {
                throw new InvalidArgumentException('Protokoll: Die Aktion besteht aus Kleinbuchstaben, Ziffern, Punkt und Unterstrich.');
            }
            $query->whereRaw("action like ? escape '\\'", [str_replace('_', '\\_', $action).'%']);
        }
        if (array_key_exists('actor_type', $filter)) {
            if (! in_array($filter['actor_type'], self::ACTOR_TYPES, true)) {
                throw new InvalidArgumentException('Protokoll: unbekannte Art der handelnden Stelle.');
            }
            $query->where('actor_type', $filter['actor_type']);
        }
        if (array_key_exists('actor_id', $filter)) {
            $actor = $filter['actor_id'];
            if (! is_string($actor) || ! Str::isUuid($actor)) {
                throw new InvalidArgumentException('Protokoll: Die handelnde Person braucht eine UUID.');
            }
            $query->where('actor_id', strtolower($actor));
        }
        if (array_key_exists('target', $filter)) {
            $target = $filter['target'];
            if (! is_array($target) || ! is_string($target['type'] ?? null) || ! is_string($target['id'] ?? null) || $target['id'] === '' || ! Schema::hasColumn($table, 'hash_version')) {
                throw new InvalidArgumentException('Protokoll: Das Ziel braucht Art und ID.');
            }
            $query->where('target_type', $target['type'])->where('target_id', strtolower($target['id']));
        }
        if (array_key_exists('result', $filter)) {
            if (! in_array($filter['result'], SecurityLog::RESULTS, true) || ! Schema::hasColumn($table, 'hash_version')) {
                throw new InvalidArgumentException('Protokoll: unbekanntes Ergebnis.');
            }
            $query->where('result', $filter['result']);
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
            if (! array_key_exists($key, $filter)) {
                continue;
            }
            $time = $filter[$key];
            if (! $time instanceof DateTimeInterface) {
                throw new InvalidArgumentException('Protokoll: Der Zeitraum braucht einen Zeitpunkt.');
            }
            $query->where('occurred_at', $operator, Carbon::instance($time)->utc()->toDateTimeString());
        }

        return $query;
    }

    /** @return array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>} */
    private static function entry(stdClass $row): array
    {
        $details = is_string($row->details ?? null) ? json_decode($row->details, true) : null;

        return [
            'event_id' => (string) $row->event_id,
            'occurred_at' => self::time((string) $row->occurred_at),
            'action' => (string) $row->action,
            'category' => SecurityRetention::category((string) $row->action, isset($row->result) ? (string) $row->result : null),
            'actor_type' => (string) $row->actor_type,
            'actor_id' => isset($row->actor_id) ? (string) $row->actor_id : null,
            'target_type' => isset($row->target_type) ? (string) $row->target_type : null,
            'target_id' => isset($row->target_id) ? (string) $row->target_id : null,
            'result' => isset($row->result) ? (string) $row->result : null,
            'reason' => isset($row->reason) ? (string) $row->reason : null,
            'details' => is_array($details) ? $details : [],
        ];
    }

    /**
     * Zusammengefasste Wiederholungen (F81 d, E105): Der Eintrag entsteht erst beim Abschluss des Zeitfensters; ohne
     * diese Angaben sähe er wie ein einzelner Zugriff zu dieser Zeit aus. Leer bei allen übrigen Einträgen.
     *
     * @return array{repeated?: int, window_from?: string, last_at?: string}
     */
    private static function repetition(stdClass $row): array
    {
        $details = json_decode((string) ($row->details ?? ''), true);
        if (! is_array($details) || ! is_int($details['repeated'] ?? null)) {
            return [];
        }
        $out = ['repeated' => $details['repeated']];
        foreach (['window_from', 'last_at'] as $key) {
            if (is_string($details[$key] ?? null)) {
                $out[$key] = $details[$key];
            }
        }

        return $out;
    }

    private static function time(string $stored): string
    {
        return str_replace(' ', 'T', substr($stored, 0, 19)).'Z';
    }
}
