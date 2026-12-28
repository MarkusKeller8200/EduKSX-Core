<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\CustomRoles;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\MappingRefused;
use EduKSX\Core\Access\MappingRuleViolated;
use EduKSX\Core\Access\MatrixExport;
use EduKSX\Core\Access\RoleMapping;
use EduKSX\Core\Access\RoleMappings;
use EduKSX\Core\Data\CoreDescriptions;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use LogicException;

/**
 * Anpassbare Zuordnung je Organisation: entwerfen, freigeben, veröffentlichen (docs/KONZEPT-ROLLEN.md
 * «Veröffentlichung von Berechtigungskonfigurationen»; Etappe 2c, #157). Jeder Test nennt die Regel, die er belegt
 * (R35).
 */
final class RoleMappingsTest extends TestCase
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
        $app['config']->set('eduksx.access_mappings.enabled', true);
        $app['config']->set('eduksx.access', [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'pupils.read' => self::ability('Lernende lesen'),
                'pupils.contact' => self::ability('Erziehungsberechtigte kontaktieren', ['inheritable' => false]),
                'reports.read' => self::ability('Berichte lesen', ['inheritable' => false, 'approval' => true]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'contact' => ['pupils.contact'], 'counsellor' => ['reports.read']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'pedagogy.class_teacher' => ['contact']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        // Ausgangslage: Organisations-Admin (genehmigt), ADV und Applikationsverantwortliche (ändern die Zuordnung), eine Klassenlehrperson
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        self::role('konto-5', 'governance.data_owner');
        self::role('konto-8', 'ict.application_manager');
        self::role('konto-17', 'pedagogy.class_teacher', ['class' => 'class-3a']);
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
        } catch (MappingRefused $e) {
            return $e->problems;
        }

        return [];
    }

    /**
     * Modulrollen im lokalen Claim der Klassenlehrperson: direkt und geerbt.
     *
     * @return array{direct: list<string>, inherited: list<string>}
     */
    private static function claimed(): array
    {
        $roles = ['direct' => [], 'inherited' => []];
        foreach (LocalClaim::forAccount(self::ORG, 'konto-17')->entries as $entry) {
            $roles[$entry->inherited ? 'inherited' : 'direct'][] = $entry->role;
        }

        return $roles;
    }

    /** @param  array<string, list<string>>  $custom */
    private static function published(array $custom, string $by = 'konto-8'): string
    {
        $id = RoleMappings::draft(self::ORG, $custom, $by);
        RoleMappings::validate($id, $by);
        RoleMappings::publish($id, $by);

        return $id;
    }

    /** R10, R39: Eine veröffentlichte Anpassung wirkt sofort; die Vorlage bleibt unverändert, und jeder Schritt steht im Protokoll. */
    public function test_published_mapping_takes_effect(): void
    {
        $template = config('eduksx.access');
        $this->assertSame(['direct' => ['contact'], 'inherited' => ['reader']], self::claimed());

        $id = RoleMappings::draft(self::ORG, ['pedagogy.class_teacher' => ['reader', 'contact']], 'konto-8');
        $this->assertSame(['contact'], self::claimed()['direct']);   // ein Entwurf gibt nichts
        $impact = RoleMappings::validate($id, 'konto-8');
        $this->assertFalse($impact['approval']);
        RoleMappings::publish($id, 'konto-8');

        $this->assertSame(['reader', 'contact'], self::claimed()['direct']);
        $this->assertSame(RoleMappings::PUBLISHED, RoleMappings::state(self::ORG, $id));
        $this->assertSame(1, RoleMappings::version(self::ORG));
        $this->assertSame($template, config('eduksx.access'));
        $this->assertSame(['access.mapping.drafted', 'access.mapping.validated', 'access.mapping.published'],
            DB::table('security_events')->where('action', 'like', 'access.mapping.%')->orderBy('id')->pluck('action')->all());
    }

    /** R10: Die Matrix der Organisation zeigt, was jetzt gilt, direkt und geerbt; der Export verlangt das Recht und steht im Protokoll. */
    public function test_matrix_shows_what_applies(): void
    {
        self::published(['pedagogy.class_teacher' => ['reader', 'contact']]);

        $matrix = MatrixExport::create(self::ORG, 'konto-8');
        $rows = array_column($matrix['rows'], null, 'function_role');

        $this->assertSame(1, $matrix['mapping_version']);
        $this->assertSame(RoleMapping::INDIVIDUAL, $rows['pedagogy.class_teacher']['state']);
        $this->assertSame(['pupils.contact' => 'direct', 'pupils.read' => 'direct'], array_column($rows['pedagogy.class_teacher']['abilities'], 'origin', 'key'));
        $this->assertSame(RoleMapping::STANDARD, $rows['pedagogy.teacher']['state']);
        $this->assertNotSame([], self::refused(fn () => MatrixExport::create(self::ORG, 'konto-17')));
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.matrix.exported')->count());
    }

    /** R2: «Keine Zuordnung» aktiviert die Vorlage nicht; Geerbtes bleibt, und das Zurücksetzen stellt die Vorlage wieder her. */
    public function test_none_does_not_reactivate_the_template(): void
    {
        $first = self::published(['pedagogy.class_teacher' => []]);
        $this->assertSame(['direct' => [], 'inherited' => ['reader']], self::claimed());

        $second = self::published([]);

        $this->assertSame(['direct' => ['contact'], 'inherited' => ['reader']], self::claimed());
        $this->assertSame(RoleMappings::SUPERSEDED, RoleMappings::state(self::ORG, $first));
        $this->assertNotNull(DB::table('access_mappings')->where('id', $first)->value('superseded_at'));   // F100 d (#340)
        $this->assertNull(DB::table('access_mappings')->where('id', $second)->value('superseded_at'));
        $this->assertSame(RoleMappings::PUBLISHED, RoleMappings::state(self::ORG, $second));
        $this->assertSame(2, RoleMappings::version(self::ORG));
        $this->assertSame(1, DB::table('access_mappings')->where('state', 'published')->count());
    }

    /** R15, R40: Gewinnt eine Rolle ein freigabepflichtiges Recht, braucht es eine zweite Person; ein geänderter Entwurf macht die Freigabe ungültig. */
    public function test_changed_draft_invalidates_the_approval(): void
    {
        $id = RoleMappings::draft(self::ORG, ['pedagogy.teacher' => ['reader', 'counsellor']], 'konto-5');
        $impact = RoleMappings::validate($id, 'konto-5');

        $this->assertTrue($impact['approval']);
        $this->assertSame(['reports.read'], $impact['roles']['pedagogy.teacher']['gained']);
        $this->assertNotSame([], self::refused(fn () => RoleMappings::publish($id, 'konto-5')));   // ohne Freigabe
        $this->assertNotSame([], self::refused(fn () => RoleMappings::approve($id, 'konto-1')));   // noch nicht eingereicht
        RoleMappings::submit($id, 'konto-5');
        $this->assertNotSame([], self::refused(fn () => RoleMappings::approve($id, 'konto-5')));   // nie selbst
        $this->assertNotSame([], self::refused(fn () => RoleMappings::approve($id, 'konto-8')));   // ohne das Recht
        RoleMappings::approve($id, 'konto-1');
        $this->assertSame(RoleMappings::APPROVED, RoleMappings::state(self::ORG, $id));

        $this->assertNotSame([], self::refused(fn () => RoleMappings::change($id, ['pedagogy.teacher' => ['counsellor']], 'konto-8')));   // nicht der eigene Entwurf
        RoleMappings::change($id, ['pedagogy.teacher' => ['counsellor']], 'konto-5');
        $this->assertSame(RoleMappings::DRAFT, RoleMappings::state(self::ORG, $id));
        $this->assertNull(DB::table('access_mappings')->where('id', $id)->value('approved_by_id'));
        $this->assertNotSame([], self::refused(fn () => RoleMappings::publish($id, 'konto-5')));

        RoleMappings::validate($id, 'konto-5');
        RoleMappings::submit($id, 'konto-5');
        RoleMappings::approve($id, 'konto-1');
        RoleMappings::publish($id, 'konto-5');
        $this->assertSame(['pedagogy.teacher' => ['counsellor']], RoleMappings::current(self::ORG));
    }

    /** R40: Eine Freigabe geht nicht auf eine andere Basis über – ist inzwischen eine andere Version veröffentlicht, wird nicht veröffentlicht. */
    public function test_parallel_change_needs_a_new_draft(): void
    {
        $a = RoleMappings::draft(self::ORG, ['pedagogy.class_teacher' => []], 'konto-8');
        $b = RoleMappings::draft(self::ORG, ['pedagogy.intern' => ['reader']], 'konto-5');
        RoleMappings::validate($a, 'konto-8');
        RoleMappings::validate($b, 'konto-5');
        RoleMappings::publish($a, 'konto-8');

        $this->assertNotSame([], self::refused(fn () => RoleMappings::publish($b, 'konto-5')));
        $this->assertNotSame([], self::refused(fn () => RoleMappings::validate($b, 'konto-5')));
        $this->assertSame(['pedagogy.class_teacher' => []], RoleMappings::current(self::ORG));
    }

    /** R40, R29: Ändert sich das Manifest nach der Validierung, wird nicht veröffentlicht, sondern neu validiert. */
    public function test_changed_manifest_needs_a_new_validation(): void
    {
        $id = RoleMappings::draft(self::ORG, ['pedagogy.intern' => ['reader']], 'konto-8');
        RoleMappings::validate($id, 'konto-8');
        config(['eduksx.access.roles.reader' => ['pupils.read', 'pupils.contact']]);

        $this->assertNotSame([], self::refused(fn () => RoleMappings::publish($id, 'konto-8')));
        RoleMappings::validate($id, 'konto-8');
        RoleMappings::publish($id, 'konto-8');
        $this->assertSame(RoleMappings::PUBLISHED, RoleMappings::state(self::ORG, $id));
    }

    /** R39: Das Zurückgehen auf einen älteren Inhalt hebt keine zwischenzeitliche Sperre auf. */
    public function test_rollback_keeps_locks(): void
    {
        self::published(['pedagogy.class_teacher' => ['reader', 'contact']]);
        AccessLocks::suspendRole(self::ORG, 'pedagogy.class_teacher', 'konto-1');

        self::published([]);

        $this->assertTrue(AccessLocks::roleBlocked(self::ORG, 'pedagogy.class_teacher'));
        $this->assertSame(2, RoleMappings::version(self::ORG));
    }

    /** R15, R26: Die Zuordnung ändert nur, wer das Recht dafür hat; niemand gibt einer eigenen Rolle allein neue Rechte. */
    public function test_steps_need_the_right(): void
    {
        foreach (['konto-1', 'konto-17', 'konto-99'] as $by) {   // Organisations-Admin ohne `access.mappings.update`, Fachrolle, ohne Rolle
            $this->assertNotSame([], self::refused(fn () => RoleMappings::draft(self::ORG, [], $by)), $by);
        }
        $this->assertNotSame([], self::refused(fn () => RoleMappings::draft(self::ORG, ['pedagogy.teacher' => ['unbekannt']], 'konto-8')));
        $this->assertNotSame([], self::refused(fn () => RoleMappings::draft('keine-uuid', [], 'konto-8')));
        $this->assertNotSame([], self::refused(fn () => RoleMappings::draft(self::ORG, [], 'vorname.name@schule.example')));

        $id = RoleMappings::draft(self::ORG, ['ict.application_manager' => ['reader']], 'konto-8');
        $missing = self::refused(fn () => RoleMappings::validate('0193a1b2-0000-7000-8000-0000000000ff', 'konto-17'));
        $this->assertNotSame([], $missing);
        $this->assertSame($missing, self::refused(fn () => RoleMappings::validate($id, 'konto-17')));   // dieselbe Meldung
        $this->assertTrue(RoleMappings::validate($id, 'konto-8')['approval']);   // eigene Rolle gewinnt: zweite Person
        RoleMappings::submit($id, 'konto-8');
        RoleMappings::reject($id, 'konto-1');
        $this->assertSame(RoleMappings::REJECTED, RoleMappings::state(self::ORG, $id));
        $this->assertNotSame([], self::refused(fn () => RoleMappings::publish($id, 'konto-8')));
        $this->assertSame([], RoleMappings::current(self::ORG));
    }

    /** E33, E24: Ohne Sicherheitsprotokoll und ausserhalb des lokalen Betriebs ändert der Baustein nichts; ausgeschaltet gilt die Vorlage. */
    public function test_only_local_and_with_security_log(): void
    {
        self::published(['pedagogy.class_teacher' => []]);
        config(['eduksx.access_mappings.enabled' => false]);
        $this->assertSame(['contact'], self::claimed()['direct']);

        config(['eduksx.access_mappings.enabled' => true]);
        Schema::drop('security_events');
        $this->expectException(LogicException::class);
        RoleMappings::draft(self::ORG, [], 'konto-8');
    }

    /** Tabelle nach den Datenbank-Standards: Hauptobjekt der Organisation, jede Spalte mit Datenklasse; die Datenbank weist Unzulässiges ab. */
    public function test_table_conforms_to_standard(): void
    {
        $this->assertSame([], TableKinds::problems('access_mappings'));
        foreach (Schema::getColumnListing('access_mappings') as $column) {
            $this->assertTrue(DataClasses::has('access_mappings', $column), $column);
        }
        $this->assertArrayHasKey('access_mappings', CoreDescriptions::TABLES);
    }

    /** E84 f, F126: Eine eigene Rolle unter der Systemadministration erhält das Recht nie; eine schon veröffentlichte Zuordnung wird einmal gemeldet und bleibt unverändert. */
    public function test_restriction_for_a_role_below_the_administration_is_refused_and_reported(): void
    {
        $access = (array) config('eduksx.access');
        $access['abilities']['pupils.restrict_processing'] = self::ability('Bearbeitung einschränken', ['inheritable' => false, 'protection' => 'privileged']);
        $access['roles']['restrictor'] = ['pupils.restrict_processing'];
        config(['eduksx.access' => $access]);
        CustomRoles::create(self::ORG, 'org.ict.server_team', 'ict.system_admin', 'Serverteam', 'konto-1');

        $problems = self::refused(fn () => RoleMappings::draft(self::ORG, ['org.ict.server_team' => ['restrictor']], 'konto-8'));
        $this->assertStringContainsString('E84 f', implode(' ', $problems));

        // Bestand aus der Zeit vor der Regel
        $id = self::published(['org.ict.server_team' => ['reader']]);
        $this->assertSame(0, RoleMappings::reportViolations());
        DB::table('access_mappings')->where('id', $id)->update(['content' => json_encode(['org.ict.server_team' => ['restrictor']])]);
        $before = DB::table('access_mappings')->get()->all();
        Event::fake([MappingRuleViolated::class]);

        $this->artisan('eduksx:zuweisungen-pruefen')->expectsOutputToContain('neu gemeldet: 1')->assertSuccessful();
        $this->assertSame(0, RoleMappings::reportViolations());

        Event::assertDispatchedTimes(MappingRuleViolated::class, 1);
        Event::assertDispatched(MappingRuleViolated::class, fn (MappingRuleViolated $event): bool => $event->organizationId === self::ORG && $event->mappingId === $id);
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.mapping.restriction_forbidden')->where('target_id', $id)->count());
        $this->assertEquals($before, DB::table('access_mappings')->get()->all());
    }
}
