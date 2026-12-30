<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessLockRefused;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\LastOrgAdminSuspended;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LogicException;

/**
 * Rollen und Konten lokal sperren (docs/KONZEPT-ROLLEN.md «Lebenszyklus einer Rolle», R37; Etappe 2b, #156). Jeder
 * Test nennt die Regel, die er belegt (R35). Nur erfundene Referenzen.
 */
final class AccessLocksTest extends TestCase
{
    use ApprovesSecondPerson;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000a002';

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
        $app['config']->set('eduksx.access', [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => ['pupils.read' => [
                'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
                'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
                'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'level', 'class'],
                'label' => 'Lernende lesen',
            ]],
            'roles' => ['reader' => ['pupils.read']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'pedagogy.principal' => ['reader']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        // Ausgangslage: zwei Organisations-Admins, eine Klassenlehrperson, eine Schulleitung
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        self::role('konto-2', 'org_admin');
        Assignments::request(self::assignment(), 'konto-1');
        Assignments::request(self::assignment(['subject' => 'konto-18', 'functionRole' => 'pedagogy.principal', 'scopes' => ['site' => 'site-nord'], 'validUntil' => null]), 'konto-1');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $override */
    private static function assignment(array $override = []): Assignment
    {
        $values = [...[
            'actor' => 'person', 'subject' => 'konto-17', 'organizationId' => self::ORG, 'functionRole' => 'pedagogy.class_teacher',
            'moduleRoles' => [], 'scopes' => ['class' => 'class-3a'], 'validFrom' => new DateTimeImmutable('2026-08-17T00:00:00Z'),
            'validUntil' => new DateTimeImmutable('2027-08-01T00:00:00Z'), 'basis' => null, 'substituteFor' => null, 'delegatedFrom' => null,
        ], ...$override];

        return new Assignment(...$values);
    }

    private static function role(string $subject, string $role, string $grantor = 'konto-1', string $organization = self::ORG): string
    {
        return self::approved(Assignments::request(self::assignment(['subject' => $subject, 'functionRole' => $role, 'organizationId' => $organization,
            'scopes' => ['organization' => $organization], 'validUntil' => null]), $grantor), $role, 'konto-2');
    }

    /** @return list<string> */
    private static function refused(callable $step): array
    {
        try {
            // eigene Teiltransaktion: eine Ablehnung bricht unter PostgreSQL die Testtransaktion nicht ab
            DB::transaction($step);
        } catch (AccessLockRefused $e) {
            return $e->problems;
        }

        return [];
    }

    /** R28, R18: Die Deaktivierung des Moduls sperrt sofort jeden Zugriff der Organisation, auch mit einem schon ausgestellten Claim; Zuweisungen bleiben. */
    public function test_module_deactivation_blocks_all_access(): void
    {
        $issued = LocalClaim::forAccount(self::ORG, 'konto-17');
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendModule(self::ORG, 'konto-17')));
        $this->assertFalse(AccessLocks::moduleBlocked(self::ORG));

        AccessLocks::suspendModule(self::ORG, 'konto-1');

        $this->assertTrue(AccessLocks::moduleBlocked(self::ORG));
        $this->assertSame([], AccessState::allowed($issued));
        $this->assertSame([], AccessState::allowed(LocalClaim::forAccount(self::ORG, 'konto-17')));
        $this->assertNotSame([], Assignments::effective(self::ORG, 'konto-17'));   // nichts gelöscht, nichts entzogen
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendModule(self::ORG, 'konto-1')));

        AccessLocks::resumeModule(self::ORG, 'konto-1');

        $this->assertNotSame([], AccessState::allowed(LocalClaim::forAccount(self::ORG, 'konto-17')));
        $this->assertSame(['access.module.suspended', 'access.module.resumed'],
            DB::table('security_events')->where('action', 'like', 'access.module.%')->orderBy('id')->pluck('action')->all());
    }

    /** R37, «Lebenszyklus einer Rolle»: Die Sperre einer Rolle gilt sofort, auch für die Rollen darunter; unabhängige bleiben. */
    public function test_role_lock_covers_derived_roles(): void
    {
        $issued = LocalClaim::forAccount(self::ORG, 'konto-17');
        $this->assertNotSame([], AccessState::allowed($issued));

        AccessLocks::suspendRole(self::ORG, 'pedagogy.teacher', 'konto-1');

        $this->assertSame([], Assignments::effective(self::ORG, 'konto-17'));
        $this->assertSame([], LocalClaim::forAccount(self::ORG, 'konto-17')->entries);
        $this->assertSame([], AccessState::allowed($issued));   // auch der schon ausgestellte Claim
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-18'));   // Schulleitung hängt nicht an der Lehrperson
        $this->assertTrue(AccessLocks::roleBlocked(self::ORG, 'pedagogy.class_teacher'));
        $this->assertFalse(AccessLocks::roleBlocked(self::ORG, 'pedagogy.principal'));
        $this->assertFalse(AccessLocks::roleBlocked(self::OTHER, 'pedagogy.class_teacher'));   // R22: nur diese Organisation
    }

    /** R37: Entsperren ist kontrolliert; die Zuweisungen gelten danach unverändert wieder. */
    public function test_role_lock_is_reversible(): void
    {
        AccessLocks::suspendRole(self::ORG, 'pedagogy.teacher', 'konto-1');
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendRole(self::ORG, 'pedagogy.teacher', 'konto-2')));   // schon gesperrt
        $this->assertNotSame([], self::refused(fn () => AccessLocks::resumeRole(self::ORG, 'pedagogy.class_teacher', 'konto-2')));   // nicht eigens gesperrt

        AccessLocks::resumeRole(self::ORG, 'pedagogy.teacher', 'konto-2');

        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-17'));
        $this->assertNotSame([], LocalClaim::forAccount(self::ORG, 'konto-17')->entries);
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.role.suspended')->count());
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.role.resumed')->count());
    }

    /** R26, R32: Rollen sperrt nur, wer `access.roles.suspend` für die ganze Organisation hat; entsperren nie, wer selbst profitiert. */
    public function test_role_lock_needs_authority(): void
    {
        self::role('konto-30', 'governance.security_officer');
        self::role('konto-31', 'governance.data_owner');
        Assignments::installFirstAdmin(self::OTHER, 'konto-50');
        self::role('konto-32', 'governance.security_officer', 'konto-50', self::OTHER);

        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendRole(self::ORG, 'pedagogy.teacher', 'konto-17')));   // ohne Recht
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendRole(self::ORG, 'pedagogy.teacher', 'konto-31')));   // ADV sperrt nicht
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendRole(self::ORG, 'pedagogy.teacher', 'konto-32')));   // andere Organisation
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendRole(self::ORG, 'pedagogy.teacher', 'vorname.name@schule.example')));
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendRole(self::ORG, 'pedagogy.unknown', 'konto-1')));

        AccessLocks::suspendRole(self::ORG, 'governance.security_officer', 'konto-30');   // ISV sperrt, auch die eigene Rolle
        $this->assertNotSame([], self::refused(fn () => AccessLocks::resumeRole(self::ORG, 'governance.security_officer', 'konto-30')));   // gesperrt und begünstigt
        AccessLocks::resumeRole(self::ORG, 'governance.security_officer', 'konto-1');
        AccessLocks::suspendRole(self::ORG, 'governance', 'konto-1');
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendRole(self::ORG, 'pedagogy.teacher', 'konto-30')));   // eigene Rolle gesperrt: kein Recht mehr
    }

    /** F26: `org_admin` und die Einträge darüber lassen sich nicht als Rolle sperren. */
    public function test_org_admin_role_cannot_be_locked(): void
    {
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendRole(self::ORG, 'org_admin', 'konto-1')));
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendRole(self::ORG, 'person', 'konto-1')));
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendRole(self::ORG, 'root', 'konto-1')));
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-1'));
    }

    /** R37: Ein gesperrtes Konto hat sofort keine wirksame Zuweisung mehr und kann nichts vergeben; entsperrt gilt alles wieder. */
    public function test_account_lock_takes_effect_immediately(): void
    {
        $issued = LocalClaim::forAccount(self::ORG, 'konto-17');

        AccessLocks::suspendAccount(self::ORG, 'konto-17', 'konto-1');

        $this->assertSame([], Assignments::effective(self::ORG, 'konto-17'));
        $this->assertSame([], LocalClaim::forAccount(self::ORG, 'konto-17')->entries);
        $this->assertSame([], AccessState::allowed($issued));
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendAccount(self::ORG, 'konto-17', 'konto-2')));   // schon gesperrt
        $this->assertNotSame([], self::refused(fn () => AccessLocks::resumeAccount(self::ORG, 'konto-17', 'konto-17')));   // R32: nie selbst
        $this->assertNotSame([], self::refused(fn () => AccessLocks::resumeAccount(self::ORG, 'konto-17', 'konto-18')));   // ohne Recht
        $this->assertNotSame([], self::refused(fn () => AccessLocks::resumeAccount(self::ORG, 'konto-18', 'konto-1')));    // nicht gesperrt

        AccessLocks::resumeAccount(self::ORG, 'konto-17', 'konto-2');

        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-17'));
        $event = DB::table('security_events')->where('action', 'access.account.suspended')->first();
        $this->assertNotNull($event);
        $this->assertStringContainsString('konto-17', (string) $event->details);
    }

    /** R26: Konten sperrt nur, wer `access.assignments.suspend` für die ganze Organisation hat (F27). */
    public function test_account_lock_needs_authority(): void
    {
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendAccount(self::ORG, 'konto-17', 'konto-18')));
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendAccount(self::OTHER, 'konto-17', 'konto-1')));   // R22
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendAccount(self::ORG, 'vorname.name@schule.example', 'konto-1')));
        $this->assertNotSame([], self::refused(fn () => AccessLocks::suspendAccount('keine-uuid', 'konto-17', 'konto-1')));
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-17'));
    }

    /** E69, E72: Trifft die Kontosperre den letzten Organisations-Admin, wird das gemeldet; das Schulpräsidium oder der Betrieb entsperrt. */
    public function test_locking_the_last_admin_account_is_reported(): void
    {
        Event::fake([LastOrgAdminSuspended::class]);
        self::role('konto-53', 'board.president');

        AccessLocks::suspendAccount(self::ORG, 'konto-17', 'konto-1');
        AccessLocks::suspendAccount(self::ORG, 'konto-2', 'konto-1');
        Event::assertNotDispatched(LastOrgAdminSuspended::class);   // konto-1 ist noch wirksam
        AccessLocks::suspendAccount(self::ORG, 'konto-1', 'konto-1');
        Event::assertDispatched(LastOrgAdminSuspended::class, 1);
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.assignment.last_admin_suspended')->count());

        $this->assertNotSame([], self::refused(fn () => AccessLocks::resumeAccount(self::ORG, 'konto-17', 'konto-53')));   // nur Organisations-Admins
        $this->assertNotSame([], self::refused(fn () => AccessLocks::resumeAccount(self::ORG, 'konto-2', 'konto-53')));    // nur über die Seite «Schulpräsidium» (F130 c)
        $this->assertFalse(AccessLocks::resumeAdminAsAuthority(self::ORG, 'konto-17', 'konto-53'));
        $this->assertTrue(AccessLocks::resumeAdminAsAuthority(self::ORG, 'konto-2', 'konto-53'));
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-2'));

        AccessLocks::suspendAccount(self::ORG, 'konto-2', 'konto-2');
        $first = (string) DB::table('access_assignments')->where('subject', 'konto-1')->value('id');
        Assignments::resumeByOrder($first, 'SP-2027/004');   // letzter Weg: hebt auch die Kontosperre auf
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, 'konto-1'));
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-1'));
    }

    /** Mit Ident führt Ident die Sperren: Der lokale Baustein verweigert dann jeden Schritt. */
    public function test_only_in_local_mode(): void
    {
        config(['eduksx.access_state.local' => false]);

        $this->expectException(LogicException::class);
        AccessLocks::suspendRole(self::ORG, 'pedagogy.teacher', 'konto-1');
    }
}
