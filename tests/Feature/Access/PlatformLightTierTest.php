<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\PlatformRoleGranted;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/**
 * Leichte Stufe der Vergabe für fachliche Plattformrollen (docs/KONZEPT-ROLLEN.md E87, E88; Architektur KONZEPT-ROLLEN
 * RO13 FP1–FP8; #326). Jeder Test nennt die Regel, die er belegt (R35). Nur erfundene Referenzen.
 */
final class PlatformLightTierTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-assignments');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'glossary');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $app['config']->set('eduksx.access', self::manifest());
        $app['config']->set('eduksx.access_platform.operator_role', 'platform_admin');
        $app['config']->set('eduksx.access_platform.grant_ability', 'users.manage');
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        Event::fake([PlatformRoleGranted::class]);
        PlatformAssignments::installOperator('betrieb-1', 'GS-2026-17');
        PlatformAssignments::installOperator('betrieb-2', 'GS-2026-17');
        // Rechteverwaltung und Prüfstelle der Plattform nach E41, mit zweiter Person
        foreach (['verwaltung-1' => 'user_admin', 'verwaltung-2' => 'user_admin', 'pruefung-1' => 'security_admin'] as $subject => $role) {
            PlatformAssignments::approve(PlatformAssignments::request(Assignment::PERSON, $subject, $role, self::until(), 'betrieb-1', true), 'betrieb-2', true);
        }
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
            'inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => true,
            'expiry_required' => true, 'audit' => true, 'scope_types' => [], 'label' => $label, 'context' => 'platform',
        ], ...$override];
    }

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        $organization = ['inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'step_up' => false,
            'expiry_required' => false, 'scope_types' => ['organization'], 'context' => 'organization'];

        return [
            'schema' => 2,
            'mode' => 'hybrid',
            'abilities' => [
                'terms.read' => self::ability('Begriffe lesen', $organization),
                'proposals.moderate' => self::ability('Vorschläge moderieren'),
                'terms.publish_global' => self::ability('Begriffe für alle veröffentlichen'),
                'users.manage' => self::ability('Plattformrollen verwalten', ['category' => 'access']),
                'audit.read' => self::ability('Sicherheitsprotokoll lesen', ['category' => 'governance']),
                'platform.manage' => self::ability('Plattform verwalten', ['category' => 'technical']),
            ],
            'roles' => [
                'reader' => ['terms.read'], 'moderation' => ['proposals.moderate'], 'global_editor' => ['terms.publish_global'],
                'user_admin' => ['users.manage'], 'security_admin' => ['users.manage', 'audit.read'], 'platform_admin' => ['platform.manage'],
            ],
            'function_roles' => [],
            'functional_platform_roles' => ['moderation'],
        ];
    }

    private static function until(int $months = 12): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->addMonths($months);
    }

    private static function allowed(string $subject, string $ability): bool
    {
        return AccessCheck::decidePlatform(LocalClaim::forPlatform($subject, CarbonImmutable::now()->getTimestamp() - 30), $ability)->allowed;
    }

    private static function denied(string $action, string $reason): int
    {
        return DB::table(SecurityLog::table())->where('action', $action)->where('result', 'denied')
            ->where('details', 'like', '%'.$reason.'%')->count();
    }

    /** @param  callable(): mixed  $step */
    private function refused(callable $step): void
    {
        try {
            $step();
            $this->fail('Erwartet: abgewiesen.');
        } catch (AssignmentRefused $e) {
            $this->assertNotSame([], $e->problems);
        }
    }

    /** E87 (FP1, FP2), R16: Das Schema weist eine Kennzeichnung ab, wenn ein Recht der Rolle nicht zulässig ist. */
    public function test_manifest_refuses_marked_role_with_forbidden_ability(): void
    {
        $this->assertSame([], AccessManifest::problems(self::manifest()));
        $this->assertSame(['moderation'], AccessManifest::functionalPlatformRoles(self::manifest()));

        $cases = [
            'nicht fachlich' => ['functional_platform_roles' => ['user_admin']],
            'Organisation' => ['functional_platform_roles' => ['reader']],
            'unbekannt' => ['functional_platform_roles' => ['gibt_es_nicht']],
            'keine Liste' => ['functional_platform_roles' => 'moderation'],
        ];
        foreach (['sensitive' => true, 'approval' => true] as $flag => $value) {
            $manifest = self::manifest();
            $manifest['abilities']['proposals.moderate'][$flag] = $value;
            $cases[$flag] = $manifest;
        }
        $manifest = self::manifest();
        $manifest['abilities']['proposals.moderate_protected'] = self::ability('Geschützt moderieren', ['elevated' => true, 'base_ability' => 'proposals.moderate']);
        $manifest['roles']['moderation'][] = 'proposals.moderate_protected';
        $cases['elevated'] = $manifest;

        foreach ($cases as $case => $change) {
            $problems = AccessManifest::problems(array_key_exists('schema', $change) ? $change : [...self::manifest(), ...$change]);
            $this->assertNotSame([], array_filter($problems, fn (string $p): bool => str_contains($p, 'E87') || str_contains($p, 'FP2')), $case);
        }
    }

    /** E87: Bei ungültigem Manifest gibt es keine fachliche Plattformrolle; die Betriebsrolle ist nie eine. */
    public function test_light_roles_need_valid_manifest_and_exclude_operator(): void
    {
        $this->assertSame(['moderation'], PlatformAssignments::lightRoles());
        $manifest = self::manifest();
        $manifest['abilities']['proposals.moderate']['sensitive'] = true;
        config()->set('eduksx.access', $manifest);
        $this->assertSame([], PlatformAssignments::lightRoles());

        config()->set('eduksx.access', self::manifest());
        config()->set('eduksx.access_platform.operator_role', 'moderation');
        $this->assertNull(PlatformAssignments::operatorRole());
    }

    /** E88 (FP3): Das Recht der Rechteverwaltung liegt im Kontext der Plattform, hat category access und steht in keiner fachlichen Rolle. */
    public function test_grant_ability_must_be_access_right_of_platform(): void
    {
        $this->assertSame('users.manage', PlatformAssignments::grantAbility());
        foreach (['proposals.moderate', 'audit.read', 'terms.read', 'gibt.es_nicht'] as $ability) {
            config()->set('eduksx.access_platform.grant_ability', $ability);
            $this->assertNull(PlatformAssignments::grantAbility(), $ability);
        }
    }

    /** E88 (FP3, FP6, FP7), R35: Eine fachliche Plattformrolle wirkt ohne zweite Person, steht im Protokoll und wird gemeldet. */
    public function test_light_role_takes_effect_without_second_person(): void
    {
        $id = PlatformAssignments::grant('moderation-1', 'moderation', self::until(), 'verwaltung-1', true);

        $this->assertSame(PlatformAssignments::ACTIVE, PlatformAssignments::state($id));
        $this->assertTrue(self::allowed('moderation-1', 'proposals.moderate'));
        $this->assertFalse(self::allowed('moderation-1', 'users.manage'));
        $row = DB::table(PlatformAssignments::TABLE)->where('id', $id)->first();
        $this->assertSame(PlatformAssignments::TIER_LIGHT, $row?->tier);
        $this->assertSame(Assignment::PERSON, $row->actor);   // FP8: nur Personen
        $this->assertSame(1, DB::table(SecurityLog::table())->where('action', 'access.platform.granted')->whereNull('result')->count());
        Event::assertDispatched(PlatformRoleGranted::class, fn (PlatformRoleGranted $e): bool => $e->assignmentId === $id);
        // FP9: Wer vergibt, erhält dadurch keine Fachrechte
        $this->assertFalse(self::allowed('verwaltung-1', 'proposals.moderate'));
    }

    /** E41, E88 (FP1): Jede andere Plattformrolle gibt es weiterhin nur mit zweiter Person. */
    public function test_other_platform_roles_still_need_second_person(): void
    {
        $this->refused(fn () => PlatformAssignments::grant('redaktion-1', 'global_editor', self::until(), 'verwaltung-1', true));
        $this->refused(fn () => PlatformAssignments::grant('verwaltung-9', 'user_admin', self::until(), 'verwaltung-1', true));
        $this->assertFalse(self::allowed('redaktion-1', 'terms.publish_global'));

        $id = PlatformAssignments::request(Assignment::PERSON, 'redaktion-1', 'global_editor', self::until(), 'betrieb-1', true);
        $this->assertSame(PlatformAssignments::REQUESTED, PlatformAssignments::state($id));
        Event::assertNotDispatched(PlatformRoleGranted::class);
    }

    /** R6, E88 (FP3): Niemand vergibt sich selbst eine fachliche Plattformrolle; auch die Datenbank verhindert es. */
    public function test_nobody_grants_light_role_to_themselves(): void
    {
        $this->refused(fn () => PlatformAssignments::grant('verwaltung-1', 'moderation', self::until(), 'verwaltung-1', true));
        $this->assertSame(1, self::denied('access.platform.granted', 'own'));
        $this->assertSame(0, DB::table(PlatformAssignments::TABLE)->where('role', 'moderation')->count());

        $this->expectException(QueryException::class);
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
        DB::transaction(fn () => DB::table(PlatformAssignments::TABLE)->insert([
            'id' => (string) Str::uuid7(), 'actor' => 'person', 'subject' => 'verwaltung-1', 'role' => 'moderation', 'valid_from' => $now,
            'valid_until' => self::until()->format('Y-m-d H:i:s'), 'state' => 'active', 'tier' => 'light', 'requested_by_id' => 'verwaltung-1',
            'decided_by_id' => 'verwaltung-2', 'decided_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]));   // Sicherungspunkt: PostgreSQL bricht sonst die Transaktion des Tests ab
    }

    /** E41: In der Stufe standard verlangt die Datenbank weiterhin die zweite Person. */
    public function test_database_keeps_second_person_for_standard_tier(): void
    {
        $this->expectException(QueryException::class);
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
        DB::transaction(fn () => DB::table(PlatformAssignments::TABLE)->insert([
            'id' => (string) Str::uuid7(), 'actor' => 'person', 'subject' => 'redaktion-1', 'role' => 'global_editor', 'valid_from' => $now,
            'valid_until' => self::until()->format('Y-m-d H:i:s'), 'state' => 'active', 'requested_by_id' => 'verwaltung-1',
            'decided_by_id' => 'verwaltung-1', 'decided_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]));
    }

    /** E88 (FP3), E65: Vergeben darf nur, wer das Recht der Rechteverwaltung hat, ohne Leserecht auf das Protokoll, mit zweitem Faktor. */
    public function test_only_granter_without_audit_right_grants_with_factor(): void
    {
        $this->refused(fn () => PlatformAssignments::grant('moderation-1', 'moderation', self::until(), 'betrieb-1', true));    // Betrieb ohne Recht
        $this->refused(fn () => PlatformAssignments::grant('moderation-1', 'moderation', self::until(), 'pruefung-1', true));   // liest das Protokoll
        $this->refused(fn () => PlatformAssignments::grant('moderation-1', 'moderation', self::until(), 'fremd-9', true));
        $this->refused(fn () => PlatformAssignments::grant('moderation-1', 'moderation', self::until(), 'verwaltung-1', false));

        $this->assertFalse(PlatformAssignments::isGranter('pruefung-1'));
        $this->assertSame(3, self::denied('access.platform.granted', 'not_granter'));
        $this->assertSame(1, self::denied('access.platform.granted', 'step_up'));
        $this->assertSame(0, DB::table(PlatformAssignments::TABLE)->where('role', 'moderation')->count());
    }

    /** E88 (FP5): höchstens 12 Monate; eine Rolle nur einmal. */
    public function test_grant_checks_duration_and_duplicates(): void
    {
        $this->refused(fn () => PlatformAssignments::grant('moderation-1', 'moderation', self::until(13), 'verwaltung-1', true));
        $this->refused(fn () => PlatformAssignments::grant('moderation-1', 'moderation', CarbonImmutable::now('UTC')->subDay(), 'verwaltung-1', true));
        PlatformAssignments::grant('moderation-1', 'moderation', self::until(), 'verwaltung-1', true);
        $this->refused(fn () => PlatformAssignments::grant('moderation-1', 'moderation', self::until(), 'verwaltung-2', true));
    }

    /** E88 (FP6): Der Plattformbetrieb sichtet jede Vergabe nachträglich; wer vergeben hat, sieht nur die leichte Stufe und sichtet nicht. */
    public function test_operator_sights_grant_afterwards(): void
    {
        $id = PlatformAssignments::grant('moderation-1', 'moderation', self::until(), 'verwaltung-1', true);
        $entry = fn (array $list): ?array => array_values(array_filter($list, fn (array $e): bool => $e['id'] === $id))[0] ?? null;

        $this->assertFalse($entry(PlatformAssignments::overview('betrieb-1', true))['sighted'] ?? true);
        $own = PlatformAssignments::overview('verwaltung-1', true);
        $this->assertSame([PlatformAssignments::TIER_LIGHT], array_values(array_unique(array_column($own, 'tier'))));

        $this->refused(fn () => PlatformAssignments::sight($id, 'verwaltung-1', true));   // ohne Betriebsrolle
        $this->refused(fn () => PlatformAssignments::sight($id, 'betrieb-1', false));     // ohne zweiten Faktor
        PlatformAssignments::sight($id, 'betrieb-1', true);
        $this->refused(fn () => PlatformAssignments::sight($id, 'betrieb-2', true));      // schon gesichtet

        $this->assertTrue($entry(PlatformAssignments::overview('betrieb-1', true))['sighted'] ?? false);
        $this->assertContains('access.platform.sighted', DB::table(SecurityLog::table())->whereNull('result')->pluck('action')->all());
    }

    /** E88 (FP5): jährliche Überprüfung; die Stufe standard sperrt weiter nach einem halben Jahr und 30 Tagen. */
    public function test_light_role_is_reviewed_yearly(): void
    {
        $light = PlatformAssignments::grant('moderation-1', 'moderation', self::until(), 'verwaltung-1', true);
        $standard = PlatformAssignments::request(Assignment::PERSON, 'redaktion-1', 'global_editor', self::until(), 'betrieb-1', true);
        PlatformAssignments::approve($standard, 'betrieb-2', true);

        $result = PlatformAssignments::lockOverdue(CarbonImmutable::now('UTC')->addMonths(6)->addDays(31));

        $this->assertGreaterThanOrEqual(1, $result['suspended']);
        $this->assertSame(PlatformAssignments::SUSPENDED, PlatformAssignments::state($standard));
        $this->assertSame(PlatformAssignments::ACTIVE, PlatformAssignments::state($light));
    }

    /** E88 (FP5, FP7): Wer vergeben darf, überprüft und entzieht Rollen der leichten Stufe, nie die eigene und nie andere Plattformrollen. */
    public function test_granter_reviews_and_revokes_light_roles_only(): void
    {
        $light = PlatformAssignments::grant('moderation-1', 'moderation', self::until(), 'verwaltung-1', true);
        $standard = PlatformAssignments::request(Assignment::PERSON, 'redaktion-1', 'global_editor', self::until(), 'betrieb-1', true);
        PlatformAssignments::approve($standard, 'betrieb-2', true);

        $this->refused(fn () => PlatformAssignments::review($light, 'verwaltung-1', true));   // nicht, wer vergeben hat
        PlatformAssignments::review($light, 'verwaltung-2', true);
        $this->refused(fn () => PlatformAssignments::review($standard, 'verwaltung-2', true));
        $this->refused(fn () => PlatformAssignments::revoke($standard, 'verwaltung-2', true));
        PlatformAssignments::revoke($light, 'verwaltung-2', true);

        $this->assertSame(PlatformAssignments::REVOKED, PlatformAssignments::state($light));
        $this->assertFalse(self::allowed('moderation-1', 'proposals.moderate'));
        $this->assertSame(PlatformAssignments::ACTIVE, PlatformAssignments::state($standard));
        foreach (['access.platform.reviewed', 'access.platform.revoked'] as $action) {
            $this->assertSame(1, DB::table(SecurityLog::table())->where('action', $action)->whereNull('result')->count(), $action);
        }
    }

    /** E88 (FP8): Ein Servicekonto erhält auch eine fachliche Plattformrolle nur nach E41. */
    public function test_service_accounts_get_light_role_only_with_second_person(): void
    {
        $id = PlatformAssignments::request(Assignment::SERVICE, 'dienst-1', 'moderation', self::until(), 'betrieb-1', true);
        $this->assertSame(PlatformAssignments::REQUESTED, PlatformAssignments::state($id));
        $this->assertSame(PlatformAssignments::TIER_STANDARD, DB::table(PlatformAssignments::TABLE)->where('id', $id)->value('tier'));
    }
}
