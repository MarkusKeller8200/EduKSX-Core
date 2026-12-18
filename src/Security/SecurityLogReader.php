<?php

namespace EduKSX\Core\Security;

use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;

/**
 * Sicherheitsprotokoll lesen (#188, K3, K6): immer für genau eine Organisation, gefiltert und seitenweise, ohne
 * leere Hüllen. Der Baustein prüft kein Recht und protokolliert nichts: Aufgerufen wird er über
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
     * Einträge einer Organisation, neueste zuerst.
     *
     * @param  array{action?: string, actor_id?: string, target?: array{type: string, id: string}, result?: string, from?: DateTimeInterface, to?: DateTimeInterface}  $filter  `action`: Anfang der Aktion
     * @return array{entries: list<array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}>, page: int, more: bool}
     *
     * @throws InvalidArgumentException bei unbekanntem Filter
     */
    public static function page(string $organizationId, array $filter = [], int $page = 1, int $perPage = self::PER_PAGE): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(200, $perPage));
        $rows = self::query($organizationId, $filter)->orderByDesc('id')->offset(($page - 1) * $perPage)->limit($perPage + 1)->get()->all();
        $more = count($rows) > $perPage;

        return ['entries' => array_map(self::entry(...), array_slice($rows, 0, $perPage)), 'page' => $page, 'more' => $more];
    }

    /**
     * Alle Treffer für einen Export, älteste zuerst, höchstens {@see MAX_ROWS}.
     *
     * @param  array{action?: string, actor_id?: string, target?: array{type: string, id: string}, result?: string, from?: DateTimeInterface, to?: DateTimeInterface}  $filter
     * @return array{entries: list<array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}>, complete: bool}
     */
    public static function all(string $organizationId, array $filter = []): array
    {
        $rows = self::query($organizationId, $filter)->orderBy('id')->limit(self::MAX_ROWS + 1)->get()->all();

        return ['entries' => array_map(self::entry(...), array_slice($rows, 0, self::MAX_ROWS)), 'complete' => count($rows) <= self::MAX_ROWS];
    }

    /**
     * Auskunft: Einträge, in denen dieses Konto handelnde Person oder Ziel ist, neueste zuerst. Ohne Angaben,
     * Begründung und Gegenseite, damit nichts über Dritte hinausgeht.
     *
     * @return list<array{occurred_at: string, action: string, role: string, result: string|null}> `role`: `actor` oder `target`
     */
    public static function subject(string $organizationId, string $accountId): array
    {
        $id = strtolower($accountId);
        $uuid = Str::isUuid($id);   // `actor_id` ist eine UUID-Spalte
        $withTarget = Schema::hasColumn(SecurityLog::table(), 'hash_version');
        if ($id === '' || (! $uuid && ! $withTarget)) {
            return [];
        }
        $rows = self::query($organizationId, [])->where(function ($q) use ($id, $uuid, $withTarget): void {
            if ($uuid) {
                $q->where('actor_id', $id);
            }
            if ($withTarget) {
                $q->orWhere('target_id', $id);
            }
        })->orderByDesc('id')->limit(self::MAX_ROWS)->get()->all();

        return array_map(fn (stdClass $row): array => [
            'occurred_at' => self::time((string) $row->occurred_at),
            'action' => (string) $row->action,
            'role' => $uuid && $row->actor_id === $id ? 'actor' : 'target',
            'result' => isset($row->result) ? (string) $row->result : null,
        ], $rows);
    }

    /** @param  array<string, mixed>  $filter */
    private static function query(string $organizationId, array $filter): Builder
    {
        if (! Str::isUuid($organizationId)) {
            throw new InvalidArgumentException('Protokoll: Die Organisation ist Pflicht.');
        }
        if (array_diff(array_keys($filter), ['action', 'actor_id', 'target', 'result', 'from', 'to']) !== []) {
            throw new InvalidArgumentException('Protokoll: unbekannter Filter.');
        }
        $table = SecurityLog::table();
        $query = DB::table($table)->where('organization_id', strtolower($organizationId));
        if (SecurityRetention::installed()) {
            $query->whereNull('erased_at');
        }
        $action = $filter['action'] ?? null;
        if (is_string($action) && $action !== '') {
            if (preg_match('/^[a-z][a-z0-9_.]{0,59}$/', $action) !== 1) {
                throw new InvalidArgumentException('Protokoll: Die Aktion besteht aus Kleinbuchstaben, Ziffern, Punkt und Unterstrich.');
            }
            $query->whereRaw("action like ? escape '\\'", [str_replace('_', '\\_', $action).'%']);
        }
        $actor = $filter['actor_id'] ?? null;
        if (is_string($actor) && $actor !== '') {
            if (! Str::isUuid($actor)) {
                throw new InvalidArgumentException('Protokoll: Die handelnde Person braucht eine UUID.');
            }
            $query->where('actor_id', strtolower($actor));
        }
        $target = $filter['target'] ?? null;
        if (is_array($target) && is_string($target['type'] ?? null) && is_string($target['id'] ?? null) && Schema::hasColumn($table, 'hash_version')) {
            $query->where('target_type', $target['type'])->where('target_id', strtolower($target['id']));
        }
        $result = $filter['result'] ?? null;
        if (is_string($result) && $result !== '') {
            if (! in_array($result, SecurityLog::RESULTS, true) || ! Schema::hasColumn($table, 'hash_version')) {
                throw new InvalidArgumentException('Protokoll: unbekanntes Ergebnis.');
            }
            $query->where('result', $result);
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
            if (($filter[$key] ?? null) instanceof DateTimeInterface) {
                $query->where('occurred_at', $operator, Carbon::instance($filter[$key])->utc()->toDateTimeString());
            }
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
            'category' => SecurityRetention::category((string) $row->action),
            'actor_type' => (string) $row->actor_type,
            'actor_id' => isset($row->actor_id) ? (string) $row->actor_id : null,
            'target_type' => isset($row->target_type) ? (string) $row->target_type : null,
            'target_id' => isset($row->target_id) ? (string) $row->target_id : null,
            'result' => isset($row->result) ? (string) $row->result : null,
            'reason' => isset($row->reason) ? (string) $row->reason : null,
            'details' => is_array($details) ? $details : [],
        ];
    }

    private static function time(string $stored): string
    {
        return str_replace(' ', 'T', substr($stored, 0, 19)).'Z';
    }
}
