<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessLockRefused;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\AssignmentReview;
use EduKSX\Core\Access\AssignmentRuleViolated;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\CustomRoleRefused;
use EduKSX\Core\Access\CustomRoles;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\MappingRefused;
use EduKSX\Core\Access\RoleMappings;
use EduKSX\Core\Data\CoreDescriptions;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/**
 * Eigene Rollen der Schule im lokalen Betrieb (docs/KONZEPT-ROLLEN.md «Anpassung durch die Schule»; Etappe 2c,
 * #157). Jeder Test nennt die Regel, die er belegt (R35).
 */
final class CustomRolesTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const HEAD = 'org.pedagogy.cycle3_head';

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
        $app['config']->set('eduksx.access_mappings.enabled', true);
        $app['config']->set('eduksx.access', [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'pupils.read' => self::ability('Lernende lesen'),
                'pupils.contact' => self::ability('Erziehungsberechtigte kontaktieren', ['inheritable' => false]),
                'plans.update' => self::ability('Stufenplanung bearbeiten', ['inheritable' => false]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'contact' => ['pupils.contact'], 'planner' => ['plans.update']],
            'function_roles' => ['pedagogy.teacher' => ['reader', 'contact']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        self::role('konto-8', 'ict.application_manager');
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
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'level', 'class'],
            'label' => $label,
        ], ...$override];
    }

    /** @param  array<string, string>|null  $scopes */
    private static function role(string $subject, string $role, ?array $scopes = null): string
    {
        return Assignments::request(new Assignment('person', $subject, self::ORG, $role, [], $scopes ?? ['organization' => self::ORG],
            new DateTimeImmutable('2026-08-17T00:00:00Z'), $scopes !== null ? new DateTimeImmutable('2027-08-01T00:00:00Z') : null), 'konto-1');
    }

    /** @return list<string> */
    private static function refused(callable $step): array
    {
        try {
            // eigene Teiltransaktion: eine Ablehnung bricht unter PostgreSQL die Testtransaktion nicht ab
            DB::transaction($step);
        } catch (AccessLockRefused|CustomRoleRefused|AssignmentRefused|MappingRefused $e) {
            return $e->problems;
        }

        return [];
    }

    /**
     * Modulrollen im lokalen Claim des Kontos: direkt und geerbt.
     *
     * @return array{direct: list<string>, inherited: list<string>}
     */
    private static function claimed(string $subject = 'konto-20'): array
    {
        $roles = ['direct' => [], 'inherited' => []];
        foreach (LocalClaim::forAccount(self::ORG, $subject)->entries as $entry) {
            $roles[$entry->inherited ? 'inherited' : 'direct'][] = $entry->role;
        }

        return $roles;
    }

    /** R4: Ohne eigene Zuordnung gibt die eigene Rolle nur die vererbbaren Rechte ihrer Elternkette; jeder Schritt steht im Protokoll. */
    public function test_custom_role_inherits_from_its_chain(): void
    {
        CustomRoles::create(self::ORG, self::HEAD, 'pedagogy.teacher', 'Stufenleitung Zyklus 3', 'konto-1');
        self::role('konto-20', self::HEAD, ['site' => 'site-nord']);

        $this->assertTrue(CustomRoles::has(self::ORG, self::HEAD));
        $this->assertSame([self::HEAD, 'pedagogy.teacher', 'pedagogy', 'staff', 'person'], CustomRoles::sources(self::ORG, self::HEAD));
        // geerbt wird die Modulrolle der Elternrolle; ihre nicht vererbbaren Rechte lässt die Prüfung nicht durch (R27)
        $this->assertSame(['direct' => [], 'inherited' => ['reader', 'contact']], self::claimed());
        $this->assertSame([['key' => self::HEAD, 'parent' => 'pedagogy.teacher', 'name' => 'Stufenleitung Zyklus 3', 'archived' => false, 'state' => 'active', 'successor' => null]], CustomRoles::all(self::ORG));
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.role.created')->count());
    }

    /** R4, R2: Eigene Modulrollen erhält die eigene Rolle nur über eine veröffentlichte Zuordnung; sie gibt nur dazu. */
    public function test_mapping_adds_module_roles(): void
    {
        CustomRoles::create(self::ORG, self::HEAD, 'pedagogy.teacher', 'Stufenleitung Zyklus 3', 'konto-1');
        self::role('konto-20', self::HEAD, ['site' => 'site-nord']);

        $id = RoleMappings::draft(self::ORG, [self::HEAD => ['planner']], 'konto-8');
        $impact = RoleMappings::validate($id, 'konto-8');
        $this->assertSame([self::HEAD => ['gained' => ['plans.update'], 'lost' => []]], $impact['roles']);
        RoleMappings::publish($id, 'konto-8');

        $this->assertSame(['direct' => ['planner'], 'inherited' => ['reader', 'contact']], self::claimed());
        // eine Rolle, die die Organisation nicht führt, nimmt die Zuordnung nicht an
        $this->assertNotSame([], self::refused(fn () => RoleMappings::draft(self::ORG, ['org.pedagogy.unknown' => ['planner']], 'konto-8')));
    }

    /** R4, R20, R26: Anlegen verlangt das Recht; abgewiesen werden fremde Bereiche, unbekannte Elternrollen und doppelte Schlüssel. */
    public function test_creation_is_checked(): void
    {
        $this->assertNotSame([], self::refused(fn () => CustomRoles::create(self::ORG, self::HEAD, 'pedagogy.teacher', 'Stufenleitung', 'konto-8')));
        $this->assertNotSame([], self::refused(fn () => CustomRoles::create(self::ORG, 'org.ict.cycle3_head', 'pedagogy.teacher', 'Stufenleitung', 'konto-1')));
        $this->assertNotSame([], self::refused(fn () => CustomRoles::create(self::ORG, self::HEAD, 'org.pedagogy.unknown', 'Stufenleitung', 'konto-1')));
        $this->assertNotSame([], self::refused(fn () => CustomRoles::create(self::ORG, 'org.governance.second_admin', 'org_admin', 'Zweiter Admin', 'konto-1')));
        $this->assertSame([], CustomRoles::all(self::ORG));

        CustomRoles::create(self::ORG, self::HEAD, 'pedagogy.teacher', 'Stufenleitung Zyklus 3', 'konto-1');
        $this->assertNotSame([], self::refused(fn () => CustomRoles::create(self::ORG, self::HEAD, 'pedagogy.teacher', 'Noch einmal', 'konto-1')));
        CustomRoles::rename(self::ORG, self::HEAD, 'Leitung Zyklus 3', 'konto-1');
        $this->assertSame('Leitung Zyklus 3', CustomRoles::all(self::ORG)[0]['name']);
    }

    /** R4, R34: Eine eigene Rolle, die die Organisation nicht führt, lässt sich nicht zuweisen. */
    public function test_unknown_custom_role_is_not_assignable(): void
    {
        $this->assertNotSame([], self::refused(fn () => self::role('konto-20', self::HEAD, ['site' => 'site-nord'])));
        $this->assertSame(0, DB::table('access_assignments')->where('function_role', self::HEAD)->count());
    }

    /** R37: Die Sperre einer Elternrolle gilt auch für die abgeleitete eigene Rolle; eine eigene Rolle lässt sich selbst sperren. */
    public function test_locks_follow_the_chain(): void
    {
        CustomRoles::create(self::ORG, self::HEAD, 'pedagogy.teacher', 'Stufenleitung Zyklus 3', 'konto-1');
        self::role('konto-20', self::HEAD, ['site' => 'site-nord']);

        AccessLocks::suspendRole(self::ORG, 'pedagogy.teacher', 'konto-1');
        $this->assertTrue(AccessLocks::roleBlocked(self::ORG, self::HEAD));
        $this->assertSame(['direct' => [], 'inherited' => []], self::claimed());
        AccessLocks::resumeRole(self::ORG, 'pedagogy.teacher', 'konto-1');
        $this->assertSame(['reader', 'contact'], self::claimed()['inherited']);

        $issued = LocalClaim::forAccount(self::ORG, 'konto-20');
        $this->assertNotSame([], AccessState::allowed($issued));
        AccessLocks::suspendRole(self::ORG, self::HEAD, 'konto-1');
        $this->assertSame(['direct' => [], 'inherited' => []], self::claimed());
        $this->assertSame([], AccessState::allowed($issued));   // auch die geerbten Einträge eines schon ausgestellten Claims
        $this->assertFalse(AccessLocks::roleBlocked(self::ORG, 'pedagogy.teacher'));
    }

    /** R24: Archiviert wird nur, was nichts mehr trägt; die Wirkung ist vorher sichtbar, und der Schlüssel wird nie neu vergeben. */
    public function test_archive_needs_no_dependencies(): void
    {
        CustomRoles::create(self::ORG, self::HEAD, 'pedagogy.teacher', 'Stufenleitung Zyklus 3', 'konto-1');
        CustomRoles::create(self::ORG, 'org.pedagogy.cycle3_deputy', self::HEAD, 'Stellvertretung Zyklus 3', 'konto-1');
        $assignment = self::role('konto-20', self::HEAD, ['site' => 'site-nord']);

        $this->assertSame(['roles' => ['org.pedagogy.cycle3_deputy'], 'assignments' => 1, 'mapped' => false], CustomRoles::impact(self::ORG, self::HEAD));
        $this->assertNotSame([], self::refused(fn () => CustomRoles::archive(self::ORG, self::HEAD, 'konto-1')));

        CustomRoles::archive(self::ORG, 'org.pedagogy.cycle3_deputy', 'konto-1');
        Assignments::revoke($assignment, 'konto-1');
        CustomRoles::archive(self::ORG, self::HEAD, 'konto-1');

        $this->assertFalse(CustomRoles::has(self::ORG, self::HEAD));
        $this->assertTrue(CustomRoles::all(self::ORG)[0]['archived']);
        $this->assertNotSame([], self::refused(fn () => self::role('konto-21', self::HEAD, ['site' => 'site-nord'])));
        $this->assertNotSame([], self::refused(fn () => CustomRoles::create(self::ORG, self::HEAD, 'pedagogy.teacher', 'Neu', 'konto-1')));
        $this->assertSame(2, DB::table('security_events')->where('action', 'access.role.archived')->count());
    }

    /** R23: Ein Entwurf ist nicht zuweisbar und ohne Wirkung; eine zweite Person gibt ihn frei. */
    public function test_draft_needs_activation_by_a_second_person(): void
    {
        self::role('konto-2', 'org_admin');
        CustomRoles::draft(self::ORG, self::HEAD, 'pedagogy.teacher', 'Stufenleitung Zyklus 3', 'konto-1');

        $this->assertFalse(CustomRoles::has(self::ORG, self::HEAD));
        $this->assertSame('draft', CustomRoles::all(self::ORG)[0]['state']);
        $this->assertNotSame([], self::refused(fn () => self::role('konto-20', self::HEAD, ['site' => 'site-nord'])));
        $this->assertNotSame([], self::refused(fn () => CustomRoles::activate(self::ORG, self::HEAD, 'konto-1')));   // nie der eigene Entwurf
        $this->assertNotSame([], self::refused(fn () => CustomRoles::activate(self::ORG, self::HEAD, 'konto-8')));   // ohne das Recht

        CustomRoles::activate(self::ORG, self::HEAD, 'konto-2');

        $this->assertSame('active', CustomRoles::all(self::ORG)[0]['state']);
        self::role('konto-20', self::HEAD, ['site' => 'site-nord']);
        $this->assertSame(['reader', 'contact'], self::claimed()['inherited']);
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.role.activated')->count());
    }

    /** R23: Eine abgelöste Rolle lässt sich nicht neu zuweisen und nicht ableiten; bestehende Zuweisungen wirken weiter. */
    public function test_retired_role_keeps_assignments_but_takes_no_new_ones(): void
    {
        CustomRoles::create(self::ORG, self::HEAD, 'pedagogy.teacher', 'Stufenleitung Zyklus 3', 'konto-1');
        self::role('konto-20', self::HEAD, ['site' => 'site-nord']);

        CustomRoles::retire(self::ORG, self::HEAD, 'konto-1', 'pedagogy.teacher');

        $this->assertSame(['reader', 'contact'], self::claimed()['inherited']);
        $this->assertSame('retired', CustomRoles::all(self::ORG)[0]['state']);
        $this->assertSame('pedagogy.teacher', CustomRoles::all(self::ORG)[0]['successor']);
        $this->assertNotSame([], self::refused(fn () => self::role('konto-21', self::HEAD, ['site' => 'site-nord'])));
        $this->assertNotSame([], self::refused(fn () => CustomRoles::create(self::ORG, 'org.pedagogy.cycle3_deputy', self::HEAD, 'Stellvertretung', 'konto-1')));
        $this->assertNotSame([], self::refused(fn () => CustomRoles::retire(self::ORG, self::HEAD, 'konto-1')));   // schon abgelöst

        CustomRoles::reinstate(self::ORG, self::HEAD, 'konto-1');
        self::role('konto-21', self::HEAD, ['site' => 'site-nord']);
        $this->assertSame('active', CustomRoles::all(self::ORG)[0]['state']);
    }

    /** R24: Archivieren einer Rolle mit aktiven Zuweisungen geht nur über die geführte Migration; die Analyse nennt die Betroffenen. */
    public function test_guided_migration_moves_assignments_before_archiving(): void
    {
        CustomRoles::create(self::ORG, self::HEAD, 'pedagogy.teacher', 'Stufenleitung Zyklus 3', 'konto-1');
        self::role('konto-20', self::HEAD, ['site' => 'site-nord']);
        self::role('konto-21', self::HEAD, ['site' => 'site-sued']);

        $this->assertSame(2, CustomRoles::impact(self::ORG, self::HEAD)['assignments']);
        $this->assertNotSame([], self::refused(fn () => CustomRoles::archive(self::ORG, self::HEAD, 'konto-1')));
        $this->assertNotSame([], self::refused(fn () => CustomRoles::migrate(self::ORG, self::HEAD, 'konto-1')));   // zuerst ablösen

        CustomRoles::retire(self::ORG, self::HEAD, 'konto-1', 'pedagogy.teacher');
        DB::table('access_assignments')->where('subject', 'konto-21')->update(['sensitive' => true, 'decided_by_id' => 'konto-2', 'decided_at' => '2026-12-01 08:00:00']);
        $result = CustomRoles::migrate(self::ORG, self::HEAD, 'konto-1');

        // die als sensibel erfasste Zuweisung bleibt ein Antrag für die zweite Person; die alte wirkt bis dahin weiter
        $this->assertSame(['moved' => 1, 'pending' => 1, 'refused' => 0, 'left' => 0], $result);
        $this->assertSame(1, CustomRoles::impact(self::ORG, self::HEAD)['assignments']);
        $this->assertSame(['direct' => ['reader', 'contact'], 'inherited' => []], self::claimed());
        $this->assertNotSame([], self::refused(fn () => CustomRoles::archive(self::ORG, self::HEAD, 'konto-1')));
        $this->assertSame(['moved' => 0, 'pending' => 1, 'refused' => 0, 'left' => 0], CustomRoles::migrate(self::ORG, self::HEAD, 'konto-1'));
        $this->assertSame(2, DB::table('security_events')->where('action', 'access.role.migrated')->count());
    }

    /** R23, R24: Ein Entwurf hängt an seiner Elternrolle: Sie lässt sich nicht archivieren, solange er besteht. */
    public function test_draft_counts_as_a_dependency(): void
    {
        self::role('konto-2', 'org_admin');
        CustomRoles::create(self::ORG, self::HEAD, 'pedagogy.teacher', 'Stufenleitung Zyklus 3', 'konto-1');
        CustomRoles::draft(self::ORG, 'org.pedagogy.cycle3_deputy', self::HEAD, 'Stellvertretung Zyklus 3', 'konto-1');

        $this->assertSame(['org.pedagogy.cycle3_deputy'], CustomRoles::impact(self::ORG, self::HEAD)['roles']);
        $this->assertNotSame([], self::refused(fn () => CustomRoles::archive(self::ORG, self::HEAD, 'konto-1')));
        CustomRoles::retire(self::ORG, self::HEAD, 'konto-1');
        $this->assertNotSame([], self::refused(fn () => CustomRoles::activate(self::ORG, 'org.pedagogy.cycle3_deputy', 'konto-2')));   // Elternrolle abgelöst
    }

    /** R37: Vor dem Aufheben einer Rollensperre zeigt der Core die Wirkung auf die Rollen darunter; eigens gesperrte bleiben gesperrt. */
    public function test_resume_shows_the_impact_on_roles_below(): void
    {
        CustomRoles::create(self::ORG, self::HEAD, 'pedagogy.teacher', 'Stufenleitung Zyklus 3', 'konto-1');
        CustomRoles::create(self::ORG, 'org.pedagogy.cycle3_deputy', self::HEAD, 'Stellvertretung Zyklus 3', 'konto-1');
        self::role('konto-20', self::HEAD, ['site' => 'site-nord']);
        AccessLocks::suspendRole(self::ORG, 'org.pedagogy.cycle3_deputy', 'konto-1');
        AccessLocks::suspendRole(self::ORG, self::HEAD, 'konto-1');

        $impact = AccessLocks::resumeImpact(self::ORG, self::HEAD, 'konto-1');

        $this->assertSame(['roles' => [], 'still_locked' => ['org.pedagogy.cycle3_deputy'], 'assignments' => 1], $impact);
        $this->assertNotSame([], self::refused(fn () => AccessLocks::resumeImpact(self::ORG, self::HEAD, 'konto-8')));
        $this->assertNotSame([], self::refused(fn () => AccessLocks::resumeImpact(self::ORG, 'pedagogy.teacher', 'konto-1')));   // nicht gesperrt
    }

    /** R25: Ein vorbereitetes Kombinationsverbot weist die zweite Rolle ab, auch über die Elternkette einer eigenen Rolle. */
    public function test_forbidden_combination_is_refused(): void
    {
        config(['eduksx.access_combinations' => 'pedagogy.teacher']);   // falscher Typ: nichts geht, statt dass ein Verbot fehlt
        $this->assertNotSame([], self::refused(fn () => self::role('konto-20', 'pedagogy.teacher', ['site' => 'site-nord'])));

        config(['eduksx.access_combinations' => [['pedagogy.teacher', 'ict.application_manager']]]);
        CustomRoles::create(self::ORG, self::HEAD, 'pedagogy.teacher', 'Stufenleitung Zyklus 3', 'konto-1');

        $this->assertNotSame([], self::refused(fn () => self::role('konto-8', self::HEAD, ['site' => 'site-nord'])));
        self::role('konto-20', self::HEAD, ['site' => 'site-nord']);
        $this->assertNotSame([], self::refused(fn () => self::role('konto-20', 'ict.application_manager')));
    }

    /** R9, F125: Eine eigene Rolle unter einer Grundrolle mit Pflicht zum Enddatum verlangt ebenfalls eines, auch bei einem alten Antrag. */
    public function test_expiry_follows_the_chain(): void
    {
        CustomRoles::create(self::ORG, 'org.pedagogy.trainee', 'pedagogy.intern', 'Praktikum Zyklus 3', 'konto-1');

        $this->assertSame(['Diese Zuweisung braucht ein Enddatum (R9).'], self::refused(fn () => self::role('konto-20', 'org.pedagogy.trainee')));
        $id = self::role('konto-20', 'org.pedagogy.trainee', ['site' => 'site-nord']);
        $this->assertSame(Assignments::ACTIVE, Assignments::state($id));

        // Antrag aus der Zeit vor der Regel: ohne Enddatum erfasst, noch nicht genehmigt
        self::role('konto-2', 'org_admin');
        $old = Assignments::request(new Assignment('person', 'konto-21', self::ORG, 'org.pedagogy.trainee', [], ['site' => 'site-nord'],
            new DateTimeImmutable('2026-08-17T00:00:00Z'), new DateTimeImmutable('2027-08-01T00:00:00Z')), 'konto-1', true);
        DB::table('access_assignments')->where('id', $old)->update(['valid_until' => null]);
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($old, 'konto-2')));
        $this->assertSame(Assignments::REQUESTED, Assignments::state($old));
    }

    /** E47, F125: Kontrolle und Verwaltung bleiben getrennt, auch über eine eigene Rolle, in beiden Richtungen. */
    public function test_separation_of_duties_follows_the_chain(): void
    {
        CustomRoles::create(self::ORG, 'org.ict.server_team', 'ict.system_admin', 'Serverteam', 'konto-1');

        self::role('konto-20', 'governance.auditor');
        $this->assertSame(['Kontrolle und Verwaltung liegen nie bei derselben Person (E47).'], self::refused(fn () => self::role('konto-20', 'org.ict.server_team')));
        self::role('konto-21', 'org.ict.server_team');
        $this->assertSame(['Kontrolle und Verwaltung liegen nie bei derselben Person (E47).'], self::refused(fn () => self::role('konto-21', 'governance.auditor')));
    }

    /** F13, F125: Eine eigene Rolle unter der Auskunftsrolle setzt ebenfalls eine Rolle der Schulverwaltung voraus. */
    public function test_custom_subject_access_depends_on_administration(): void
    {
        CustomRoles::create(self::ORG, 'org.governance.disclosure', 'governance.subject_access', 'Auskunftsstelle', 'konto-1');

        $this->assertNotSame([], self::refused(fn () => self::role('konto-20', 'org.governance.disclosure')));
        $clerk = self::role('konto-20', 'administration.clerk');
        $disclosure = self::role('konto-20', 'org.governance.disclosure');
        $this->assertNotSame([], self::refused(fn () => Assignments::revoke($clerk, 'konto-1')));
        Assignments::revoke($disclosure, 'konto-1');
        Assignments::revoke($clerk, 'konto-1');
        $this->assertSame(Assignments::REVOKED, Assignments::state($clerk));
    }

    /** F125: Bestehende Zuweisungen gegen eine Regel werden je Grund einmal gemeldet und bleiben unverändert. */
    public function test_existing_violations_are_reported_once_and_unchanged(): void
    {
        CustomRoles::create(self::ORG, 'org.pedagogy.trainee', 'pedagogy.intern', 'Praktikum Zyklus 3', 'konto-1');
        CustomRoles::create(self::ORG, 'org.ict.server_team', 'ict.system_admin', 'Serverteam', 'konto-1');
        $trainee = self::role('konto-20', 'org.pedagogy.trainee', ['site' => 'site-nord']);
        $server = self::role('konto-21', 'org.ict.server_team');
        $auditor = self::role('konto-22', 'governance.auditor');
        $this->assertSame([], Assignments::violations(self::ORG));
        // Bestand aus der Zeit vor der Regel
        DB::table('access_assignments')->where('id', $trainee)->update(['valid_until' => null]);
        DB::table('access_assignments')->where('id', $auditor)->update(['subject' => 'konto-21']);
        $before = DB::table('access_assignments')->orderBy('id')->get()->all();
        Event::fake([AssignmentRuleViolated::class]);

        $expected = [$trainee => ['expiry_missing'], $server => ['combination_forbidden'], $auditor => ['combination_forbidden']];
        ksort($expected);
        $this->assertSame($expected, Assignments::violations(self::ORG));
        $this->artisan('eduksx:zuweisungen-pruefen')->expectsOutputToContain('neu gemeldet: 3')->assertSuccessful();
        $this->assertSame(0, AssignmentReview::reportViolations());   // je Zuweisung und Grund einmal

        Event::assertDispatchedTimes(AssignmentRuleViolated::class, 3);
        Event::assertDispatched(AssignmentRuleViolated::class, fn (AssignmentRuleViolated $event): bool => $event->organizationId === self::ORG
            && $event->assignmentId === $trainee && $event->reason === AssignmentRuleViolated::EXPIRY);
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.assignment.expiry_missing')->where('target_id', $trainee)->count());
        $this->assertSame(2, DB::table('security_events')->where('action', 'access.assignment.combination_forbidden')->count());
        $this->assertEquals($before, DB::table('access_assignments')->orderBy('id')->get()->all());

        Assignments::revoke($auditor, 'konto-1');
        $this->assertSame([$trainee => ['expiry_missing']], Assignments::violations(self::ORG));
    }

    /** Tabelle nach den Datenbank-Standards: Hauptobjekt der Organisation, jede Spalte mit Datenklasse und Beschreibung. */
    public function test_table_conforms_to_standard(): void
    {
        $this->assertSame([], TableKinds::problems('access_custom_roles'));
        foreach (Schema::getColumnListing('access_custom_roles') as $column) {
            $this->assertTrue(DataClasses::has('access_custom_roles', $column), $column);
        }
        $this->assertArrayHasKey('access_custom_roles', CoreDescriptions::TABLES);
    }
}
