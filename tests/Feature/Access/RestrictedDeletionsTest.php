<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\DeletionGraceStarted;
use EduKSX\Core\Access\DeletionWait;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\ProcessingRestrictionRefused;
use EduKSX\Core\Access\ProcessingRestrictionReviewDue;
use EduKSX\Core\Access\ProcessingRestrictions;
use EduKSX\Core\Access\RestrictedDeletions;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;

/**
 * Löschung wartet bei eingeschränkter Bearbeitung (EduKSX-Architektur DB-Standard B13 EB6 a–g, DB-E38; #523).
 */
final class RestrictedDeletionsTest extends TestCase
{
    use ApprovesSecondPerson;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const RECORD = '0193a1b2-0000-7000-8000-0000000000e1';

    private const SCOPES = ['class' => ['class-3a']];

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'access-state', 'access-assignments', 'processing-restrictions'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $ability = ['inheritable' => false, 'delegable' => false, 'protection' => 'normal', 'category' => 'functional', 'actors' => ['person'], 'sensitive' => false,
            'approval' => false, 'step_up' => false, 'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'class'], 'label' => 'Lernende'];
        $app['config']->set('eduksx.access', [
            'schema' => 2, 'mode' => 'organization',
            'abilities' => ['pupils.read' => $ability, 'pupils.restrict_processing' => ['protection' => 'privileged', 'step_up' => true] + $ability],
            'roles' => ['restrictor' => ['pupils.restrict_processing', 'pupils.read']],
            'function_roles' => ['governance.subject_access' => ['restrictor']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::on('2027-01-04');
        AccessAudit::using(function (array $entry): void {});
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        self::role('konto-30', 'board.president');
        foreach (['konto-10', 'konto-11'] as $account) {
            self::role($account, 'administration.clerk');
            self::role($account, 'governance.subject_access');
        }
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private static function role(string $subject, string $role): void
    {
        self::approved(Assignments::request(new Assignment(Assignment::PERSON, $subject, self::ORG, $role, [], ['organization' => self::ORG], new DateTimeImmutable('2026-12-20T00:00:00Z')), 'konto-1'), $role, 'konto-30');
    }

    private static function on(string $day): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($day.'T08:00:00Z'));
    }

    private static function claim(string $subject = 'konto-10'): RoleClaim
    {
        return LocalClaim::forAccount(self::ORG, $subject, CarbonImmutable::now()->getTimestamp() - 60);
    }

    private static function restrict(string $case = 'DS-2027-1', string $review = '2027-03-01'): string
    {
        return ProcessingRestrictions::restrict(self::claim(), 'pupils', self::RECORD, self::SCOPES, $case, $review);
    }

    private static function lift(string $id): void
    {
        ProcessingRestrictions::requestLift(self::claim(), $id, self::SCOPES);
        ProcessingRestrictions::confirmLift(self::claim('konto-11'), $id, self::SCOPES);
    }

    private static function check(string $due, string $record = self::RECORD): DeletionWait
    {
        return RestrictedDeletions::check(self::ORG, 'pupils', $record, $due);
    }

    /** Zwischen Nachfrage und Löschen entsteht keine Einschränkung: Beide Seiten nehmen dieselbe Sperre je Datensatz. */
    public function test_check_locks_the_record_until_the_deletion(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            DB::enableQueryLog();
            self::check('2027-01-01');
            $this->assertStringNotContainsString('advisory', (string) json_encode(DB::getQueryLog()));

            return;
        }
        $held = fn (): int => (int) DB::selectOne("SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()")->n;
        $before = $held();
        self::check('2027-01-01');
        $this->assertSame($before + 1, $held());
        self::restrict();
        $this->assertSame($before + 1, $held(), 'dieselbe Sperre');
    }

    private function assertRefused(string $needle, callable $step): void
    {
        try {
            $step();
            $this->fail('Der Schritt hätte abgewiesen werden müssen.');
        } catch (ProcessingRestrictionRefused $e) {
            $this->assertStringContainsString($needle, implode(' ', $e->problems));
        }
    }

    private static function logged(string $action): int
    {
        return DB::table('security_events')->where('action', 'access.processing.'.$action)->where('result', 'ok')->count();
    }

    public function test_without_restriction_nothing_changes(): void
    {
        $this->assertEquals(new DeletionWait(false), self::check('2027-01-01'));
        self::restrict();
        $this->assertFalse(self::check('2027-01-01', '0193a1b2-0000-7000-8000-0000000000e9')->waits, 'anderer Datensatz');
        $this->assertFalse(RestrictedDeletions::check('0193a1b2-0000-7000-8000-00000000a002', 'pupils', self::RECORD, '2027-01-01')->waits, 'andere Organisation');
    }

    /** EB6 a, b, c: Während der Einschränkung wird nicht gelöscht; danach läuft einmal die Nachfrist. */
    public function test_deletion_waits_then_grace_runs_once(): void
    {
        Event::fake([DeletionGraceStarted::class]);
        $id = self::restrict();
        self::on('2027-02-01');
        $this->assertEquals(new DeletionWait(true, DeletionWait::RESTRICTED), self::check('2027-01-20'));
        self::check('2027-01-20');
        $this->assertSame(1, self::logged('deletion_waiting'), 'der Ablauf der Frist steht einmal im Protokoll');

        self::lift($id);
        $this->assertSame(1, self::logged('grace_started'));
        Event::assertDispatched(DeletionGraceStarted::class, fn (DeletionGraceStarted $e): bool => [$e->recordId, $e->deleteOn] === [self::RECORD, '2027-03-04']);
        $this->assertEquals(new DeletionWait(true, DeletionWait::GRACE, '2027-03-04'), self::check('2027-01-20'));
        self::on('2027-03-03');
        $this->assertTrue(self::check('2027-01-20')->waits);
        self::on('2027-03-04');
        $this->assertFalse(self::check('2027-01-20')->waits, 'der nächste Lauf löscht');

        ProcessingRestrictions::forgetRecord(self::ORG, 'pupils', self::RECORD);
        $this->assertSame(0, DB::table(RestrictedDeletions::TABLE)->count());
        $this->assertStringNotContainsString(self::RECORD, (string) json_encode(DB::table('security_events')->where('action', 'like', 'access.processing.%')->get()), 'kein Eintrag nennt den gelöschten Datensatz');
    }

    /** Das Modul fragt erst nach dem Aufheben: Massgebend ist, ob die Frist an jenem Tag abgelaufen war. */
    public function test_grace_depends_on_the_day_of_lifting(): void
    {
        self::lift(self::restrict());
        self::on('2027-01-10');
        $this->assertFalse(self::check('2027-01-08')->waits, 'Frist lief beim Aufheben noch und endet unverändert');
        $this->assertSame(0, self::logged('grace_started'));
        $this->assertSame('2027-02-04', self::check('2027-01-04')->deleteOn, 'Frist war beim Aufheben abgelaufen');
        $this->assertSame(1, self::logged('grace_started'));
    }

    /** EB6 c: Erneute Einschränkung nach Fristablauf mit neuer Geschäftsnummer; der Rest der Nachfrist ruht und läuft danach ab. */
    public function test_grace_rests_during_a_new_restriction_and_never_restarts(): void
    {
        $id = self::restrict();
        self::check('2027-01-02');
        self::lift($id);   // Nachfrist bis 03.02.
        self::on('2027-01-24');   // noch 10 Tage
        $this->assertRefused('neue Geschäftsnummer', fn () => self::restrict('ds-2027-1'));
        $this->assertRefused('höchstens 90 Tage', fn () => self::restrict('DS-2027-2', '2027-06-30'));
        $id = self::restrict('DS-2027-2');
        self::on('2027-02-20');
        $this->assertSame(DeletionWait::RESTRICTED, self::check('2027-01-02')->reason);
        self::lift($id);
        $this->assertSame('2027-03-03', self::check('2027-01-02')->deleteOn, 'nur der Rest von 10 Tagen');

        self::on('2027-03-10');   // Nachfrist verbraucht, das Modul hat noch nicht gelöscht
        $this->assertRefused('neue Geschäftsnummer', fn () => self::restrict('DS-2027-1', '2027-05-01'));
        self::lift(self::restrict('DS-2027-3', '2027-05-01'));
        $this->assertFalse(self::check('2027-01-02')->waits, 'keine zweite Nachfrist');
    }

    /** EB6 d: Verlängern mit Grund aus der Liste; die Meldung nennt Geschäftsnummer und Fälligkeit. */
    public function test_review_needs_a_reason_and_the_report_names_the_case(): void
    {
        Event::fake([ProcessingRestrictionReviewDue::class]);
        $id = self::restrict();
        $this->assertRefused('Grund aus der Liste', fn () => ProcessingRestrictions::review(self::claim(), $id, self::SCOPES, '2027-09-01', 'Gespräch mit Lea Muster'));
        $this->assertStringNotContainsString('Muster', (string) json_encode(DB::table('security_events')->get()));
        $this->assertTrue(ProcessingRestrictions::review(self::claim(), $id, self::SCOPES, '2027-09-01', 'dispute_open'), 'vor Fristablauf ohne zweite Person');
        self::on('2027-09-01');
        ProcessingRestrictions::reviewsDue();
        Event::assertDispatched(ProcessingRestrictionReviewDue::class, fn (ProcessingRestrictionReviewDue $e): bool => [$e->caseRef, $e->reviewOn, $e->onlyRestricted] === ['DS-2027-1', '2027-09-01', false]);
    }

    /** EB6 e: Nach Fristablauf höchstens 90 Tage, und eine zweite Person bestätigt jede Verlängerung. */
    public function test_after_the_deadline_a_second_person_confirms_the_extension(): void
    {
        $id = self::restrict('DS-2027-1', '2027-12-31');
        self::check('2027-01-03');
        $this->assertSame('2027-04-04', substr((string) DB::table(ProcessingRestrictions::TABLE)->value('review_on'), 0, 10), 'nächste Überprüfung höchstens 90 Tage voraus');
        $this->assertRefused('höchstens 90 Tage', fn () => ProcessingRestrictions::review(self::claim(), $id, self::SCOPES, '2027-04-05', 'dispute_open'));
        $this->assertRefused('keine Verlängerung', fn () => ProcessingRestrictions::confirmReview(self::claim('konto-11'), $id, self::SCOPES));

        $this->assertFalse(ProcessingRestrictions::review(self::claim(), $id, self::SCOPES, '2027-03-15', 'proceedings_pending'));
        $this->assertSame(['case_ref' => 'DS-2027-1', 'review_on' => '2027-04-04', 'only_restricted' => true, 'latest_review_on' => '2027-04-04', 'extension' => ['review_on' => '2027-03-15', 'reason' => 'proceedings_pending', 'own' => false]],
            ProcessingRestrictions::reviewState(self::claim('konto-11'), $id, self::SCOPES));
        $this->assertRefused('zweite Person', fn () => ProcessingRestrictions::confirmReview(self::claim(), $id, self::SCOPES));
        ProcessingRestrictions::confirmReview(self::claim('konto-11'), $id, self::SCOPES);
        $this->assertSame('2027-03-15', ProcessingRestrictions::reviewState(self::claim(), $id, self::SCOPES)['review_on']);

        ProcessingRestrictions::review(self::claim(), $id, self::SCOPES, '2027-03-20', 'dispute_open');
        ProcessingRestrictions::rejectReview(self::claim('konto-11'), $id, self::SCOPES);
        ProcessingRestrictions::review(self::claim(), $id, self::SCOPES, '2027-03-20', 'dispute_open');
        self::on('2027-02-05');
        $this->assertSame(1, ProcessingRestrictions::expire());
        ProcessingRestrictions::review(self::claim(), $id, self::SCOPES, '2027-03-20', 'dispute_open');
        $this->assertSame(2, ProcessingRestrictions::forget('konto-10'), 'Antrag und setzende Person');
        $this->assertNull(ProcessingRestrictions::reviewState(self::claim('konto-11'), $id, self::SCOPES)['extension']);
        $this->assertSame([4, 1, 1, 2], array_map(self::logged(...), ['extension_requested', 'extension_confirmed', 'extension_rejected', 'extension_expired']));
    }

    /** EB6 f: Verlangt die Person die Löschung, wird zuerst aufgehoben; die Nachfrist entfällt. */
    public function test_person_demands_deletion(): void
    {
        $this->assertRefused('keine Nachfrist', fn () => ProcessingRestrictions::waiveGrace(self::claim(), 'pupils', self::RECORD, self::SCOPES));
        $id = self::restrict();
        self::check('2027-01-02');
        $this->assertRefused('Zuerst', fn () => ProcessingRestrictions::waiveGrace(self::claim(), 'pupils', self::RECORD, self::SCOPES));
        self::lift($id);
        $this->assertTrue(self::check('2027-01-02')->waits);
        ProcessingRestrictions::waiveGrace(self::claim(), 'pupils', self::RECORD, self::SCOPES);
        $this->assertFalse(self::check('2027-01-02')->waits);
    }

    public function test_daily_run_removes_what_is_no_longer_needed(): void
    {
        self::lift(self::restrict());
        self::on('2027-02-04');
        ProcessingRestrictions::expire();
        $this->assertSame(1, DB::table(RestrictedDeletions::TABLE)->count());
        self::on('2027-02-05');
        ProcessingRestrictions::expire();
        $this->assertSame(0, DB::table(RestrictedDeletions::TABLE)->count());
    }

    public function test_wrong_input_or_missing_table_never_allows_deletion(): void
    {
        foreach ([['2027-02-30', self::RECORD], ['2027-01-06', self::RECORD], ['gestern', self::RECORD], ['2027-01-01', 'Lea Muster']] as [$due, $record]) {
            try {
                self::check($due, $record);
                $this->fail("{$due} {$record}");
            } catch (InvalidArgumentException) {
                $this->assertSame(0, DB::table(RestrictedDeletions::TABLE)->count());
            }
        }
        Schema::drop(RestrictedDeletions::TABLE);
        $this->expectException(LogicException::class);
        self::check('2027-01-01');
    }
}
