<?php

namespace EduKSX\Core\Retention;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Access\ProcessingRestrictions;
use EduKSX\Core\Access\RestrictedDeletions;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Data\DataChanges;
use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Gemeinsamer Löschlauf (#595, DB-Standard B3, B13; Herkunft: Registry `App\Retention`). Das Modul meldet seine Arten in `boot()` an:
 *
 *     RetentionRun::register(new LeftPupils);
 *     RetentionRun::organizationsUsing(fn (): array => School::query()->pluck('id')->all());
 *
 * - **Vorschau und Lauf** gehen denselben Weg; die Vorschau löscht nichts, schreibt nichts und protokolliert nichts.
 * - **Sperren:** zuerst die fachliche ({@see RetentionCategory::held()}), dann die eingeschränkte Bearbeitung (#523), beim Lauf in
 *   derselben Transaktion wie das Löschen.
 * - **Nachweis** im Sicherheitsprotokoll, ohne das nichts gelöscht wird: der Beginn (`retention.started`), je Organisation und Art nur die Anzahl (`retention.deleted`), Fehler nur als Klasse
 *   (`retention.failed`), am Schluss die Summen (`retention.run`). Nie Namen, IDs oder Meldungen.
 * - **Ein Fehler** bei einem Datensatz oder einer Art hält die übrigen nicht auf.
 * - Arten in `eduksx.retention.paused` zählt der Lauf nur, z. B. solange die Frist nicht bestätigt ist.
 *
 * Einschalten mit `eduksx.retention.enabled`; der Befehl `eduksx:loeschlauf` läuft dann täglich. Wer die Vorschau sieht, prüft das Modul.
 *
 * @experimental
 */
final class RetentionRun
{
    /** @var array<string, RetentionCategory> */
    private static array $categories = [];

    /** @var (Closure(): iterable<string>)|null */
    private static ?Closure $organizations = null;

    public static function register(RetentionCategory $category): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{1,59}$/D', $category->key()) !== 1) {
            throw new InvalidArgumentException('Löschlauf: ungültiger Schlüssel einer Art (Kleinbuchstaben, Ziffern und _).');
        }
        self::$categories[$category->key()] = $category;
    }

    /**
     * Alle Organisationen des Moduls, auch ruhende.
     *
     * @param  (Closure(): iterable<string>)|null  $organizations
     */
    public static function organizationsUsing(?Closure $organizations): void
    {
        self::$organizations = $organizations;
    }

    /** @return list<RetentionCategory> */
    public static function categories(): array
    {
        return array_values(self::$categories);
    }

    public static function enabled(): bool
    {
        return config('eduksx.retention.enabled') === true;
    }

    /** Löschen, was fällig ist. */
    public static function run(): RetentionReport
    {
        $asOf = CarbonImmutable::now();
        self::assertPaused();
        $organizations = self::organizations();
        if (! SecurityLog::installed()) {
            throw new LogicException('Löschlauf: Das Sicherheitsprotokoll fehlt, ohne Nachweis löscht der Lauf nichts.');
        }
        SecurityLog::step('retention.started', null, 'ok', null, [], null, Actor::system());   // bleibt auch, wenn der Lauf abbricht
        $waiting = $failures = 0;
        $rows = DataChanges::withSource('job', function () use ($asOf, $organizations, &$waiting, &$failures): array {
            $rows = [];
            foreach (self::$categories as $category) {
                $active = self::active($category);
                $count = 0;
                foreach ($category->perOrganization() ? $organizations : [null] as $organization) {
                    $tally = self::process($category, $organization, $asOf, $asOf, $active);
                    $count += $tally['due'];
                    $waiting += $tally['waiting'];
                    $failures += $tally['failed'] + self::evidence($category, $organization, $active ? $tally['due'] : 0, $tally);
                }
                $rows[] = self::row($category, $active, $count);
            }

            return $rows;
        });
        $report = new RetentionReport($rows, $waiting, $failures);
        SecurityLog::step('retention.run', null, $failures === 0 ? 'ok' : 'failed', null, ['deleted' => $report->total(), 'waiting' => $waiting, 'failed' => $failures], null, Actor::system());

        return $report;
    }

    /**
     * Was der Lauf jetzt löschen würde und was in den nächsten Tagen fällig wird.
     *
     * @param  string|null  $organizationId  nur diese Organisation, ohne die Arten der ganzen Installation; null: alle
     */
    public static function preview(int $days = 30, ?string $organizationId = null): RetentionReport
    {
        $today = CarbonImmutable::now();
        self::assertPaused();
        $organizations = $organizationId !== null ? [$organizationId] : self::organizations();
        $waiting = $failures = 0;
        $rows = [];
        foreach (self::$categories as $category) {
            if ($organizationId !== null && ! $category->perOrganization()) {
                continue;
            }
            $count = $later = 0;
            foreach ($category->perOrganization() ? $organizations : [null] as $organization) {
                $now = self::process($category, $organization, $today, $today, false);
                $count += $now['due'];
                $waiting += $now['waiting'];
                $failures += $now['failed'];
                $later += $days > 0 ? self::process($category, $organization, $today->addDays($days), $today, false)['due'] : 0;
            }
            $rows[] = self::row($category, self::active($category), $count, max(0, $later - $count));
        }

        return new RetentionReport($rows, $waiting, $failures);
    }

    /**
     * Rohzahlen für die Seite «Löschfristen» (KONZEPT-ADMINSEITEN E4-9, E4-10; #681). Kleine Zahlen unterdrückt erst die Seite: Diese Werte
     * gehören weder in eine Ausgabe noch in ein Protokoll.
     *
     * @return array{rows: list<array{category: string, label: string, deadline: string, active: bool, count: int, soon: int, persons: int|null, oldest: string|null}>, waiting: int, failed: int}
     *
     * @internal
     */
    public static function figures(int $days, ?string $organizationId): array
    {
        $report = self::preview($days, $organizationId);
        $today = CarbonImmutable::now();
        $organizations = $organizationId !== null ? [$organizationId] : self::organizations();
        $rows = [];
        foreach ($report->rows as $row) {
            $category = self::$categories[$row['category']];
            $persons = [];
            $oldest = null;
            foreach ($row['count'] > 0 ? ($category->perOrganization() ? $organizations : [null]) : [] as $organization) {
                foreach (self::process($category, $organization, $today, $today, false)['items'] as $item) {
                    $oldest = $oldest === null ? $item->dueOn : min($oldest, $item->dueOn);
                    $persons = $persons === null || $item->personId === null || $item->personId === '' ? null : $persons + [strtolower($item->personId) => true];
                }
            }
            $rows[] = [...$row, 'persons' => $persons === null ? null : count($persons), 'oldest' => $oldest];
        }

        return ['rows' => $rows, 'waiting' => $report->waiting, 'failed' => $report->failed];
    }

    /** @internal Tests */
    public static function reset(): void
    {
        self::$categories = [];
        self::$organizations = null;
    }

    /** @return list<string> */
    private static function organizations(): array
    {
        $needed = array_filter(self::$categories, fn (RetentionCategory $category): bool => $category->perOrganization()) !== [];
        if (! $needed) {
            return [];
        }
        $organizations = self::$organizations ?? throw new LogicException('Löschlauf: RetentionRun::organizationsUsing() fehlt im Modul.');
        $ids = [];
        foreach ($organizations() as $id) {
            $ids[] = $id;
        }

        return $ids;
    }

    /** Ein Tippfehler in `paused` hielte nichts an. */
    private static function assertPaused(): void
    {
        if (array_diff((array) config('eduksx.retention.paused', []), array_keys(self::$categories)) !== []) {
            throw new LogicException('Löschlauf: eduksx.retention.paused nennt eine Art, die es nicht gibt.');
        }
    }

    private static function active(RetentionCategory $category): bool
    {
        return ! in_array($category->key(), (array) config('eduksx.retention.paused', []), true);
    }

    /**
     * Ein Durchgang für Vorschau und Lauf.
     *
     * @param  CarbonImmutable  $asOf  Stichtag der Frist; in der Vorschau auch später als heute
     * @return array{due: int, waiting: int, failed: int, errors: array<string, true>, items: list<RetentionItem>} `due`: gelöscht bzw. ohne Hindernis;
     *                                                                                                             `items`: diese Datensätze, nur in der Vorschau
     */
    private static function process(RetentionCategory $category, ?string $organization, CarbonImmutable $asOf, CarbonImmutable $today, bool $apply): array
    {
        $tally = ['due' => 0, 'waiting' => 0, 'failed' => 0, 'errors' => [], 'items' => []];
        try {
            $items = self::within($organization, function () use ($category, $asOf): array {
                $items = [];
                foreach ($category->due($asOf) as $item) {
                    $items[] = $item;   // zuerst lesen, dann löschen: Manche Datenbank verliert sonst Zeilen
                }

                return $items;
            });
        } catch (Throwable $e) {
            return [...$tally, 'failed' => 1, 'errors' => [class_basename($e) => true]];
        }
        foreach ($items as $item) {
            try {
                $outcome = self::within($organization, fn (): string => self::item($category, $organization, $item, $asOf, $today, $apply));
                $tally['due'] += $outcome === 'due' ? 1 : 0;
                if ($outcome === 'due' && ! $apply) {
                    $tally['items'][] = $item;
                }
                $tally['waiting'] += $outcome === 'waiting' ? 1 : 0;
            } catch (Throwable $e) {
                $tally['failed']++;
                $tally['errors'][class_basename($e)] = true;
            }
        }

        return $tally;
    }

    /** @return 'due'|'waiting'|'gone' */
    private static function item(RetentionCategory $category, ?string $organization, RetentionItem $item, CarbonImmutable $asOf, CarbonImmutable $today, bool $apply): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $item->dueOn) !== 1 || $item->dueOn > $asOf->toDateString()) {
            throw new InvalidArgumentException('Löschlauf: Die Frist eines Datensatzes ist noch nicht abgelaufen.');
        }
        if ($organization !== null && strcasecmp((string) $item->organizationId, $organization) !== 0) {
            throw new LogicException('Löschlauf: Ein Datensatz nennt keine oder eine andere Organisation.');   // sonst gälte die falsche Einschränkung
        }
        if ($apply && ! $category->stillDue($item, $asOf)) {
            return 'gone';
        }
        if ($category->held($item)) {
            return 'waiting';
        }
        $resource = $category->resource();
        if ($resource !== null) {
            if ($organization === null) {
                throw new LogicException('Löschlauf: Eine Ressource mit eingeschränkter Bearbeitung gehört einer Organisation.');
            }
            $wait = $apply ? RestrictedDeletions::check($organization, $resource, $item->id, $item->dueOn)
                : RestrictedDeletions::preview($organization, $resource, $item->id, $item->dueOn, $asOf->gt($today) ? $asOf->utc()->toDateString() : null);
            if ($wait->waits) {
                return 'waiting';
            }
        }
        if (! $apply) {
            return 'due';
        }
        if (! $category->delete($item)) {
            return 'gone';
        }
        if ($resource !== null) {
            ProcessingRestrictions::forgetRecord($organization, $resource, $item->id);
        }

        return 'due';
    }

    /**
     * Eine Transaktion je Datensatz, mit der Organisation für Modelle und Datenbank; in einer äusseren Transaktion ein Sicherungspunkt.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private static function within(?string $organization, Closure $work): mixed
    {
        return $organization !== null ? RowSecurity::run($organization, $work) : DB::transaction(fn (): mixed => $work());
    }

    /**
     * @param  array{due: int, waiting: int, failed: int, errors: array<string, true>, items: list<RetentionItem>}  $tally
     * @return int 1, wenn sich der Nachweis nicht schreiben liess
     */
    private static function evidence(RetentionCategory $category, ?string $organization, int $deleted, array $tally): int
    {
        try {
            if ($deleted > 0) {
                SecurityLog::step('retention.deleted', null, 'ok', $organization, ['category' => $category->key(), 'count' => $deleted], null, Actor::system());
            }
            if ($tally['failed'] > 0) {
                SecurityLog::step('retention.failed', null, 'failed', $organization, ['category' => $category->key(), 'count' => $tally['failed'], 'errors' => array_keys($tally['errors'])], null, Actor::system());
            }

            return 0;
        } catch (Throwable) {
            return 1;
        }
    }

    /** @return array{category: string, label: string, deadline: string, active: bool, count: int, soon: int} */
    private static function row(RetentionCategory $category, bool $active, int $count, int $soon = 0): array
    {
        return ['category' => $category->key(), 'label' => $category->label(), 'deadline' => $category->deadline(), 'active' => $active, 'count' => $count, 'soon' => $soon];
    }
}
