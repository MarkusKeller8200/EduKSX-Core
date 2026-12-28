<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\EmergencyGrantChanged;
use EduKSX\Core\Access\EmergencyGrants;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\PlatformClaim;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Notfallzugriff des Plattformbetriebs im neuen Rollenmodell mit Meldung und Sichtung (docs/KONZEPT-ROLLEN.md R8, E42,
 * E79, F90; #316; Auflagen Q1–Q14 der Datenschutzprüfung). Jeder Test nennt die Regel, die er belegt (R35). Nur
 * erfundene Referenzen.
 */
final class EmergencyGrantsTest extends TestCase
{
    use ApprovesSecondPerson;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000a002';

    private const PUPIL = '0193a1b2-0000-7000-8000-00000000c001';

    private const REF = 'INC-2026-118';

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
        $app['config']->set('eduksx.access', self::manifest());
        $app['config']->set('eduksx.access_platform.operator_role', 'platform_admin');
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));   // Freitag
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        Event::fake([EmergencyGrantChanged::class]);
        PlatformAssignments::installOperator('betrieb-1', 'GS-2026-17');
        PlatformAssignments::installOperator('betrieb-2', 'GS-2026-17');
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        self::role('konto-2', 'org_admin');   // genehmigt die Rollen der Kontrolle (HI4)
        self::role('konto-9', 'governance.security_officer');
        self::role('konto-10', 'governance.data_protection_officer');
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function ability(string $label, array $override = []): array
    {
        return [...[
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'class'],
            'label' => $label, 'context' => 'organization',
        ], ...$override];
    }

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        return [
            'schema' => 2,
            'mode' => 'hybrid',
            'abilities' => [
                'pupils.read' => self::ability('Lernende lesen'),
                'pupils.read_protected' => self::ability('Lernende: Felder mit erhöhtem Schutz lesen', ['inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'elevated' => true]),
                'pupils.support' => self::ability('Lernende: Förderplanung lesen', ['inheritable' => false, 'delegable' => false, 'sensitive' => true, 'approval' => true]),
                'pupils.export_protected' => self::ability('Lernende: Felder mit erhöhtem Schutz exportieren', ['export' => true, 'inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'elevated' => true, 'step_up' => true]),
                'pupils.download_protected' => self::ability('Lernende: Felder mit erhöhtem Schutz herunterladen', ['export' => true, 'inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'elevated' => true, 'step_up' => true]),
                'platform.manage' => self::ability('Plattform verwalten', ['inheritable' => false, 'delegable' => false, 'expiry_required' => true, 'protection' => 'privileged',
                    'step_up' => true, 'scope_types' => [], 'context' => 'platform', 'category' => 'technical']),
            ],
            'roles' => ['reader' => ['pupils.read'], 'class_teacher' => ['pupils.read_protected', 'pupils.support'], 'editor' => ['pupils.export_protected', 'pupils.download_protected'],
                'platform_admin' => ['platform.manage']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'pedagogy.class_teacher' => ['class_teacher']],
        ];
    }

    private static function role(string $subject, string $role, string $organization = self::ORG): string
    {
        return self::approved(Assignments::request(new Assignment('person', $subject, $organization, $role, [], ['organization' => $organization],
            new DateTimeImmutable('2026-08-17T00:00:00Z')), 'konto-1'), $role, 'konto-2');
    }

    private static function claim(string $subject = 'betrieb-1', bool $factor = true): PlatformClaim
    {
        return LocalClaim::forPlatform($subject, $factor ? CarbonImmutable::now()->getTimestamp() - 30 : null);
    }

    /** @param  list<string>  $abilities */
    private static function start(array $abilities = ['pupils.support', 'pupils.read_protected'], int $minutes = 30, string $subject = 'betrieb-1', string $organization = self::ORG): string
    {
        return EmergencyGrants::start(self::claim($subject), $organization, $abilities, 'incident', self::REF, $minutes);
    }

    private static function use(string $ability, array $records = [self::PUPIL], string $organization = self::ORG, ?PlatformClaim $claim = null): AccessDecision
    {
        return AccessCheck::decideEmergency($claim ?? self::claim(), new AccessRequest($ability, $organization, records: $records));
    }

    /** @return list<string> */
    private static function refused(callable $step): array
    {
        try {
            $step();
        } catch (AssignmentRefused $e) {
            return $e->problems;
        }

        return [];
    }

    private static function logged(string $action, ?string $result = null): int
    {
        return DB::table(SecurityLog::table())->where('action', $action)->when($result !== null, fn ($q) => $q->where('result', $result))->count();
    }

    /** @return array<string, mixed> */
    private static function grant(string $id): array
    {
        return (array) DB::table(EmergencyGrants::TABLE)->where('id', $id)->first();
    }

    /** R8, R45, E79: Ohne Notfallzugriff hat ein Plattformkonto keinen Weg zu Rechten einer Organisation. */
    public function test_platform_account_has_no_path_without_emergency_grant(): void
    {
        $this->assertSame(AccessDecision::NO_PATH, self::use('pupils.support')->reason);
        $this->assertSame(AccessDecision::NO_PATH, self::use('pupils.read_protected')->reason);
        $this->assertSame(AccessDecision::ORGANIZATION, AccessCheck::decidePlatform(self::claim(), 'pupils.support')->reason);
        $this->assertSame(0, self::logged('access.emergency_used'));
    }

    /** E79, R7, Q4, Q5, Q6: Start nur mit Startrolle, frischem zweitem Faktor, 1–60 Minuten, Anlass, Referenz und begrenztem Umfang; jede Abweisung im Protokoll. */
    public function test_start_is_refused_without_role_factor_or_valid_input(): void
    {
        $cases = [
            'ohne Startrolle' => fn () => EmergencyGrants::start(LocalClaim::forPlatform('fremd', CarbonImmutable::now()->getTimestamp()), self::ORG, ['pupils.support'], 'incident', self::REF),
            'ohne zweiten Faktor' => fn () => EmergencyGrants::start(self::claim(factor: false), self::ORG, ['pupils.support'], 'incident', self::REF),
            'über 60 Minuten' => fn () => self::start(['pupils.support'], 61),
            'ohne Minuten' => fn () => self::start(['pupils.support'], 0),
            'Anlass frei' => fn () => EmergencyGrants::start(self::claim(), self::ORG, ['pupils.support'], 'anderes', self::REF),
            'Referenz mit Leerzeichen' => fn () => EmergencyGrants::start(self::claim(), self::ORG, ['pupils.support'], 'incident', 'Anna Muster'),
            'Recht ohne Schutz' => fn () => self::start(['pupils.read']),
            'Export' => fn () => self::start(['pupils.export_protected']),
            'Export mit anderem Namen' => fn () => self::start(['pupils.download_protected']),
            'Plattformrecht' => fn () => self::start(['platform.manage']),
            'unbekannt' => fn () => self::start(['pupils.gibt_es_nicht']),
            'leer' => fn () => self::start([]),
            'Organisation fehlt' => fn () => EmergencyGrants::start(self::claim(), 'keine-uuid', ['pupils.support'], 'incident', self::REF),
        ];
        foreach ($cases as $label => $step) {
            $this->assertNotSame([], self::refused($step), $label);
        }

        $this->assertSame(0, DB::table(EmergencyGrants::TABLE)->count());
        $this->assertSame(count($cases), self::logged('access.emergency_start_denied', 'denied'));
        $this->assertSame(0, DB::table(SecurityLog::table())->where('details', 'like', '%Anna%')->count(), 'kein Freitext im Protokoll');
        Event::assertNotDispatched(EmergencyGrantChanged::class);
    }

    /** E42, Q2, Q7, Q6, N3: Nur im Umfang, nur in der Organisation, mit Referenzen; jede Nutzung steht im Protokoll. */
    public function test_running_grant_allows_only_its_scope_and_logs_every_use(): void
    {
        $id = self::start();

        $this->assertTrue(self::use('pupils.support')->allowed);
        $this->assertTrue(self::use('pupils.read_protected')->allowed);
        $this->assertTrue(self::use('pupils.support')->allowed);
        $this->assertSame(3, self::logged('access.emergency_used', 'ok'), 'jede Nutzung, nicht nur die erste');

        $this->assertSame(AccessDecision::NO_PATH, self::use('pupils.export_protected')->reason, 'nicht im Umfang');
        $this->assertSame(AccessDecision::NO_PATH, self::use('pupils.read')->reason, 'nicht im Umfang');
        $this->assertSame(AccessDecision::NO_PATH, self::use('pupils.support', organization: self::OTHER)->reason, 'andere Organisation');
        $this->assertSame(AccessDecision::NO_PATH, self::use('pupils.support', claim: self::claim('betrieb-2'))->reason, 'anderes Konto');
        $this->assertSame(AccessDecision::RECORDS_MISSING, self::use('pupils.support', [])->reason, 'Referenzen auch bei sensitive (Q7)');
        $this->assertSame(AccessDecision::RECORDS_MISSING, self::use('pupils.read_protected', ['Anna Muster'])->reason);
        $this->assertSame(AccessDecision::STEP_UP, self::use('pupils.support', claim: self::claim(factor: false))->reason);

        $entry = DB::table(SecurityLog::table())->where('action', 'access.emergency_used')->orderBy('id')->first();
        $this->assertNotNull($entry);
        $this->assertSame([EmergencyGrants::TARGET, $id], [$entry->target_type, $entry->target_id]);
        $details = json_decode((string) $entry->details, true);
        $this->assertSame(['pupils.support', [self::PUPIL]], [$details['ability'] ?? null, $details['records'] ?? null]);
        $this->assertSame(0, DB::table(SecurityLog::table())->where('details', 'like', '%'.self::REF.'%')->orWhere('reason', self::REF)->count(), 'Auftragsreferenz nur in der Tabelle (N7)');
        $this->assertSame(self::REF, self::grant($id)['reference']);
        $this->assertSame('emergency', SecurityRetention::category('access.emergency_used'), '5 Jahre (Q12)');
    }

    /** Q2, E68: Kann die Nutzung nicht protokolliert werden, wird verweigert. */
    public function test_use_is_denied_when_it_cannot_be_logged(): void
    {
        self::start();
        $table = SecurityLog::table();
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("create function eduksx_test_block() returns trigger as \$\$ begin if new.action = 'access.emergency_used' then raise exception 'blockiert'; end if; return new; end \$\$ language plpgsql");
            DB::statement("create trigger eduksx_test_block before insert on \"{$table}\" for each row execute function eduksx_test_block()");
        } else {
            DB::statement("create trigger eduksx_test_block before insert on \"{$table}\" when new.action = 'access.emergency_used' begin select raise(abort, 'blockiert'); end");
        }

        $this->assertSame(AccessDecision::AUDIT_UNAVAILABLE, self::use('pupils.support')->reason);
        $this->assertSame(0, self::logged('access.emergency_used'));
    }

    /** Q5: Je Konto und Organisation höchstens ein laufender Zugriff, keine Verlängerung; Neustart erst nach dem Ende. */
    public function test_one_running_grant_and_restart_only_after_end(): void
    {
        $first = self::start();
        $this->assertNotSame([], self::refused(fn () => self::start()));
        $this->assertSame(1, self::logged('access.emergency_start_denied'));

        EmergencyGrants::end(self::claim(), $first);
        $this->assertSame(AccessDecision::NO_PATH, self::use('pupils.support')->reason);
        $this->assertSame(['ended', '2026-12-25'], [self::grant($first)['end_kind'], substr((string) self::grant($first)['review_due_on'], 0, 10)]);
        $this->assertNotSame([], self::refused(fn () => EmergencyGrants::end(self::claim(), $first)), 'schon beendet');

        $second = self::start();
        $this->assertNotSame($first, $second);
        $this->assertNotSame([], self::refused(fn () => EmergencyGrants::end(self::claim('betrieb-2'), $second)), 'nur das eigene Konto');
    }

    /** E42, Q11: Ablauf nach höchstens 60 Minuten; Frist der Sichtung 5 Arbeitstage Mo–Fr ohne Feiertage; Meldung an die Empfängerrollen. */
    public function test_grant_expires_and_is_reported(): void
    {
        $id = self::start(['pupils.support'], 60);
        Event::assertDispatched(EmergencyGrantChanged::class, fn (EmergencyGrantChanged $e): bool => $e->kind === 'started' && $e->grantId === $id
            && $e->subject === 'betrieb-1' && $e->abilities === ['pupils.support'] && $e->recipients === EmergencyGrants::RECIPIENTS);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(59));
        $this->assertSame(0, EmergencyGrants::expire());
        $this->assertTrue(self::use('pupils.support')->allowed);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T09:00:30Z'));
        $this->assertSame(AccessDecision::NO_PATH, self::use('pupils.support')->reason, 'abgelaufen, auch vor dem Lauf');
        $this->assertSame(1, EmergencyGrants::expire());
        $row = self::grant($id);
        $this->assertSame(['expired', '2026-12-25'], [$row['end_kind'], substr((string) $row['review_due_on'], 0, 10)]);
        $this->assertSame(1, self::logged('access.emergency_expired'));
        Event::assertDispatched(EmergencyGrantChanged::class, fn (EmergencyGrantChanged $e): bool => $e->kind === 'expired' && $e->endedAt !== null);

        // Ende an einem Montagabend in Zürich: Frist bis Montag der Folgewoche
        $this->assertSame('2027-01-11', EmergencyGrants::reviewDue(new DateTimeImmutable('2027-01-04T22:30:00Z')));
        config()->set('eduksx.emergency.review_days', 10);
        $this->assertSame('2026-12-25', EmergencyGrants::reviewDue(new DateTimeImmutable('2026-12-18T09:00:00Z')), 'nie verlängern');
        config()->set('eduksx.emergency.review_days', 2);
        $this->assertSame('2026-12-22', EmergencyGrants::reviewDue(new DateTimeImmutable('2026-12-18T09:00:00Z')), 'verkürzen geht');
    }

    /** Q3: Sperre des Plattformkontos oder Verlust der Startrolle beendet den Zugriff sofort (Art «entzogen»). */
    public function test_block_or_lost_start_role_revokes_grant(): void
    {
        $first = self::start();
        AccessState::record(AccessState::PLATFORM, AccessState::ACCOUNT, 'locked', 'betrieb-1');
        $this->assertSame(1, EmergencyGrants::expire());
        $this->assertSame('revoked', self::grant($first)['end_kind']);
        Event::assertDispatched(EmergencyGrantChanged::class, fn (EmergencyGrantChanged $e): bool => $e->kind === 'revoked' && $e->grantId === $first);

        $second = self::start(subject: 'betrieb-2');
        config()->set('eduksx.emergency.start_roles', ['andere_rolle']);
        $this->assertSame(1, EmergencyGrants::expire(), 'Entzug der Startrolle wirkt schon im Minutenlauf');
        $this->assertSame('revoked', self::grant($second)['end_kind']);
        $this->assertSame(AccessDecision::NO_PATH, self::use('pupils.support', claim: self::claim('betrieb-2'))->reason);
        $this->assertSame(2, self::logged('access.emergency_revoked'));
    }

    /** Q5: Mehr als drei Starts je Konto und Organisation in 24 Stunden gehen an die Kontrollrollen. */
    public function test_frequent_starts_are_reported(): void
    {
        foreach (range(1, 4) as $round) {
            EmergencyGrants::end(self::claim(), self::start(minutes: 5));
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(10));
        }

        $this->assertSame(1, self::logged('access.emergency_frequent'));
        Event::assertDispatched(EmergencyGrantChanged::class, fn (EmergencyGrantChanged $e): bool => $e->kind === 'frequent' && $e->recipients === EmergencyGrants::CONTROL);
    }

    /** E42, E47, Q1, Q10: Sichtung nur mit access.emergency.review, nie durch das auslösende Konto, einmalig, festes Ergebnis. */
    public function test_review_rules(): void
    {
        $this->assertTrue(AccessAdministration::grants('governance.security_officer', AccessAdministration::EMERGENCY_REVIEW));
        $this->assertTrue(AccessAdministration::grants('governance.data_protection_officer', AccessAdministration::EMERGENCY_REVIEW));
        $this->assertFalse(AccessAdministration::grants('org_admin', AccessAdministration::EMERGENCY_REVIEW), 'Kontrolle getrennt von Vergabe (E47)');

        self::role('betrieb-1', 'governance.security_officer');   // auch mit Recht nie für den eigenen Zugriff
        $id = self::start();
        $this->assertNotSame([], self::refused(fn () => EmergencyGrants::review(self::ORG, $id, 'konto-9', EmergencyGrants::APPROPRIATE)), 'erst nach dem Ende');
        EmergencyGrants::end(self::claim(), $id);

        $this->assertNotSame([], self::refused(fn () => EmergencyGrants::review(self::ORG, $id, 'konto-1', EmergencyGrants::APPROPRIATE)), 'Organisations-Admin');
        $this->assertSame(1, self::logged('access.emergency_reviewed', 'denied'));
        $this->assertNotSame([], self::refused(fn () => EmergencyGrants::review(self::ORG, $id, 'betrieb-1', EmergencyGrants::APPROPRIATE)), 'eigener Zugriff');
        $this->assertNotSame([], self::refused(fn () => EmergencyGrants::review(self::ORG, $id, 'konto-9', 'passt schon')), 'kein Freitext');
        $this->assertNotSame([], self::refused(fn () => EmergencyGrants::review(self::OTHER, $id, 'konto-9', EmergencyGrants::APPROPRIATE)), 'andere Organisation');

        $overview = EmergencyGrants::overview(self::ORG, 'konto-10');
        $this->assertSame([$id, self::REF, false, null], [$overview[0]['id'], $overview[0]['reference'], $overview[0]['overdue'], $overview[0]['review_result']]);
        $this->assertSame(1, self::logged('access.emergency_viewed', 'ok'));

        EmergencyGrants::review(self::ORG, $id, 'konto-9', EmergencyGrants::NOT_APPROPRIATE);
        $this->assertSame(['not_appropriate', 'konto-9'], [self::grant($id)['review_result'], self::grant($id)['reviewed_by_id']]);
        $this->assertNotSame([], self::refused(fn () => EmergencyGrants::review(self::ORG, $id, 'konto-10', EmergencyGrants::APPROPRIATE)), 'einmalig');
        Event::assertDispatched(EmergencyGrantChanged::class, fn (EmergencyGrantChanged $e): bool => $e->kind === 'review_concern' && $e->recipients === [EmergencyGrants::PRESIDENT]
            && $e->result === EmergencyGrants::NOT_APPROPRIATE);
    }

    /** E42, Q10: Ausbleibende Sichtung geht einmal ans Präsidium; gesichtet werden kann auch danach. */
    public function test_overdue_review_is_escalated_once(): void
    {
        $id = self::start();
        EmergencyGrants::end(self::claim(), $id);

        $this->assertSame(0, EmergencyGrants::escalate(new DateTimeImmutable('2026-12-25T20:00:00Z')), 'am letzten Tag noch nicht');
        $this->assertSame(1, EmergencyGrants::escalate(new DateTimeImmutable('2026-12-28T06:00:00Z')));
        $this->assertSame(0, EmergencyGrants::escalate(new DateTimeImmutable('2026-12-29T06:00:00Z')));
        $this->assertSame(1, self::logged('access.emergency_review_overdue'));
        Event::assertDispatched(EmergencyGrantChanged::class, fn (EmergencyGrantChanged $e): bool => $e->kind === 'review_overdue' && $e->recipients === [EmergencyGrants::PRESIDENT]);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-30T08:00:00Z'));
        EmergencyGrants::review(self::ORG, $id, 'konto-10', EmergencyGrants::APPROPRIATE);
        $entry = DB::table(SecurityLog::table())->where('action', 'access.emergency_reviewed')->where('result', 'ok')->first();
        $this->assertNotNull($entry);
        $this->assertTrue(json_decode((string) $entry->details, true)['late']);
    }

    /** Q9: Sind weder ISV noch Datenschutz besetzt, geht die Meldung sofort auch ans Präsidium; fehlende Rollen stehen im Ereignis. */
    public function test_unstaffed_control_roles_report_to_president(): void
    {
        Assignments::installFirstAdmin(self::OTHER, 'konto-20');
        self::start(organization: self::OTHER);

        Event::assertDispatched(EmergencyGrantChanged::class, fn (EmergencyGrantChanged $e): bool => $e->organizationId === self::OTHER && $e->kind === 'started'
            && in_array(EmergencyGrants::PRESIDENT, $e->recipients, true)
            && $e->unstaffed === ['governance.security_officer', 'governance.data_protection_officer', EmergencyGrants::PRESIDENT]);
    }

    /** Q12: Gelöscht wird 5 Jahre nach Ende, nur gesichtet oder gemeldet, als Zählung im Protokoll. */
    public function test_prune_after_five_years(): void
    {
        $reviewed = self::start();
        EmergencyGrants::end(self::claim(), $reviewed);
        EmergencyGrants::review(self::ORG, $reviewed, 'konto-9', EmergencyGrants::APPROPRIATE);
        $open = self::start(subject: 'betrieb-2');
        EmergencyGrants::end(self::claim('betrieb-2'), $open);

        $this->assertSame(0, EmergencyGrants::prune(new DateTimeImmutable('2031-12-17T08:00:00Z')));
        $this->assertSame(1, EmergencyGrants::prune(new DateTimeImmutable('2031-12-19T08:00:00Z')));
        $this->assertSame([$open], DB::table(EmergencyGrants::TABLE)->pluck('id')->all(), 'ohne Sichtung und Meldung bleibt die Zeile');
        $entry = DB::table(SecurityLog::table())->where('action', 'access.emergency_pruned')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['count' => 1], json_decode((string) $entry->details, true));
    }
}
