<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\AuditLog;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\PlatformClaim;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityLogReader;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Sicherheitsprotokoll ohne Organisation lesen, Auskunft und Export (#329; K3, K6 von #188; R45, E47). Nur erfundene
 * Referenzen.
 */
final class AuditLogPlatformTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const PERSON = '0193a1b2-0000-7000-8000-0000000000b1';

    private const OTHER = '0193a1b2-0000-7000-8000-0000000000b2';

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
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        PlatformAssignments::installOperator('betrieb-1', 'GS-2026-17');
        PlatformAssignments::installOperator('betrieb-2', 'GS-2026-17');
        $id = PlatformAssignments::request(Assignment::PERSON, 'pruefer-1', 'auditor', CarbonImmutable::now('UTC')->addMonths(6), 'betrieb-1', true);
        PlatformAssignments::approve($id, 'betrieb-2', true);

        // Einträge ohne Organisation und einer Organisation, je mit derselben Person
        SecurityLog::step('auth.account_locked', ['type' => 'account', 'id' => self::PERSON], 'ok', null, ['attempts' => 5], null, new Actor('user', self::OTHER));
        SecurityLog::step('auth.second_factor_changed', null, 'ok', null, [], null, new Actor('user', self::PERSON));
        SecurityLog::step('access.assignment.granted', ['type' => 'account', 'id' => self::PERSON], 'ok', self::ORG, [], null, new Actor('user', self::OTHER));
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        $platform = ['inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'category' => 'technical',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => true, 'expiry_required' => true,
            'audit' => true, 'scope_types' => [], 'context' => 'platform'];

        return [
            'schema' => 2,
            'mode' => 'hybrid',
            'abilities' => [
                'terms.read' => ['inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
                    'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false, 'expiry_required' => false,
                    'audit' => true, 'scope_types' => ['organization'], 'label' => 'Begriffe lesen', 'context' => 'organization'],
                'audit.read' => [...$platform, 'label' => 'Protokoll der Plattform lesen'],
                'audit.export' => [...$platform, 'label' => 'Protokoll der Plattform exportieren'],
                'platform.manage' => [...$platform, 'label' => 'Plattform verwalten'],
            ],
            'roles' => ['reader' => ['terms.read'], 'auditor' => ['audit.read', 'audit.export'], 'platform_admin' => ['platform.manage']],
            'function_roles' => ['pedagogy.teacher' => ['reader']],
        ];
    }

    private static function claim(string $subject, bool $fresh = true): PlatformClaim
    {
        return LocalClaim::forPlatform($subject, $fresh ? CarbonImmutable::now()->getTimestamp() - 30 : null);
    }

    /** @return list<string> */
    private static function results(string $action): array
    {
        return array_map(strval(...), DB::table(SecurityLog::table())->where('action', $action)->orderBy('id')->pluck('result')->all());
    }

    /** #329, K3: Einträge ohne Organisation lassen sich filtern und blättern; Einträge einer Organisation nie. */
    public function test_platform_entries_never_show_an_organization(): void
    {
        $all = SecurityLogReader::platformPage(['action' => 'auth.']);
        $this->assertSame(['auth.second_factor_changed', 'auth.account_locked'], array_column($all['entries'], 'action'));

        $filtered = SecurityLogReader::platformPage(['action' => 'auth.account_'], 1, 1);
        $this->assertSame(['auth.account_locked'], array_column($filtered['entries'], 'action'));
        $this->assertFalse($filtered['more']);
        $this->assertTrue(SecurityLogReader::platformPage([], 1, 1)['more']);
        $this->assertSame(['auth.account_locked', 'auth.second_factor_changed'], array_column(SecurityLogReader::platformAll(['action' => 'auth.'])['entries'], 'action'));
        $this->assertNotContains('access.assignment.granted', array_column(SecurityLogReader::platformAll()['entries'], 'action'));
        // die Organisation sieht ihre eigenen, nie die der Plattform
        $this->assertSame(['access.assignment.granted'], array_column(SecurityLogReader::page(self::ORG)['entries'], 'action'));

        $this->expectException(InvalidArgumentException::class);
        SecurityLogReader::platformPage(['organization_id' => self::ORG]);
    }

    /** #329, K6: Die Auskunft findet die Person als handelnde und als Ziel, ohne Angaben Dritter; die Organisation bleibt getrennt. */
    public function test_platform_subject_without_third_parties(): void
    {
        $result = SecurityLogReader::platformSubject(self::PERSON);

        $this->assertTrue($result['complete']);
        $this->assertSame([['auth.second_factor_changed', 'actor'], ['auth.account_locked', 'target']],
            array_map(fn (array $e): array => [$e['action'], $e['role']], $result['entries']));
        $this->assertSame(['occurred_at', 'action', 'role', 'result'], array_keys($result['entries'][0]));   // keine Angaben, keine Gegenseite
        $this->assertSame(['access.assignment.granted'], array_column(SecurityLogReader::subject(self::ORG, self::PERSON)['entries'], 'action'));
    }

    /** #329, R45: Lesen, Auskunft und Export verlangen das Plattformrecht und stehen ohne Organisation im Protokoll. */
    public function test_reading_needs_the_platform_right_and_is_logged(): void
    {
        $page = AuditLog::platformEntries(self::claim('pruefer-1'), 'audit.read', ['action' => 'auth.']);
        $this->assertCount(2, $page['entries']);
        $this->assertCount(2, AuditLog::platformSubject(self::claim('pruefer-1'), 'audit.read', self::PERSON)['entries']);
        $export = AuditLog::platformExport(self::claim('pruefer-1'), 'audit.export', ['action' => 'auth.'], 'ISV-2026-014');
        $this->assertCount(2, $export['rows']);
        $this->assertCount(count(AuditLog::HEADER), $export['rows'][0]);

        foreach (['access.audit.viewed', 'access.audit.disclosed', 'access.audit.exported'] as $action) {
            $this->assertSame(['ok'], self::results($action), $action);
            $this->assertNull(DB::table(SecurityLog::table())->where('action', $action)->value('organization_id'));
        }
        $this->assertSame(self::PERSON, DB::table(SecurityLog::table())->where('action', 'access.audit.disclosed')->value('target_id'));
    }

    /** R45, E65: Ohne Plattformrecht oder ohne frischen zweiten Faktor abgewiesen; jede Ablehnung im Protokoll. */
    public function test_refused_without_right_or_fresh_factor(): void
    {
        foreach ([fn () => AuditLog::platformEntries(self::claim('fremd-9'), 'audit.read'),
            fn () => AuditLog::platformEntries(self::claim('pruefer-1', false), 'audit.read'),
            fn () => AuditLog::platformEntries(self::claim('pruefer-1'), 'terms.read'),            // Recht einer Organisation
            fn () => AuditLog::platformExport(self::claim('pruefer-1', false), 'audit.export', [], 'ISV-2026-014'),
            fn () => AuditLog::platformExport(self::claim('pruefer-1'), 'audit.read', [], 'ISV-2026-014'),   // E75: eigenes Recht
        ] as $step) {
            try {
                $step();
                $this->fail('Erwartet: abgewiesen.');
            } catch (AssignmentRefused) {
            }
        }
        $this->assertSame(['denied', 'denied', 'denied'], self::results('access.audit.viewed'));
        $this->assertSame(['denied', 'denied'], self::results('access.audit.exported'));
    }

    /** E47 je Person: Wer die Betriebsrolle hat, liest das Protokoll auch über eine zweite Plattformrolle nicht. */
    public function test_operator_never_reads_through_a_second_role(): void
    {
        $third = PlatformAssignments::request(Assignment::PERSON, 'betrieb-3', 'platform_admin', CarbonImmutable::now('UTC')->addMonths(6), 'betrieb-1', true);
        PlatformAssignments::approve($third, 'betrieb-2', true);
        $auditor = PlatformAssignments::request(Assignment::PERSON, 'betrieb-1', 'auditor', CarbonImmutable::now('UTC')->addMonths(6), 'betrieb-2', true);
        PlatformAssignments::approve($auditor, 'betrieb-3', true);

        $this->expectException(AssignmentRefused::class);
        try {
            AuditLog::platformEntries(self::claim('betrieb-1'), 'audit.read');
        } finally {
            $this->assertSame(['denied'], self::results('access.audit.viewed'));
        }
    }

    /** Datenminimierung: Eine handelnde Kennung mit «@» oder Leerzeichen kommt nie ins Protokoll. */
    public function test_invalid_actor_is_refused_without_log(): void
    {
        // Ein gelesener Claim trägt nie eine solche Kennung (Schema); die Prüfung im Protokoll ist die zweite Sperre.
        $valid = self::claim('pruefer-1');
        $claim = (new \ReflectionClass(PlatformClaim::class))->newInstanceWithoutConstructor();
        (new \ReflectionMethod(PlatformClaim::class, '__construct'))->invoke($claim, 'anna@example.org', $valid->version, $valid->expiresAt, $valid->entries, null, $valid->authenticatedAt, $valid->secondFactor, $valid->actor);
        try {
            AuditLog::platformEntries($claim, 'audit.read');
            $this->fail('Erwartet: abgewiesen.');
        } catch (AssignmentRefused) {
        }
        $this->assertSame([], self::results('access.audit.viewed'));
        $this->assertStringNotContainsString('example.org', (string) json_encode(DB::table(SecurityLog::table())->pluck('details')->all()));
    }

    /** E47: Die Betriebsrolle, die Plattformrollen vergibt, liest das Protokoll nie, auch wenn das Manifest es ihr gibt. */
    public function test_operator_role_never_reads(): void
    {
        config(['eduksx.access.roles.platform_admin' => ['platform.manage', 'audit.read']]);

        $this->expectException(AssignmentRefused::class);
        try {
            AuditLog::platformEntries(self::claim('betrieb-1'), 'audit.read');
        } finally {
            $this->assertSame(['denied'], self::results('access.audit.viewed'));
        }
    }
}
