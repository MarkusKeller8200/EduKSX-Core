<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\AssignmentReview;
use EduKSX\Core\Access\AssignmentReviewOverdue;
use EduKSX\Core\Access\AssignmentReviewsDue;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Überprüfung zum Schuljahreswechsel (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang»; R9, E28, E37, E48; Etappe 2b,
 * #156). Jeder Test nennt die Regel, die er belegt (R35). Nur erfundene Referenzen.
 */
final class AssignmentReviewTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-assignments');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $app['config']->set('app.timezone', 'UTC');
    }

    private string $first;

    private string $second;

    private string $principal;

    private string $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        // Ausgangslage im Dezember 2026: zwei Organisations-Admins, eine Schulleitung ohne Enddatum, eine Klassenlehrperson bis 31. Juli
        self::at('2026-12-18T08:00:00Z');
        $this->first = Assignments::installFirstAdmin(self::ORG, 'konto-1');
        $this->second = self::role('konto-2', 'org_admin');
        $this->principal = Assignments::request(self::assignment(), 'konto-1');
        $this->teacher = Assignments::request(self::assignment(['subject' => 'konto-18', 'functionRole' => 'pedagogy.class_teacher',
            'scopes' => ['class' => 'class-3a'], 'validUntil' => new DateTimeImmutable('2027-08-01T00:00:00Z')]), 'konto-1');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private static function at(string $time): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($time));
    }

    /** @param  array<string, mixed>  $override */
    private static function assignment(array $override = []): Assignment
    {
        $values = [...[
            'actor' => 'person', 'subject' => 'konto-17', 'organizationId' => self::ORG, 'functionRole' => 'pedagogy.principal',
            'moduleRoles' => [], 'scopes' => ['site' => 'site-nord'], 'validFrom' => new DateTimeImmutable('2026-08-17T00:00:00Z'),
            'validUntil' => null, 'basis' => null, 'substituteFor' => null, 'delegatedFrom' => null,
        ], ...$override];

        return new Assignment(...$values);
    }

    private static function role(string $subject, string $role, string $grantor = 'konto-1'): string
    {
        return Assignments::request(self::assignment(['subject' => $subject, 'functionRole' => $role, 'scopes' => ['organization' => self::ORG]]), $grantor);
    }

    /** @return list<string> */
    private static function refused(callable $step): array
    {
        try {
            // eigene Teiltransaktion: eine Ablehnung bricht unter PostgreSQL die Testtransaktion nicht ab
            DB::transaction($step);
        } catch (AssignmentRefused $e) {
            return $e->problems;
        }

        return [];
    }

    /** R9: Überprüft werden nur Zuweisungen ohne Enddatum; vor dem 1. Juni ist nichts offen, was im laufenden Schuljahr erfasst wurde. */
    public function test_only_open_ended_assignments_are_due(): void
    {
        self::at('2027-05-31T12:00:00Z');
        $this->assertSame([], AssignmentReview::due(self::ORG));
        $this->assertSame(['due' => 0, 'suspended' => 0, 'reported' => 0], AssignmentReview::run());

        self::at('2027-06-01T00:00:00Z');
        $due = AssignmentReview::due(self::ORG);
        sort($due);
        $expected = [$this->first, $this->second, $this->principal];
        sort($expected);
        $this->assertSame($expected, $due);   // die befristete Klassenlehrperson gehört nicht dazu
    }

    /** E28: Ab 1. Juni erinnert jeder Lauf je Organisation mit Anzahl und Frist; gesperrt wird noch nichts. */
    public function test_reminder_from_the_first_of_june(): void
    {
        Event::fake([AssignmentReviewsDue::class]);
        self::at('2027-06-15T08:00:00Z');

        $this->assertSame(['due' => 3, 'suspended' => 0, 'reported' => 0], AssignmentReview::run());

        Event::assertDispatched(AssignmentReviewsDue::class, fn (AssignmentReviewsDue $event): bool => $event->organizationId === self::ORG
            && $event->count === 3 && $event->deadline == new DateTimeImmutable('2027-08-31T00:00:00Z'));
        $this->assertSame(Assignments::ACTIVE, Assignments::state($this->principal));
    }

    /** R9, R32: Bestätigen braucht `access.reviews.manage` und nie die begünstigte Person; bestätigt ist nicht mehr offen. */
    public function test_review_confirms_an_assignment(): void
    {
        self::at('2027-06-15T08:00:00Z');

        $this->assertNotSame([], self::refused(fn () => Assignments::review($this->principal, 'konto-17')));   // eigene Zuweisung
        $this->assertNotSame([], self::refused(fn () => Assignments::review($this->principal, 'konto-18')));   // ohne Recht
        $this->assertNotSame([], self::refused(fn () => Assignments::review($this->first, 'konto-1')));        // eigene Zuweisung
        Assignments::review($this->principal, 'konto-1');
        Assignments::review($this->first, 'konto-2');

        $this->assertSame([$this->second], AssignmentReview::due(self::ORG));
        $this->assertSame(2, DB::table('security_events')->where('action', 'access.assignment.reviewed')->count());
    }

    /** E28: 30 Tage nach Schuljahresbeginn wird eine nicht bestätigte Zuweisung gesperrt, nicht gelöscht; Bestätigtes bleibt. */
    public function test_missed_review_suspends(): void
    {
        self::at('2027-06-15T08:00:00Z');
        Assignments::review($this->first, 'konto-2');
        Assignments::review($this->second, 'konto-1');

        self::at('2027-08-30T23:59:59Z');
        $this->assertSame(['due' => 1, 'suspended' => 0, 'reported' => 0], AssignmentReview::run());
        self::at('2027-08-31T00:00:00Z');
        $this->assertSame(['due' => 0, 'suspended' => 1, 'reported' => 0], AssignmentReview::run());

        $this->assertSame(Assignments::SUSPENDED, Assignments::state($this->principal));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ASSIGNMENT, $this->principal));
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-17'));
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-1'));
        $event = DB::table('security_events')->where('action', 'access.assignment.review_suspended')->first();
        $this->assertNotNull($event);
        $this->assertSame('system', $event->actor_type);
        $this->assertSame(['due' => 0, 'suspended' => 0, 'reported' => 0], AssignmentReview::run());   // zweiter Lauf ändert nichts
    }

    /** E28, F28: Kontrolliert entsperrt gilt als überprüft; der nächste Lauf sperrt die Zuweisung nicht erneut. */
    public function test_resumed_assignment_counts_as_reviewed(): void
    {
        self::at('2027-06-15T08:00:00Z');
        Assignments::review($this->first, 'konto-2');
        Assignments::review($this->second, 'konto-1');
        self::at('2027-09-05T08:00:00Z');
        AssignmentReview::run();

        $this->assertNotSame([], self::refused(fn () => Assignments::resume($this->principal, 'konto-17')));
        Assignments::resume($this->principal, 'konto-1');
        $this->assertSame(['due' => 0, 'suspended' => 0, 'reported' => 0], AssignmentReview::run());
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-17'));
    }

    /** E37, E48: Der letzte Organisations-Admin wird nicht gesperrt, sondern gemeldet, je Stufe einmal; er bleibt wirksam. */
    public function test_last_admin_is_reported_not_suspended(): void
    {
        Event::fake([AssignmentReviewOverdue::class]);
        self::at('2027-08-31T00:00:00Z');

        // beide Admins unbestätigt: einer wird gesperrt, der letzte bleibt und wird gemeldet
        $this->assertSame(['due' => 0, 'suspended' => 2, 'reported' => 1], AssignmentReview::run());
        $states = [Assignments::state($this->first), Assignments::state($this->second)];
        sort($states);
        $this->assertSame([Assignments::ACTIVE, Assignments::SUSPENDED], $states);
        Event::assertDispatched(AssignmentReviewOverdue::class, fn (AssignmentReviewOverdue $event): bool => $event->organizationId === self::ORG && ! $event->escalated);
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.assignment.review_overdue')->count());

        self::at('2027-09-10T08:00:00Z');
        $this->assertSame(['due' => 0, 'suspended' => 0, 'reported' => 0], AssignmentReview::run());   // keine zweite Meldung derselben Stufe

        self::at('2027-09-30T00:00:00Z');
        $this->assertSame(['due' => 0, 'suspended' => 0, 'reported' => 1], AssignmentReview::run());   // 30 weitere Tage vorbei
        Event::assertDispatched(AssignmentReviewOverdue::class, fn (AssignmentReviewOverdue $event): bool => $event->escalated);
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.assignment.review_escalated')->count());
        self::at('2027-10-15T08:00:00Z');
        $this->assertSame(['due' => 0, 'suspended' => 0, 'reported' => 0], AssignmentReview::run());
        $this->assertContains(Assignments::ACTIVE, [Assignments::state($this->first), Assignments::state($this->second)]);   // bleibt wirksam bis zum Entscheid
    }

    /** E48: Im lokalen Betrieb entscheidet das Schulpräsidium: Es bestätigt den letzten Organisations-Admin, andere Zuweisungen nicht. */
    public function test_president_confirms_the_last_admin(): void
    {
        $president = self::role('konto-53', 'board.president');
        self::at('2027-06-15T08:00:00Z');
        Assignments::review($president, 'konto-1');
        self::at('2027-08-31T00:00:00Z');
        AssignmentReview::run();
        $last = Assignments::state($this->first) === Assignments::ACTIVE ? $this->first : $this->second;

        $this->assertNotSame([], self::refused(fn () => Assignments::review($this->principal, 'konto-53')));
        Assignments::review($last, 'konto-53');

        self::at('2027-09-30T00:00:00Z');
        $this->assertSame(['due' => 0, 'suspended' => 0, 'reported' => 0], AssignmentReview::run());
    }

    /** E26, E48: Auch die letzte genehmigende Stelle bleibt wirksam und wird gemeldet. */
    public function test_last_approver_is_reported_not_suspended(): void
    {
        $president = self::role('konto-53', 'board.president');
        Assignments::suspend($this->second, 'konto-1');
        Assignments::suspend($this->first, 'konto-1');
        self::at('2027-08-31T00:00:00Z');

        $result = AssignmentReview::run();

        $this->assertSame(1, $result['reported']);
        $this->assertSame(Assignments::ACTIVE, Assignments::state($president));
        $this->assertSame(Assignments::SUSPENDED, Assignments::state($this->principal));
    }

    /** Der Befehl läuft täglich über den Zeitplan und meldet, was er getan hat. */
    public function test_command_runs_the_review(): void
    {
        self::at('2027-06-15T08:00:00Z');

        $this->artisan('eduksx:zuweisungen-pruefen')->expectsOutputToContain('Offen: 3')->assertSuccessful();
    }

    /** R9, F125: Eine früh erfasste Zuweisung gehört erst ab ihrem Beginn zur Überprüfung und wird vorher nicht gesperrt. */
    public function test_future_assignment_is_not_reviewed_before_it_begins(): void
    {
        self::at('2027-03-01T08:00:00Z');
        $future = Assignments::request(self::assignment(['subject' => 'konto-30', 'validFrom' => new DateTimeImmutable('2027-10-01T00:00:00Z')]), 'konto-1');

        self::at('2027-06-15T08:00:00Z');
        $this->assertNotContains($future, AssignmentReview::due(self::ORG));
        $this->assertSame(3, AssignmentReview::run()['due']);

        self::at('2027-09-05T08:00:00Z');
        AssignmentReview::run();
        $this->assertSame(Assignments::ACTIVE, Assignments::state($future));

        // ab Beginn ist sie im selben Durchgang zu bestätigen, mit 30 Tagen Frist
        Event::fake([AssignmentReviewsDue::class]);
        self::at('2027-10-01T00:00:00Z');
        $this->assertContains($future, AssignmentReview::due(self::ORG));
        $this->assertSame(1, AssignmentReview::run()['due']);
        Event::assertDispatched(AssignmentReviewsDue::class, fn (AssignmentReviewsDue $event): bool => $event->count === 1
            && $event->deadline == new DateTimeImmutable('2027-10-31T00:00:00Z'));
        self::at('2027-10-30T23:59:59Z');
        $this->assertSame(0, AssignmentReview::run()['suspended']);
        $this->assertSame(Assignments::ACTIVE, Assignments::state($future));

        self::at('2027-10-31T00:00:00Z');
        $this->assertSame(1, AssignmentReview::run()['suspended']);
        $this->assertSame(Assignments::SUSPENDED, Assignments::state($future));
    }
}
