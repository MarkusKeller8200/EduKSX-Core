<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;
use Throwable;

/**
 * Überprüfung der lokalen Zuweisungen zum Schuljahreswechsel (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang», R9,
 * E28, E37, E48; Etappe 2b, #156). Bestätigt wird mit {@see Assignments::review()}; hier steht, was offen ist und
 * was mit Versäumtem geschieht. Fristen: {@see ReviewCycle}.
 *
 *     AssignmentReview::due($organizationId);   // IDs der Zuweisungen, die noch zu bestätigen sind
 *     AssignmentReview::run();                  // täglich: erinnern, Versäumtes sperren oder melden
 *
 * Regeln:
 *
 * - Überprüft werden wirksame Zuweisungen ohne Enddatum. Bestätigt ist, was seit dem 1. Juni bestätigt, genehmigt,
 *   erfasst oder kontrolliert entsperrt wurde.
 * - Ab 1. Juni meldet jeder Lauf je Organisation, wie viele Zuweisungen offen sind ({@see AssignmentReviewsDue}).
 * - 30 Tage nach Schuljahresbeginn wird eine nicht bestätigte Zuweisung gesperrt, nicht gelöscht; sie lässt sich mit
 *   Assignments::resume() kontrolliert entsperren (E28).
 * - Nicht gesperrt, sondern gemeldet werden der letzte wirksame Organisations-Admin und die letzte genehmigende
 *   Stelle ({@see AssignmentReviewOverdue}, Sicherheitsprotokoll); nach 30 weiteren Tagen folgt eine zweite Meldung,
 *   und das Schulpräsidium entscheidet. Die Zuweisung bleibt bis dahin wirksam (E37, E48).
 * - Sperre und Meldung sind Schritte des Systems und stehen im Sicherheitsprotokoll: nur die Zuweisungs-ID.
 *
 * Nur im lokalen Betrieb; mit Ident führt Ident die Überprüfung.
 *
 * @experimental
 */
final class AssignmentReview
{
    private const TABLE = 'access_assignments';

    /** Der laufende Durchgang mit seinen Fristen, in der Zeitzone der Anwendung. */
    public static function cycle(?DateTimeImmutable $now = null): ReviewCycle
    {
        $zone = config('app.timezone');
        try {
            $zone = new DateTimeZone(is_string($zone) && $zone !== '' ? $zone : 'UTC');
        } catch (Throwable) {
            $zone = new DateTimeZone('UTC');
        }

        return ReviewCycle::at($now ?? CarbonImmutable::now('UTC'), $zone);
    }

    /**
     * Zuweisungen der Organisation, die in diesem Durchgang noch zu bestätigen sind. Wer die Liste sehen darf,
     * prüft das Modul (`access.reviews.manage`).
     *
     * @return list<string> IDs der Zuweisungen
     */
    public static function due(string $organizationId, ?DateTimeImmutable $now = null): array
    {
        self::assertLocal();
        $cycle = self::cycle($now);
        $ids = [];
        foreach (self::open()->where('organization_id', strtolower($organizationId))->orderBy('id')->get() as $row) {
            if (! self::confirmed($cycle, $row)) {
                $ids[] = (string) $row->id;
            }
        }

        return $ids;
    }

    /**
     * Ein Lauf über alle Organisationen: erinnern, Versäumtes sperren, Geschütztes melden.
     *
     * @return array{due: int, suspended: int, reported: int}
     */
    public static function run(?DateTimeImmutable $now = null): array
    {
        self::assertLocal();
        if (! SecurityLog::installed()) {
            throw new LogicException('Überprüfung: Das Sicherheitsprotokoll ist nicht eingerichtet; ohne Protokoll sperrt der Baustein nichts (E33).');
        }
        $now ??= CarbonImmutable::now('UTC');
        $cycle = self::cycle($now);
        $stage = $cycle->stage($now);
        $result = ['due' => 0, 'suspended' => 0, 'reported' => 0];
        $open = [];
        $events = [];
        foreach (self::open()->orderBy('organization_id')->orderBy('id')->pluck('id') as $id) {
            DB::transaction(function () use ($id, $now, $cycle, $stage, &$result, &$open, &$events): void {
                $row = self::open()->where('id', $id)->lockForUpdate()->first();
                if ($row === null || self::confirmed($cycle, $row)) {
                    return;
                }
                $organizationId = (string) $row->organization_id;
                if ($stage === ReviewCycle::DUE) {
                    $open[$organizationId] = ($open[$organizationId] ?? 0) + 1;
                    $result['due']++;

                    return;
                }
                if (self::isProtected($row)) {
                    $limit = $stage === ReviewCycle::ESCALATED ? $cycle->graceEnd : $cycle->deadline;
                    $reported = $row->review_reported_at !== null ? self::read((string) $row->review_reported_at) : null;
                    if ($reported === null || $reported < $limit) {
                        DB::table(self::TABLE)->where('id', $row->id)->update(['review_reported_at' => $now]);
                        self::log($stage === ReviewCycle::ESCALATED ? 'access.assignment.review_escalated' : 'access.assignment.review_overdue', $organizationId, (string) $row->id);
                        $events[] = new AssignmentReviewOverdue($organizationId, (string) $row->id, $stage === ReviewCycle::ESCALATED);
                        $result['reported']++;
                    }

                    return;
                }
                AccessState::record($organizationId, AccessState::ASSIGNMENT, 'locked', (string) $row->id);
                DB::table(self::TABLE)->where('id', $row->id)->update([
                    'state' => Assignments::SUSPENDED, 'updated_at' => $now, 'updated_by_id' => 'system', 'lock_version' => (int) $row->lock_version + 1,
                ]);
                self::log('access.assignment.review_suspended', $organizationId, (string) $row->id);
                $result['suspended']++;
            });
        }
        foreach ($open as $organizationId => $count) {
            AssignmentReviewsDue::dispatch((string) $organizationId, $count, $cycle->deadline);
        }
        foreach ($events as $event) {
            event($event);
        }

        return $result;
    }

    /** Wirksame Zuweisungen ohne Enddatum an Personen. */
    private static function open(): Builder
    {
        return DB::table(self::TABLE)->whereNull('dormant_at')->where('state', Assignments::ACTIVE)->whereNull('valid_until')->whereNotNull('function_role');
    }

    private static function confirmed(ReviewCycle $cycle, stdClass $row): bool
    {
        return $cycle->confirmed(...array_map(
            fn (mixed $time): ?DateTimeImmutable => $time !== null ? self::read((string) $time) : null,
            [$row->reviewed_at, $row->decided_at, $row->created_at],
        ));
    }

    /** Letzter wirksamer Organisations-Admin oder letzte genehmigende Stelle der Organisation (E37, E26)? */
    private static function isProtected(stdClass $row): bool
    {
        $role = (string) $row->function_role;
        $organizationId = (string) $row->organization_id;

        return ($role === Assignments::ORG_ADMIN && Assignments::others($organizationId, (string) $row->id, [Assignments::ORG_ADMIN]) === 0)
            || (in_array($role, ReviewCycle::APPROVING_ROLES, true) && Assignments::others($organizationId, (string) $row->id, ReviewCycle::APPROVING_ROLES) === 0);
    }

    private static function log(string $action, string $organizationId, string $id): void
    {
        if (SecurityLog::installed()) {
            SecurityLog::record($action, $organizationId, ['assignment_id' => $id], null, Actor::system());
        }
    }

    private static function read(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable(substr($time, 0, 19), new DateTimeZone('UTC'));
    }

    private static function assertLocal(): void
    {
        if (! AccessState::enabled() || ! AccessState::local()) {
            throw new LogicException('Überprüfung: nur im lokalen Betrieb mit eingeschaltetem Sperrstand; sonst führt Ident die Überprüfung.');
        }
    }
}
