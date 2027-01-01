<?php

namespace EduKSX\Core\Security;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * Zugriffe von Diensten auf die Daten einer Organisation lesen (Architektur KONZEPT-ROLLEN §8i DT7; #558): immer genau eine
 * Organisation, mit Zweck und Geschäftsnummer ({@see AuditPurpose}). Gezeigt werden Zeitpunkt, Dienst, Scopes, Ergebnis und bei
 * besonders schützenswerten Daten die Anzahl der Datensätze, nie eine Person, ein Token oder eine Referenz. Verwaltungseinträge und
 * eigene Einträge des Moduls gehören nicht dazu.
 *
 * Der Baustein prüft kein Recht und protokolliert nichts: Im lokalen Betrieb ruft ihn `Access\AuditLog::services()` auf (Recht
 * `access.audit.read`), mit Ident das Modul, das Recht und Protokoll selbst sicherstellt.
 *
 * @experimental
 */
final class ServiceAuditReader
{
    /** Referenzen bzw. Auswahl und Anzahl der Datensätze zu einem Zugriff auf besonders schützenswerte Daten. */
    public const RECORDS = 'service.records';

    /** Einträge zu besonders schützenswerten Daten. */
    public const SENSITIVE = ['service.access_sensitive', self::RECORDS];

    /** Zugriffe und abgewiesene Aufrufe. */
    public const ACTIONS = ['service.access', 'service.used', 'token.used', 'ident_token.used', 'ident_token.rejected', ...self::SENSITIVE];

    /** Nur ein Ja bleibt gemerkt. */
    private static bool $installed = false;

    /** Migration `add_organization_and_holds_to_service_account_audit` ausgeführt? */
    public static function installed(): bool
    {
        return self::$installed = self::$installed || Schema::hasColumn(self::table(), 'organization_id');
    }

    /** Nur für Tests und nach der Migration. */
    public static function flush(): void
    {
        self::$installed = false;
    }

    /** @internal */
    public static function table(): string
    {
        return (string) config('eduksx.service_accounts.tables.audit', 'service_account_audit');
    }

    /**
     * Nur Massenabrufe: Sie nennen Auswahl und Anzahl statt Referenzen.
     *
     * @internal
     */
    public static function whereBulk(Builder $query): Builder
    {
        return $query->whereRaw("cast(details as text) like '%\"selection\"%'");
    }

    /**
     * Zugriffe, neueste zuerst.
     *
     * @param  array{sensitive?: bool, from?: DateTimeInterface, to?: DateTimeInterface}  $filter  `sensitive`: nur besonders schützenswerte Daten
     * @return array{entries: list<array{event_id: string, occurred_at: string, action: string, service: string, scopes: list<string>, result: string, count: int|null, bulk: bool}>, page: int, more: bool}
     *
     * @throws InvalidArgumentException bei unbekanntem Filter
     */
    public static function page(string $organizationId, AuditPurpose $purpose, array $filter = [], int $page = 1, int $perPage = SecurityLogReader::PER_PAGE): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(200, $perPage));
        $rows = self::query($organizationId, $filter)->orderByDesc('id')->offset(($page - 1) * $perPage)->limit($perPage + 1)->get()->all();

        return ['entries' => self::entries(array_slice($rows, 0, $perPage)), 'page' => $page, 'more' => count($rows) > $perPage];
    }

    /**
     * Alle Treffer für einen Export, älteste zuerst, höchstens {@see SecurityLogReader::MAX_ROWS}.
     *
     * @param  array{sensitive?: bool, from?: DateTimeInterface, to?: DateTimeInterface}  $filter
     * @return array{entries: list<array{event_id: string, occurred_at: string, action: string, service: string, scopes: list<string>, result: string, count: int|null, bulk: bool}>, complete: bool}
     */
    public static function all(string $organizationId, AuditPurpose $purpose, array $filter = []): array
    {
        $rows = self::query($organizationId, $filter)->orderBy('id')->limit(SecurityLogReader::MAX_ROWS + 1)->get()->all();

        return ['entries' => self::entries(array_slice($rows, 0, SecurityLogReader::MAX_ROWS)), 'complete' => count($rows) <= SecurityLogReader::MAX_ROWS];
    }

    /**
     * Alle Zugriffe einer Organisation ohne Obergrenze, älteste zuerst, für die Herausgabe nach ihrer Löschung (AI8).
     *
     * @return Generator<int, array{event_id: string, occurred_at: string, action: string, service: string, scopes: list<string>, result: string, count: int|null, bulk: bool}>
     *
     * @internal
     */
    public static function whole(string $organizationId): Generator
    {
        foreach (self::query($organizationId, [])->lazyById(1000)->chunk(1000) as $rows) {
            yield from self::entries($rows->all());
        }
    }

    /**
     * Zugriffe von Diensten auf einen bestimmten Datensatz (#299). `bulk`: Massenabrufe, in denen er enthalten sein kann; sie nennen nur
     * Auswahl und Anzahl.
     *
     * @param  string  $reference  interne Referenz, UUID oder ULID
     * @return array{entries: list<array{event_id: string, occurred_at: string, action: string, service: string, scopes: list<string>, result: string, count: int|null, bulk: bool}>, complete: bool, bulk: int}
     */
    public static function record(string $organizationId, AuditPurpose $purpose, string $reference): array
    {
        $query = self::query($organizationId, [])->where('action', self::RECORDS);
        $bulk = self::whereBulk(clone $query)->count();
        $rows = SecurityLogReader::whereRecord($query, $reference)->orderByDesc('id')->limit(SecurityLogReader::MAX_ROWS + 1)->get()->all();

        return ['entries' => self::entries(array_slice($rows, 0, SecurityLogReader::MAX_ROWS)), 'complete' => count($rows) <= SecurityLogReader::MAX_ROWS, 'bulk' => $bulk];
    }

    /** @param  array<string, mixed>  $filter */
    private static function query(string $organizationId, array $filter): Builder
    {
        if (! Str::isUuid($organizationId)) {
            throw new InvalidArgumentException('Protokoll der Servicekonten: Die Organisation ist Pflicht.');
        }
        if (! self::installed()) {
            throw new LogicException('Protokoll der Servicekonten: Die Migration add_organization_and_holds_to_service_account_audit fehlt.');
        }
        if (array_diff(array_keys($filter), ['sensitive', 'from', 'to']) !== []) {
            throw new InvalidArgumentException('Protokoll der Servicekonten: unbekannter Filter.');
        }
        ClosedAudits::assertReadable($organizationId);
        $query = DB::table(self::table())->where('organization_id', strtolower($organizationId))
            ->whereIn('action', ($filter['sensitive'] ?? false) === true ? self::SENSITIVE : self::ACTIONS);
        foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
            if (! array_key_exists($key, $filter)) {
                continue;
            }
            if (! $filter[$key] instanceof DateTimeInterface) {
                throw new InvalidArgumentException('Protokoll der Servicekonten: Der Zeitraum braucht einen Zeitpunkt.');
            }
            $query->where('created_at', $operator, CarbonImmutable::instance($filter[$key])->setTimezone(self::timezone())->toDateTimeString());
        }

        return $query;
    }

    /**
     * @param  array<stdClass>  $rows
     * @return list<array{event_id: string, occurred_at: string, action: string, service: string, scopes: list<string>, result: string, count: int|null, bulk: bool}>
     */
    private static function entries(array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (stdClass $row): string => (string) $row->service_account_id, $rows))));
        $names = $ids === [] ? [] : DB::table((string) config('eduksx.service_accounts.tables.accounts', 'service_accounts'))->whereIn('id', $ids)->pluck('name', 'id')->all();
        $out = [];
        foreach ($rows as $row) {
            $details = json_decode((string) $row->details, true);
            $details = is_array($details) ? $details : [];
            $scopes = $details['scopes'] ?? (is_string($details['scope'] ?? null) ? [$details['scope']] : []);
            $account = (string) $row->service_account_id;
            $out[] = [
                'event_id' => (string) $row->event_id,
                'occurred_at' => CarbonImmutable::parse((string) $row->created_at, self::timezone())->utc()->format('Y-m-d\TH:i:s\Z'),
                'action' => (string) $row->action,
                'service' => (string) ($names[$account] ?? ($account !== '' ? $account : (is_string($details['service'] ?? null) ? $details['service'] : ''))),
                'scopes' => is_array($scopes) ? array_values(array_filter($scopes, is_string(...))) : [],
                'result' => (string) $row->result,
                'count' => is_int($details['count'] ?? null) ? $details['count'] : null,
                'bulk' => isset($details['selection']),
            ];
        }

        return $out;
    }

    private static function timezone(): string
    {
        return (string) config('app.timezone', 'UTC');
    }
}
