<?php

namespace EduKSX\Core\Security;

use Closure;
use EduKSX\Core\Data\Actor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * Protokoll gelöschter Organisationen (#437, Architektur KONZEPT-ROLLEN §8g AI8). Vor der Löschung bestimmt die Schule schriftlich, ob
 * sie bzw. ihre Rechtsnachfolge die Einträge erhält ({@see HANDOVER}) oder ob sie gelöscht werden ({@see DELETE}); laufende Halte werden
 * vorher geklärt. Der Betrieb hält die Weisung mit `eduksx:schulprotokoll` fest, zu zweit.
 *
 * Mit der Löschung der Organisation ist ihr Protokoll geschlossen: {@see SecurityLogReader} und {@see ServiceAuditReader} liefern nichts
 * mehr, weder Liste noch Export, auch nicht an das Modul. Ohne Weisung bleiben die Einträge bis zum Ablauf ihrer Frist
 * ({@see SecurityRetention}); Auskunft und Herausgabe gibt es dann nur zu zweit über `Access\AuditSuccession`.
 *
 * @experimental
 */
final class ClosedAudits
{
    public const TABLE = 'security_closed_organizations';

    public const HANDOVER = 'handover';

    public const DELETE = 'delete';

    public const INSTRUCTIONS = [self::HANDOVER, self::DELETE];

    /** @var (Closure(string): int)|null löscht die Einträge der Dienste (`Service\ServiceAccessLog`) */
    private static ?Closure $services = null;

    private static ?string $opened = null;

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * @param  (Closure(string): int)|null  $step  erhält die ID der Organisation
     *
     * @internal
     */
    public static function servicesUsing(?Closure $step): void
    {
        self::$services = $step;
    }

    public static function isClosed(string $organizationId): bool
    {
        return self::installed() && DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->whereNotNull('closed_at')->exists();
    }

    /**
     * Organisationen mit geschlossenem Protokoll.
     *
     * @internal
     *
     * @return list<string>
     */
    public static function closed(): array
    {
        return self::installed() ? array_values(array_map(strval(...), DB::table(self::TABLE)->whereNotNull('closed_at')->pluck('organization_id')->all())) : [];
    }

    /**
     * Weisung und Stand einer Organisation; null, solange nichts festgehalten ist.
     *
     * @return array{instruction: 'handover'|'delete'|null, case_ref: string|null, closed: bool, settled: bool}|null
     */
    public static function status(string $organizationId): ?array
    {
        $row = self::installed() ? DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->first() : null;

        return $row instanceof stdClass ? [
            'instruction' => match ($row->instruction) {
                self::HANDOVER => self::HANDOVER,
                self::DELETE => self::DELETE,
                default => null,
            },
            'case_ref' => $row->case_ref !== null ? (string) $row->case_ref : null, 'closed' => $row->closed_at !== null, 'settled' => $row->settled_at !== null,
        ] : null;
    }

    /**
     * Was der Weisung noch entgegensteht; leer = bereit.
     *
     * @return list<string>
     */
    public static function problems(string $organizationId): array
    {
        if (! self::installed() || ! SecurityLog::installed()) {
            return ['Die Tabellen fehlen; bitte die Migrationen des Core veröffentlichen und ausführen.'];
        }
        if (! Str::isUuid($organizationId)) {
            return ['Es braucht die ID der Organisation.'];
        }
        $problems = [];
        $holds = count(SecurityHolds::open($organizationId));
        if ($holds > 0) {
            $problems[] = "Es laufen noch {$holds} Halt(e). Sie werden vor der Weisung geklärt (AI8).";
        }
        $status = self::status($organizationId);
        if ($status !== null && $status['closed'] && $status['instruction'] === null) {
            $problems[] = 'Die Organisation ist ohne Weisung gelöscht. Ihre Einträge bleiben bis zum Ablauf der Frist; möglich sind nur Auskunft und Herausgabe zu zweit durch die Informationssicherheit der Plattform (AI8).';
        }

        return $problems;
    }

    /**
     * Was einer neuen oder geänderten Weisung entgegensteht: Sie kommt von der Schule, also vor deren Löschung.
     *
     * @return list<string>
     */
    public static function instructionProblems(string $organizationId): array
    {
        $problems = self::problems($organizationId);
        $status = $problems === [] ? self::status($organizationId) : null;

        return $status !== null && $status['closed'] ? ['Die Organisation ist gelöscht. Ihre Weisung steht fest und lässt sich nicht mehr ändern (AI8).'] : $problems;
    }

    /** Schriftliche Weisung der Schule festhalten; bis zur Löschung ersetzt eine spätere sie, danach steht sie fest (AI8). */
    public static function instruct(string $organizationId, string $instruction, string $caseRef, ?Actor $actor = null): void
    {
        $problems = self::instructionProblems($organizationId);
        if ($problems !== [] || ! in_array($instruction, self::INSTRUCTIONS, true) || preg_match('/^(?=.*\d)[A-Za-z0-9][A-Za-z0-9.\/-]{0,49}$/D', $caseRef) !== 1) {
            throw new InvalidArgumentException($problems !== [] ? implode(' ', $problems) : 'Weisung (handover oder delete) oder Geschäftsnummer fehlt.');
        }
        $id = strtolower($organizationId);
        DB::transaction(function () use ($id, $instruction, $caseRef, $actor): void {
            DB::table(self::TABLE)->upsert([['organization_id' => $id, 'instruction' => $instruction, 'case_ref' => $caseRef, 'instructed_at' => now(), 'settled_at' => null]],
                ['organization_id'], ['instruction', 'case_ref', 'instructed_at', 'settled_at']);
            self::log('access.audit.closure_instructed', $id, ['instruction' => $instruction, 'case' => $caseRef], $actor);
        });
    }

    /** Organisation gelöscht: Ab jetzt liest niemand ihre Einträge. Wiederholbar. */
    public static function close(string $organizationId, ?Actor $actor = null): void
    {
        if (! self::installed()) {
            Log::warning('eduksx.security.closed_organizations_missing');   // Migration fehlt: Die Einträge bleiben lesbar

            return;
        }
        if (! Str::isUuid($organizationId) || self::isClosed($organizationId)) {
            return;
        }
        $id = strtolower($organizationId);
        DB::transaction(function () use ($id, $actor): void {
            DB::table(self::TABLE)->upsert([['organization_id' => $id, 'closed_at' => now()]], ['organization_id'], ['closed_at']);
            if (SecurityLog::installed()) {
                self::log('access.audit.organization_closed', $id, ['instruction' => self::status($id)['instruction'] ?? 'none'], $actor);
            }
        });
    }

    /**
     * Weisung «löschen» ausführen, erst nach der Löschung der Organisation. Die Einträge werden zu leeren Hüllen, die Kette bleibt prüfbar;
     * ein seither gesetzter Halt geht vor.
     *
     * @return array{erased: int, deferred: int, services: int}
     */
    public static function erase(string $organizationId, ?Actor $actor = null): array
    {
        $id = strtolower($organizationId);
        $status = self::status($id);
        if ($status === null || $status['instruction'] !== self::DELETE || ! $status['closed'] || ! SecurityRetention::installed()) {
            throw new LogicException('Gelöscht wird nur mit der Weisung «löschen» und nach der Löschung der Organisation.');
        }
        $result = ['erased' => 0, 'deferred' => 0, 'services' => 0];
        DB::table(SecurityLog::table())->where('organization_id', $id)->whereNull('erased_at')->select('id')->chunkById(500, function ($rows) use (&$result): void {
            $done = SecurityLog::eraseOrDefer(array_values(array_map(intval(...), $rows->pluck('id')->all())));
            $result['erased'] += $done['erased'];
            $result['deferred'] += $done['deferred'];
        });
        $result['services'] = self::$services !== null ? (self::$services)($id) : 0;
        self::settled($id);
        self::log('access.audit.closure_erased', $id, [...$result, 'case' => $status['case_ref']], $actor);

        return $result;
    }

    /**
     * Herausgabe nach der Weisung ist erfolgt.
     *
     * @internal
     */
    public static function settled(string $organizationId): void
    {
        DB::table(self::TABLE)->where('organization_id', strtolower($organizationId))->whereNotNull('instruction')->update(['settled_at' => now()]);
    }

    /**
     * Auskunft oder Herausgabe zu zweit: nur innerhalb dieses Schritts sind die Einträge der Organisation lesbar.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     *
     * @internal
     */
    public static function opened(string $organizationId, Closure $read): mixed
    {
        $before = self::$opened;
        self::$opened = strtolower($organizationId);
        try {
            return $read();
        } finally {
            self::$opened = $before;
        }
    }

    /** @internal Liest niemand mehr? Dann bricht jede Abfrage ab, auch eine eigene des Moduls. */
    public static function assertReadable(string $organizationId): void
    {
        if (self::$opened !== strtolower($organizationId) && self::isClosed($organizationId)) {
            throw new AuditClosed('Das Protokoll dieser Organisation ist geschlossen: Sie ist gelöscht (KONZEPT-ROLLEN AI8).');
        }
    }

    /**
     * Ohne Organisation im Eintrag: Sonst stünde er im geschlossenen Protokoll.
     *
     * @param  array<string, mixed>  $details
     *
     * @internal
     */
    public static function log(string $action, string $organizationId, array $details, ?Actor $actor): void
    {
        SecurityLog::step($action, ['type' => 'organization', 'id' => $organizationId], 'ok', null, $details, null, $actor ?? Actor::system());
    }
}
