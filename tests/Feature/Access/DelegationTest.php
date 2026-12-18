<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * Sensible Zuweisungen aus der Zuordnung und Delegation durch die Inhaberin bzw. den Inhaber
 * (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang», «Vergabe und Delegation»; E30, E43, E73, R7, R36; Etappe 2b, #156).
 * Jeder Test nennt die Regel, die er belegt (R35). Nur erfundene Referenzen.
 */
final class DelegationTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private string $source;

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
            'abilities' => [
                'pupils.read' => self::ability('Lernende lesen'),
                'pupils.contact' => self::ability('Erziehungsberechtigte kontaktieren', ['inheritable' => false, 'delegable' => false]),
                'reports.read' => self::ability('Berichte lesen', ['inheritable' => false, 'approval' => true]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'class_teacher' => ['pupils.contact'], 'counsellor' => ['reports.read']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'pedagogy.class_teacher' => ['class_teacher'], 'pedagogy.principal' => ['counsellor']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        // Ausgangslage: zwei Organisations-Admins, eine Klassenlehrperson der 3a bis Ende Schuljahr
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        Assignments::request(self::assignment(['subject' => 'konto-2', 'functionRole' => 'org_admin', 'scopes' => ['organization' => self::ORG], 'validUntil' => null]), 'konto-1');
        $this->source = Assignments::request(self::assignment(), 'konto-1');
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

    private static function time(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time);
    }

    private function delegation(string $to = 'konto-19'): string
    {
        return Assignments::delegate($this->source, $to, self::time('2026-12-18T00:00:00Z'), self::time('2027-02-01T00:00:00Z'), 'konto-17');
    }

    private static function allowed(string $subject, string $ability): bool
    {
        return AccessCheck::decide(LocalClaim::forAccount(self::ORG, $subject), new AccessRequest($ability, self::ORG, ['class' => ['class-3a']]))->allowed;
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

    /** E37, E43: Gibt die Zuordnung der Rolle ein Recht mit Freigabe, ist die Zuweisung von selbst ein Vier-Augen-Antrag. */
    public function test_sensitivity_comes_from_the_mapping(): void
    {
        $principal = Assignments::request(self::assignment(['subject' => 'konto-20', 'functionRole' => 'pedagogy.principal', 'scopes' => ['site' => 'site-nord'], 'validUntil' => null]), 'konto-1');

        $this->assertSame(Assignments::REQUESTED, Assignments::state($principal));
        $this->assertSame(Assignments::ACTIVE, Assignments::state($this->source));   // Klassenlehrperson: kein solches Recht
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($principal, 'konto-1')));
        Assignments::approve($principal, 'konto-2');
        $this->assertSame(Assignments::ACTIVE, Assignments::state($principal));
    }

    /** R12, E30, E73, R32: Eine Delegation ist ein Antrag und gilt erst nach der Bestätigung einer zweiten Person mit `access.delegations.manage`. */
    public function test_delegation_needs_confirmation(): void
    {
        $id = $this->delegation();

        $this->assertSame(Assignments::REQUESTED, Assignments::state($id));
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-19'));
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-17')));   // delegierende Person
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-19')));   // begünstigte Person
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-21')));   // ohne Recht

        Assignments::approve($id, 'konto-1');

        $this->assertSame([$id], array_keys(Assignments::effective(self::ORG, 'konto-19')));
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-17'));   // die vertretene Person behält ihre Rolle
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.delegation.requested')->count());
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.delegation.approved')->count());
    }

    /** R36, R7: Die Delegation gibt nur delegierbare Rechte weiter; nicht delegierbare bleiben bei der Inhaberin bzw. beim Inhaber. */
    public function test_delegation_passes_only_delegable_rights(): void
    {
        Assignments::approve($this->delegation(), 'konto-1');

        $this->assertTrue(self::allowed('konto-17', 'pupils.read'));
        $this->assertTrue(self::allowed('konto-17', 'pupils.contact'));
        $this->assertTrue(self::allowed('konto-19', 'pupils.read'));
        $this->assertFalse(self::allowed('konto-19', 'pupils.contact'));
        $entries = LocalClaim::forAccount(self::ORG, 'konto-19')->entries;
        $this->assertNotSame([], $entries);
        foreach ($entries as $entry) {
            $this->assertTrue($entry->delegated);
            $this->assertSame($this->source, $entry->delegatedFrom);
        }
    }

    /** R7, R36: nur die eigene, wirksame Zuweisung, in ihrer Laufzeit, nie an sich selbst, nie weiter und nur mit delegierbarem Recht. */
    public function test_delegation_stays_within_the_source(): void
    {
        $from = self::time('2026-12-18T00:00:00Z');
        $until = self::time('2027-02-01T00:00:00Z');
        $admin = (string) DB::table('access_assignments')->where('subject', 'konto-1')->value('id');

        $this->assertNotSame([], self::refused(fn () => Assignments::delegate($this->source, 'konto-19', $from, $until, 'konto-2')));   // fremde Zuweisung
        $this->assertNotSame([], self::refused(fn () => Assignments::delegate($this->source, 'konto-17', $from, $until, 'konto-17')));   // an sich selbst
        $this->assertNotSame([], self::refused(fn () => Assignments::delegate($this->source, 'konto-19', $from, self::time('2027-08-02T00:00:00Z'), 'konto-17')));
        $this->assertNotSame([], self::refused(fn () => Assignments::delegate($this->source, 'konto-19', self::time('2026-08-01T00:00:00Z'), $until, 'konto-17')));
        $this->assertNotSame([], self::refused(fn () => Assignments::delegate($this->source, 'konto-19', self::time('2026-09-01T00:00:00Z'), self::time('2026-10-01T00:00:00Z'), 'konto-17')));   // schon vorbei
        $this->assertNotSame([], self::refused(fn () => Assignments::delegate($this->source, 'vorname.name@schule.example', $from, $until, 'konto-17')));
        $this->assertNotSame([], self::refused(fn () => Assignments::delegate($admin, 'konto-19', $from, $until, 'konto-1')));   // kein delegierbares Recht
        $this->assertNotSame([], self::refused(fn () => Assignments::delegate('keine-uuid', 'konto-19', $from, $until, 'konto-17')));

        $id = $this->delegation();
        Assignments::approve($id, 'konto-1');
        $this->assertNotSame([], self::refused(fn () => Assignments::delegate($id, 'konto-22', $from, $until, 'konto-19')));   // keine Weiterdelegation

        Assignments::suspend($this->source, 'konto-1');
        $this->assertNotSame([], self::refused(fn () => $this->delegation('konto-23')));   // Quelle gesperrt
        $this->assertSame(1, DB::table('access_assignments')->whereNotNull('delegated_from')->count());
    }

    /** R36, R37: Die Delegation gilt nur, solange die Quellzuweisung gilt; mit dem Entzug der Quelle endet sie. */
    public function test_delegation_ends_with_the_source(): void
    {
        $id = $this->delegation();
        Assignments::approve($id, 'konto-1');
        $open = $this->delegation('konto-24');

        Assignments::suspend($this->source, 'konto-1');
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-19'));
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($open, 'konto-1')));   // Quelle nicht wirksam
        Assignments::resume($this->source, 'konto-2');
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-19'));

        AccessLocks::suspendAccount(self::ORG, 'konto-17', 'konto-1');
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-19'));
        AccessLocks::resumeAccount(self::ORG, 'konto-17', 'konto-2');
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-19'));

        Assignments::revoke($this->source, 'konto-1');
        $this->assertSame(Assignments::REVOKED, Assignments::state($id));
        $this->assertSame(Assignments::REJECTED, Assignments::state($open));
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-19'));
        $this->assertSame(2, DB::table('security_events')->where('action', 'access.delegation.ended')->count());
    }

    /** E30: Die eigene Delegation beendet die Inhaberin bzw. der Inhaber selbst; die vertretende Person kann sie nicht entziehen, aber ablehnen. */
    public function test_holder_ends_own_delegation(): void
    {
        $id = $this->delegation();
        Assignments::approve($id, 'konto-1');

        $this->assertNotSame([], self::refused(fn () => Assignments::revoke($id, 'konto-19')));
        Assignments::revoke($id, 'konto-17');
        $this->assertSame(Assignments::REVOKED, Assignments::state($id));
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-17'));

        $second = $this->delegation();
        Assignments::reject($second, 'konto-19');
        $this->assertSame(Assignments::REJECTED, Assignments::state($second));
    }

    /** E30, E43: Die Delegation einer sensiblen Rolle bleibt Antrag, bis eine unabhängige zweite Person sie genehmigt. */
    public function test_sensitive_delegation_needs_approval(): void
    {
        $principal = Assignments::request(self::assignment(['subject' => 'konto-20', 'functionRole' => 'pedagogy.principal', 'scopes' => ['site' => 'site-nord'], 'validUntil' => null]), 'konto-1');
        Assignments::approve($principal, 'konto-2');

        $id = Assignments::delegate($principal, 'konto-25', self::time('2026-12-18T00:00:00Z'), self::time('2027-02-01T00:00:00Z'), 'konto-20');

        $this->assertTrue((bool) DB::table('access_assignments')->where('id', $id)->value('sensitive'));
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-25'));
        Assignments::approve($id, 'konto-2');
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-25'));
    }
}
