<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\LastOrgAdminSuspended;
use EduKSX\Core\Data\CoreDescriptions;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use Throwable;

/**
 * Lokale Zuweisungen (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang», «Funktionstrennung»; Etappe 2b, #156). Jeder
 * Test nennt die Regel, die er belegt (R35). Nur erfundene Referenzen.
 */
final class AssignmentsTest extends TestCase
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
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        // Ausgangslage: zwei Organisations-Admins (konto-1 vergibt, konto-2 genehmigt)
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        self::admin('konto-2');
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
            'actor' => 'person', 'subject' => 'konto-17', 'organizationId' => self::ORG, 'functionRole' => 'pedagogy.principal',
            'moduleRoles' => [], 'scopes' => ['site' => 'site-nord'], 'validFrom' => new DateTimeImmutable('2026-08-17T00:00:00Z'),
            'validUntil' => null, 'basis' => null, 'substituteFor' => null, 'delegatedFrom' => null,
        ], ...$override];

        return new Assignment(...$values);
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

    private static function admin(string $subject, string $grantor = 'konto-1', string $organization = self::ORG): string
    {
        return self::role($subject, 'org_admin', $grantor, $organization);
    }

    /** Organisationsweite Rolle ohne zweite Person vergeben. */
    private static function role(string $subject, string $role, string $grantor = 'konto-1', string $organization = self::ORG): string
    {
        return self::approved(Assignments::request(self::assignment(['subject' => $subject, 'functionRole' => $role, 'organizationId' => $organization,
            'scopes' => ['organization' => $organization]]), $grantor), $role, 'konto-2', 'konto-51');
    }

    /** R1, R17: Eine zulässige Zuweisung durch eine andere Person ist sofort wirksam und kommt unverändert zurück. */
    public function test_plain_assignment_is_effective(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1');

        $this->assertSame(Assignments::ACTIVE, Assignments::state($id));
        $effective = Assignments::effective(self::ORG, 'konto-17');
        $this->assertSame([$id], array_keys($effective));
        $this->assertSame('pedagogy.principal', $effective[$id]->functionRole);
        $this->assertSame(['site' => 'site-nord'], $effective[$id]->scopes);
        $this->assertSame([], Assignments::effective(self::OTHER, 'konto-17'));   // R22: nur in der Zielorganisation
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-18'));
        $this->assertEquals(self::assignment(['heldSince' => new DateTimeImmutable(CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'), new DateTimeZone('UTC'))]), Assignments::find($id));
    }

    /** R34: Eine unzulässige Zuweisung wird abgewiesen und nicht gespeichert. */
    public function test_invalid_assignment_is_refused(): void
    {
        $before = DB::table('access_assignments')->count();
        $this->assertNotSame([], self::refused(fn () => Assignments::request(self::assignment(['scopes' => []]), 'konto-1')));
        $this->assertNotSame([], self::refused(fn () => Assignments::request(self::assignment(), 'vorname.name@schule.example')));
        $this->assertNotSame([], self::refused(fn () => Assignments::request(self::assignment(['delegatedFrom' => self::OTHER, 'validUntil' => new DateTimeImmutable('2027-08-01T00:00:00Z')]), 'konto-1')));
        $this->assertSame($before, DB::table('access_assignments')->count());
    }

    /** E49: Eine Zuweisung im Bereich `provider` ohne Grundlage wird abgewiesen, mit Grundlage angenommen. */
    public function test_basis_is_required_for_providers(): void
    {
        $role = ['functionRole' => 'provider.it_support', 'validUntil' => new DateTimeImmutable('2027-08-01T00:00:00Z')];

        $this->assertNotSame([], self::refused(fn () => Assignments::request(self::assignment($role), 'konto-1')));
        $id = Assignments::request(self::assignment([...$role, 'basis' => 'Vertrag 2026-014']), 'konto-1');
        $this->assertSame(Assignments::ACTIVE, Assignments::state($id));
    }

    /** E36, R6: Wer sich selbst eine Rolle gibt, erhält nur einen Antrag; wirksam wird er erst mit einer zweiten Person. */
    public function test_own_assignment_needs_a_second_person(): void
    {
        $id = Assignments::request(self::assignment(['subject' => 'konto-1']), 'konto-1');

        $this->assertSame(Assignments::REQUESTED, Assignments::state($id));
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-1'));
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-1')));   // R32
        $this->assertSame(Assignments::REQUESTED, Assignments::state($id));

        Assignments::approve($id, 'konto-2');
        $this->assertSame(Assignments::ACTIVE, Assignments::state($id));
        $this->assertCount(2, Assignments::effective(self::ORG, 'konto-1'));
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-3')));   // nicht mehr offen
    }

    /** E43, R32, E67: Eine sensible Zuweisung braucht eine zweite Person; nie die antragstellende oder begünstigte. */
    public function test_sensitive_assignment_needs_independent_approval(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1', sensitive: true);

        $this->assertSame(Assignments::REQUESTED, Assignments::state($id));
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-17'));
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-1')));
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-17')));
        Assignments::approve($id, 'konto-2');
        $this->assertSame(Assignments::ACTIVE, Assignments::state($id));
    }

    /** R12, E26: Eine Stellvertretung ist eine befristete Zuweisung durch die Vergabestelle; bei einer sensiblen genehmigt eine zweite Person, nie die vertretene. */
    public function test_substituted_person_does_not_approve(): void
    {
        $id = Assignments::request(self::assignment(['substituteFor' => 'konto-9', 'validUntil' => new DateTimeImmutable('2027-02-01T00:00:00Z')]), 'konto-1', sensitive: true);

        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-9')));
        Assignments::approve($id, 'konto-2');
        $this->assertSame(Assignments::ACTIVE, Assignments::state($id));
    }

    /** E36: Ein Servicekonto erfasst nur die Systemadministration, und es wird nie ohne Freigabe der ADV wirksam. */
    public function test_service_account_always_needs_approval(): void
    {
        $service = self::assignment(['actor' => 'service', 'subject' => 'dienst-export', 'functionRole' => null, 'moduleRoles' => ['reader'],
            'scopes' => ['organization' => self::ORG], 'validUntil' => new DateTimeImmutable('2027-08-01T00:00:00Z'), 'basis' => 'Auftrag 2026-031']);
        self::role('konto-4', 'ict.system_admin');
        self::role('konto-5', 'governance.data_owner');
        $this->assertNotSame([], self::refused(fn () => Assignments::request($service, 'konto-1')));   // nicht der Organisations-Admin
        $id = Assignments::request($service, 'konto-4');

        $this->assertSame(Assignments::REQUESTED, Assignments::state($id));
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-4')));
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-2')));   // nur die ADV gibt frei
        Assignments::approve($id, 'konto-5');
        $this->assertSame(['reader'], Assignments::effective(self::ORG, 'dienst-export')[$id]->moduleRoles);
    }

    /** Ein Antrag lässt sich ablehnen oder zurückziehen; danach wird er nie mehr wirksam. */
    public function test_request_can_be_rejected(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1', sensitive: true);
        $this->assertNotSame([], self::refused(fn () => Assignments::reject($id, 'konto-30')));   // Unbeteiligte ohne Recht
        Assignments::reject($id, 'konto-17');   // die begünstigte Person lehnt ab

        $this->assertSame(Assignments::REJECTED, Assignments::state($id));
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-2')));
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-17'));

        $own = Assignments::request(self::assignment(['subject' => 'konto-1']), 'konto-1');
        Assignments::reject($own, 'konto-1');   // zurückziehen
        $this->assertSame(Assignments::REJECTED, Assignments::state($own));
    }

    /** R9: Eine befristete Zuweisung beginnt und endet exakt (Beginn inklusiv, Ende exklusiv). */
    public function test_validity_is_exact(): void
    {
        $id = Assignments::request(self::assignment(['validFrom' => new DateTimeImmutable('2026-12-18T09:00:00Z'), 'validUntil' => new DateTimeImmutable('2026-12-18T10:00:00Z')]), 'konto-1');

        $this->assertSame([], Assignments::effective(self::ORG, 'konto-17'));
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-17', new DateTimeImmutable('2026-12-18T09:00:00Z')));
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-17', new DateTimeImmutable('2026-12-18T09:59:59Z')));
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-17', new DateTimeImmutable('2026-12-18T10:00:00Z')));
        $this->assertSame(Assignments::ACTIVE, Assignments::state($id));
    }

    /** Ein Antrag, dessen Gültigkeit schon abgelaufen ist, lässt sich nicht mehr genehmigen. */
    public function test_expired_request_is_not_approved(): void
    {
        $id = Assignments::request(self::assignment(['validUntil' => new DateTimeImmutable('2026-12-18T09:00:00Z')]), 'konto-1', sensitive: true);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T09:00:00Z'));

        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-2')));
    }

    /** E47, R25: Kontrolle und Verwaltung liegen nie bei derselben Person, in beiden Richtungen und auch bei der Genehmigung. */
    public function test_governance_and_administration_exclude_each_other(): void
    {
        self::admin('konto-17');
        $officer = ['functionRole' => 'governance.data_protection_officer', 'scopes' => ['organization' => self::ORG]];
        $this->assertNotSame([], self::refused(fn () => Assignments::request(self::assignment($officer), 'konto-1')));

        self::approved(Assignments::request(self::assignment([...$officer, 'subject' => 'konto-20']), 'konto-1'), 'governance.data_protection_officer', 'konto-2', 'konto-51');   // HI4: erst mit zweiter Person wirksam
        $this->assertNotSame([], self::refused(fn () => self::admin('konto-20')));
        Assignments::installFirstAdmin(self::OTHER, 'konto-60');
        $this->assertSame(Assignments::ACTIVE, Assignments::state(self::admin('konto-20', 'konto-60', self::OTHER)));   // je Organisation

        // zwei offene Anträge: der zweite scheitert bei der Genehmigung am inzwischen wirksamen ersten
        $first = Assignments::request(self::assignment([...$officer, 'subject' => 'konto-30']), 'konto-1', sensitive: true);
        $second = Assignments::request(self::assignment(['subject' => 'konto-30', 'functionRole' => 'org_admin', 'scopes' => ['organization' => self::ORG]]), 'konto-1', sensitive: true);
        Assignments::approve($first, 'konto-2');
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($second, 'konto-2')));
    }

    /** F13: Die Rolle für Auskunftsbegehren gibt es nur zusätzlich zu einer Rolle der Schulverwaltung; diese bleibt, solange jene besteht. */
    public function test_subject_access_depends_on_administration(): void
    {
        $access = ['functionRole' => 'governance.subject_access', 'scopes' => ['organization' => self::ORG]];
        $this->assertNotSame([], self::refused(fn () => Assignments::request(self::assignment($access), 'konto-1')));

        $clerk = Assignments::request(self::assignment(['functionRole' => 'administration.clerk']), 'konto-1');
        $id = Assignments::request(self::assignment($access), 'konto-1');
        $this->assertNotSame([], self::refused(fn () => Assignments::revoke($clerk, 'konto-1')));
        Assignments::revoke($id, 'konto-1');
        Assignments::revoke($clerk, 'konto-1');
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-17'));
    }

    /** R37: Eine Sperre wirkt sofort und steht im Sperrstand; entsperren darf nie die begünstigte Person. */
    public function test_suspend_and_resume(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1');
        $other = Assignments::request(self::assignment(['functionRole' => 'administration.clerk']), 'konto-1');
        Assignments::suspend($id, 'konto-1');

        $this->assertSame(Assignments::SUSPENDED, Assignments::state($id));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ASSIGNMENT, $id));
        $this->assertSame([$other], array_keys(Assignments::effective(self::ORG, 'konto-17')));   // unabhängige Zuweisung bleibt
        $this->assertNotSame([], self::refused(fn () => Assignments::resume($id, 'konto-17')));
        $this->assertNotSame([], self::refused(fn () => Assignments::suspend($id, 'konto-1')));

        Assignments::resume($id, 'konto-2');
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ASSIGNMENT, $id));
        $this->assertCount(2, Assignments::effective(self::ORG, 'konto-17'));
    }

    /** R37: Ein gesperrtes Konto und eine gesperrte Rolle machen die Zuweisung unwirksam, ohne sie zu ändern. */
    public function test_locked_account_or_role_has_no_effective_assignment(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1');
        AccessState::record(self::ORG, AccessState::ROLE, 'locked', 'pedagogy.principal');
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-17'));
        AccessState::record(self::ORG, AccessState::ROLE, 'unlocked', 'pedagogy.principal');
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-17'));

        AccessState::record(self::ORG, AccessState::ACCOUNT, 'locked', 'konto-17');
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-17'));
        $this->assertSame(Assignments::ACTIVE, Assignments::state($id));
    }

    /** R37: Ein Entzug ist endgültig und steht im Sperrstand. */
    public function test_revoke_is_final(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1');
        Assignments::revoke($id, 'konto-1');

        $this->assertSame(Assignments::REVOKED, Assignments::state($id));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ASSIGNMENT, $id));
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-17'));
        $this->assertNotSame([], self::refused(fn () => Assignments::resume($id, 'konto-2')));
        $this->assertNotSame([], self::refused(fn () => Assignments::revoke($id, 'konto-1')));
    }

    /** E37: Die letzte wirksame Zuweisung des Organisations-Admins lässt sich nicht entziehen; mit einer zweiten schon. */
    public function test_last_org_admin_is_protected(): void
    {
        $first = Assignments::installFirstAdmin(self::OTHER, 'konto-50');
        $this->assertNotSame([], self::refused(fn () => Assignments::revoke($first, 'konto-50')));

        $second = self::admin('konto-51', 'konto-50', self::OTHER);
        AccessState::record(self::OTHER, AccessState::ACCOUNT, 'locked', 'konto-51');
        $this->assertNotSame([], self::refused(fn () => Assignments::revoke($first, 'konto-50')));   // gesperrtes Konto zählt nicht
        AccessState::record(self::OTHER, AccessState::ACCOUNT, 'unlocked', 'konto-51');

        Assignments::revoke($first, 'konto-51');
        $this->assertNotSame([], self::refused(fn () => Assignments::revoke($second, 'konto-51')));
        $this->assertSame(Assignments::ACTIVE, Assignments::state($second));
    }

    /** E69, R37: Auch der letzte Organisations-Admin lässt sich sofort sperren; das wird gemeldet, entsperren darf nur eine zweite Person mit dem Recht. */
    public function test_last_org_admin_can_be_suspended_with_notice(): void
    {
        Event::fake([LastOrgAdminSuspended::class]);
        $first = Assignments::installFirstAdmin(self::OTHER, 'konto-50');
        $second = self::admin('konto-51', 'konto-50', self::OTHER);
        self::role('konto-52', 'governance.security_officer', 'konto-50', self::OTHER);

        Assignments::suspend($first, 'konto-51');
        Event::assertNotDispatched(LastOrgAdminSuspended::class);   // es gibt noch einen zweiten

        Assignments::suspend($second, 'konto-52');
        Event::assertDispatched(LastOrgAdminSuspended::class, fn (LastOrgAdminSuspended $e): bool => $e->organizationId === self::OTHER && $e->assignmentId === $second);
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.assignment.last_admin_suspended')->count());
        $this->assertNotSame([], self::refused(fn () => Assignments::resume($second, 'konto-51')));
        $this->assertNotSame([], self::refused(fn () => Assignments::resume($second, 'konto-50')));   // selbst gesperrt: kein Recht mehr
        Assignments::resume($second, 'konto-52');
        $this->assertCount(1, Assignments::effective(self::OTHER, 'konto-51'));
    }

    /** E72: Sind alle Organisations-Admins gesperrt, entsperrt das Schulpräsidium; sperren darf es damit nicht. */
    public function test_president_resumes_suspended_admin(): void
    {
        $first = Assignments::installFirstAdmin(self::OTHER, 'konto-50');
        self::role('konto-53', 'board.president', 'konto-50', self::OTHER);
        $teacher = Assignments::request(self::assignment(['organizationId' => self::OTHER]), 'konto-50');
        Assignments::suspend($teacher, 'konto-50');
        Assignments::suspend($first, 'konto-50');

        $this->assertNotSame([], self::refused(fn () => Assignments::resume($teacher, 'konto-53')));   // nur Organisations-Admins
        $this->assertNotSame([], self::refused(fn () => Assignments::resume($first, 'konto-6')));      // ohne Rolle in dieser Organisation
        Assignments::resume($first, 'konto-53');
        $this->assertSame(Assignments::ACTIVE, Assignments::state($first));
        $this->assertNotSame([], self::refused(fn () => Assignments::suspend($first, 'konto-53')));
    }

    /** E72: Letzter Weg ist der Befehl des Betriebs mit Auftragsreferenz, nur ohne wirksamen Organisations-Admin, protokolliert. */
    public function test_operator_resumes_by_order(): void
    {
        $first = Assignments::installFirstAdmin(self::OTHER, 'konto-50');
        $second = self::admin('konto-51', 'konto-50', self::OTHER);
        Assignments::suspend($first, 'konto-51');

        $this->twoPeople('eduksx:admin-entsperren', ['zuweisung' => $first, '--auftrag' => 'SP-2026/118'])->assertFailed();   // es gibt noch einen
        Assignments::suspend($second, 'konto-51');
        $this->artisan('eduksx:admin-entsperren', ['zuweisung' => $first])->assertFailed();   // ohne Auftrag
        $this->assertNotSame([], self::refused(fn () => Assignments::resumeByOrder($first, 'Auftrag von vorname.name@schule.example')));
        $this->assertSame(Assignments::SUSPENDED, Assignments::state($first));

        $this->twoPeople('eduksx:admin-entsperren', ['zuweisung' => $first, '--auftrag' => 'SP-2026/118'])->assertSuccessful();
        $this->assertSame(Assignments::ACTIVE, Assignments::state($first));
        $this->assertFalse(AccessState::isBlocked(self::OTHER, AccessState::ASSIGNMENT, $first));
        $event = DB::table('security_events')->where('action', 'access.assignment.resumed_by_order')->first();
        $this->assertNotNull($event);
        $this->assertSame('SP-2026/118', $event->reason);
        $this->assertSame('system', $event->actor_type);

        $teacher = Assignments::request(self::assignment(['organizationId' => self::OTHER]), 'konto-50');
        Assignments::suspend($teacher, 'konto-50');
        $this->assertNotSame([], self::refused(fn () => Assignments::resumeByOrder($teacher, 'SP-2026/119')));   // nur Organisations-Admins
    }

    /** R26: Ohne das Recht der Rechteverwaltung und die Befugnis für Organisation und Geltungsbereich geht kein Schritt. */
    public function test_steps_need_right_and_authority(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1');
        $open = Assignments::request(self::assignment(['subject' => 'konto-18']), 'konto-1', sensitive: true);
        self::role('konto-6', 'board.president');
        self::role('konto-7', 'governance.security_officer');
        Assignments::installFirstAdmin(self::OTHER, 'konto-60');

        foreach (['konto-17', 'konto-6', 'konto-7', 'konto-60'] as $by) {   // ohne Rolle, nur Genehmigung, nur Kontrolle, fremde Organisation
            $this->assertNotSame([], self::refused(fn () => Assignments::request(self::assignment(['subject' => 'konto-19']), $by)), $by);
            $this->assertNotSame([], self::refused(fn () => Assignments::revoke($id, $by)), $by);
        }
        foreach (['konto-17', 'konto-6', 'konto-60'] as $by) {
            $this->assertNotSame([], self::refused(fn () => Assignments::suspend($id, $by)), $by);
        }
        foreach (['konto-17', 'konto-7', 'konto-60'] as $by) {
            $this->assertNotSame([], self::refused(fn () => Assignments::approve($open, $by)), $by);
        }

        Assignments::suspend($id, 'konto-7');    // ISV sperrt bei einem Sicherheitsvorfall (E27)
        Assignments::approve($open, 'konto-6');  // Schulpräsidium genehmigt (E26)
        $this->assertSame(Assignments::SUSPENDED, Assignments::state($id));
        $this->assertSame(Assignments::ACTIVE, Assignments::state($open));
    }

    /** R6: Wer vergibt, hat das Recht verloren, sobald die eigene Zuweisung gesperrt ist oder abläuft. */
    public function test_authority_ends_with_own_assignment(): void
    {
        $admin = (string) DB::table('access_assignments')->where('subject', 'konto-2')->value('id');
        Assignments::suspend($admin, 'konto-1');

        $this->assertNotSame([], self::refused(fn () => Assignments::request(self::assignment(), 'konto-2')));
        Assignments::resume($admin, 'konto-1');
        $this->assertSame(Assignments::ACTIVE, Assignments::state(Assignments::request(self::assignment(), 'konto-2')));
    }

    /** E25, E54: Den ersten Organisations-Admin setzt die Installation, jeden weiteren die Schule selbst. */
    public function test_first_admin_is_installed_once(): void
    {
        $this->assertNotSame([], self::refused(fn () => Assignments::installFirstAdmin(self::ORG, 'konto-40')));
        $this->assertNotSame([], self::refused(fn () => Assignments::installFirstAdmin(self::OTHER, 'vorname.name@schule.example')));

        $this->artisan('eduksx:erster-admin', ['organisation' => self::OTHER, 'konto' => 'konto-60'])->assertFailed();   // ohne Auftrag
        $this->artisan('eduksx:erster-admin', ['organisation' => self::OTHER, 'konto' => 'konto-60', '--auftrag' => 'Auftrag von vorname.name@schule.example', '--kuerzel' => 'ab'])->assertFailed();
        // F85 b, #365: ohne Leerzeichen und mit Ziffer, damit kein Name hineinpasst
        foreach (['Anna Muster', 'SP 2026 101', 'Muster'] as $reference) {
            $this->artisan('eduksx:erster-admin', ['organisation' => self::OTHER, 'konto' => 'konto-60', '--auftrag' => $reference, '--kuerzel' => 'ab'])->expectsOutputToContain('ohne Leerzeichen')->assertFailed();
        }
        $this->assertSame([], Assignments::effective(self::OTHER, 'konto-60'));
        $this->artisan('eduksx:erster-admin', ['organisation' => self::OTHER, 'konto' => 'konto-60', '--auftrag' => 'SP-2026/101', '--kuerzel' => 'ab'])->assertSuccessful();
        $this->assertSame(['organization' => self::OTHER], array_values(Assignments::effective(self::OTHER, 'konto-60'))[0]->scopes);
        $this->artisan('eduksx:erster-admin', ['organisation' => self::OTHER, 'konto' => 'konto-61', '--auftrag' => 'SP-2026/102', '--kuerzel' => 'ab'])->assertFailed();
        $this->assertSame([], Assignments::effective(self::OTHER, 'konto-61'));
        $events = DB::table('security_events')->where('action', 'access.assignment.installed')->where('organization_id', self::OTHER)->get();
        $this->assertCount(1, $events);
        $this->assertSame('SP-2026/101', $events[0]->reason);
    }

    /** Jeder Schritt steht im Sicherheitsprotokoll, nur mit der ID der Zuweisung – ohne Rolle, Konto der Zielperson oder Grundlage. */
    public function test_steps_are_logged_without_content(): void
    {
        $id = Assignments::request(self::assignment(['functionRole' => 'provider.it_support', 'basis' => 'Vertrag 2026-014',
            'validUntil' => new DateTimeImmutable('2027-08-01T00:00:00Z')]), 'konto-1', sensitive: true);
        Assignments::approve($id, 'konto-2');
        Assignments::suspend($id, 'konto-2');
        Assignments::resume($id, 'konto-2');
        Assignments::revoke($id, 'konto-2');

        $events = DB::table('security_events')->orderBy('id')->get()->filter(fn (object $e): bool => str_contains((string) $e->details, $id))->values();
        $this->assertSame(['access.assignment.requested', 'access.assignment.approved', 'access.assignment.suspended',
            'access.assignment.resumed', 'access.assignment.revoked'], $events->pluck('action')->all());
        foreach ($events as $event) {
            $this->assertSame(self::ORG, $event->organization_id);
            $this->assertStringContainsString($id, (string) $event->details);
            $this->assertStringNotContainsString('konto-17', (string) $event->details);
            $this->assertStringNotContainsString('provider', (string) $event->details);
            $this->assertStringNotContainsString('Vertrag', (string) $event->details);
        }
    }

    /** Die Datenbank hält die Kernregeln selbst: keine Selbstgenehmigung, keine wirksame sensible Zuweisung ohne zweite Person. */
    public function test_database_enforces_four_eyes(): void
    {
        $own = Assignments::request(self::assignment(['subject' => 'konto-1']), 'konto-1');
        $sensitive = Assignments::request(self::assignment(['subject' => 'konto-18']), 'konto-1', sensitive: true);

        foreach ([
            [$own, ['state' => 'active']],
            [$own, ['state' => 'active', 'decided_by_id' => 'konto-1', 'decided_at' => '2026-12-18 08:00:00']],
            [$sensitive, ['state' => 'active']],
            [$sensitive, ['state' => 'active', 'decided_by_id' => 'konto-1', 'decided_at' => '2026-12-18 08:00:00']],
            [$sensitive, ['state' => 'unbekannt']],
            [$sensitive, ['state' => 'revoked']],
        ] as [$id, $update]) {
            try {
                DB::transaction(fn () => DB::table('access_assignments')->where('id', $id)->update($update));
                $this->fail('Die Datenbank hat eine unzulässige Änderung angenommen.');
            } catch (Throwable $e) {
                $this->assertNotInstanceOf(AssertionFailedError::class, $e);
            }
        }
    }

    /** E72: Solange ein anderer Organisations-Admin wirksam ist, entsperrt das Schulpräsidium nicht. */
    public function test_president_only_acts_without_effective_admin(): void
    {
        $first = Assignments::installFirstAdmin(self::OTHER, 'konto-50');
        $second = self::admin('konto-51', 'konto-50', self::OTHER);
        self::role('konto-52', 'governance.security_officer', 'konto-50', self::OTHER);
        self::role('konto-53', 'board.president', 'konto-50', self::OTHER);
        Assignments::suspend($first, 'konto-51');

        $this->assertNotSame([], self::refused(fn () => Assignments::resume($first, 'konto-53')));   // konto-51 ist wirksam
        Assignments::suspend($second, 'konto-52');
        Assignments::resume($first, 'konto-53');
        $this->assertSame(Assignments::ACTIVE, Assignments::state($first));
    }

    /** E37, R26: Eine Zuweisung mit engerem Geltungsbereich ersetzt keinen Organisations-Admin der ganzen Organisation. */
    public function test_narrow_admin_does_not_replace_the_last_admin(): void
    {
        $first = Assignments::installFirstAdmin(self::OTHER, 'konto-50');
        Assignments::request(self::assignment(['subject' => 'konto-51', 'functionRole' => 'org_admin', 'organizationId' => self::OTHER]), 'konto-50');

        $this->assertNotSame([], self::refused(fn () => Assignments::revoke($first, 'konto-50')));
        $this->assertSame(Assignments::ACTIVE, Assignments::state($first));
    }

    /** R37: Eine gesperrte Rolle nimmt keine neuen Zuweisungen an, auch keine Rolle darunter. */
    public function test_suspended_role_takes_no_new_assignments(): void
    {
        $open = Assignments::request(self::assignment(['subject' => 'konto-18']), 'konto-1', sensitive: true);
        AccessLocks::suspendRole(self::ORG, 'pedagogy.principal', 'konto-1');

        $this->assertNotSame([], self::refused(fn () => Assignments::request(self::assignment(), 'konto-1')));
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($open, 'konto-2')));
        AccessLocks::resumeRole(self::ORG, 'pedagogy.principal', 'konto-2');
        $this->assertSame(Assignments::ACTIVE, Assignments::state(Assignments::request(self::assignment(), 'konto-1')));
    }

    /** R26: Wer mit einer Zuweisung nichts zu tun hat, erfährt nicht, ob es sie gibt; ein Konto hat nur eine Schreibweise. */
    public function test_refusal_does_not_reveal_assignments(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1');
        Assignments::installFirstAdmin(self::OTHER, 'konto-60');
        $unknown = '0193a1b2-0000-7000-8000-0000000000ff';

        foreach (['konto-60', 'konto-99'] as $by) {   // fremde Organisation, ohne Rolle
            $missing = self::refused(fn () => Assignments::revoke($unknown, $by));
            $this->assertNotSame([], $missing);
            $this->assertSame($missing, self::refused(fn () => Assignments::revoke($id, $by)), $by);
            $this->assertSame($missing, self::refused(fn () => Assignments::resume($id, $by)), $by);
        }
        $this->assertNotSame([], self::refused(fn () => Assignments::request(self::assignment(['subject' => '0193A1B2-0000-7000-8000-00000000B001']), 'konto-1')));
        $this->assertNotSame([], self::refused(fn () => Assignments::revoke($id, '0193A1B2-0000-7000-8000-00000000B001')));
    }

    /** E40: Beendete Zuweisungen löscht der Core nach der Aufbewahrungsfrist; vermerkt wird nur die Anzahl. */
    public function test_ended_assignments_are_pruned_after_retention(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-1');
        $kept = Assignments::request(self::assignment(['subject' => 'konto-18']), 'konto-1');
        Assignments::revoke($id, 'konto-1');

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2031-12-17T08:00:00Z'));
        $this->assertSame(0, Assignments::prune());
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2031-12-19T08:00:00Z'));
        $this->assertSame(1, Assignments::prune());

        $this->assertNull(Assignments::state($id));
        $this->assertSame(Assignments::ACTIVE, Assignments::state($kept));
        $this->assertSame('{"count":1}', DB::table('security_events')->where('action', 'access.assignment.pruned')->value('details'));
        config(['eduksx.access_assignments.retention_years' => 0]);   // unzulässig: es gilt die Vorgabe
        $this->assertSame(0, Assignments::prune());
    }

    /** #678 (E2-3): Ein offener Antrag verfällt nach 30 Tagen, steht im Protokoll und ist nach weiteren 30 Tagen gelöscht. */
    public function test_open_request_expires_and_is_deleted(): void
    {
        $id = Assignments::request(self::assignment(['subject' => 'konto-1']), 'konto-1');
        $rejected = Assignments::request(self::assignment(['subject' => 'konto-1']), 'konto-1');
        Assignments::reject($rejected, 'konto-2');
        $active = Assignments::request(self::assignment(), 'konto-1');

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-17T07:59:59Z'));
        $this->assertSame(['expired' => 0, 'pruned' => 0], Assignments::expireRequests());
        $this->assertSame([$id], array_column(Assignments::pending(self::ORG, 'konto-2'), 'id'));

        // verfallen gilt sofort, auch vor dem täglichen Lauf
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-17T08:00:00Z'));
        $this->assertSame([], Assignments::pending(self::ORG, 'konto-2'));
        $this->assertStringContainsString('verfallen', implode(' ', self::refused(fn () => Assignments::approve($id, 'konto-2'))));
        $this->assertSame(['expired' => 1, 'pruned' => 0], Assignments::expireRequests());
        $this->assertSame(['expired' => 0, 'pruned' => 0], Assignments::expireRequests());
        $entry = DB::table('security_events')->where('action', 'access.assignment.request_expired')->sole();
        $this->assertSame([$id, self::ORG, 'system'], [$entry->target_id, $entry->organization_id, $entry->actor_type]);
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-2')));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-02-16T07:59:59Z'));
        $this->assertSame(0, Assignments::expireRequests()['pruned']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-02-16T08:00:00Z'));
        $this->artisan('eduksx:zuweisungen-pruefen')->expectsOutputToContain('Offene Anträge: verfallen 0, gelöscht 1.')->assertSuccessful();
        $this->assertNull(Assignments::state($id));
        $this->assertSame(Assignments::REJECTED, Assignments::state($rejected));   // abgelehnt: 5 Jahre (E40)
        $this->assertSame(Assignments::ACTIVE, Assignments::state($active));
    }

    /** E33: Ohne Sicherheitsprotokoll ändert der Baustein nichts. */
    public function test_without_security_log_nothing_changes(): void
    {
        Schema::drop('security_events');

        $this->expectException(LogicException::class);
        Assignments::request(self::assignment(), 'konto-1');
    }

    /** Mit Ident führt Ident die Zuweisungen: Der lokale Baustein verweigert dann jeden Schritt. */
    public function test_only_in_local_mode(): void
    {
        config(['eduksx.access_state.local' => false]);

        $this->expectException(LogicException::class);
        Assignments::request(self::assignment(), 'konto-1');
    }

    /** Tabelle nach den Datenbank-Standards: Hauptobjekt der Organisation, jede Spalte mit Datenklasse und Beschreibung. */
    public function test_table_conforms_to_standard(): void
    {
        $this->assertSame([], TableKinds::problems('access_assignments'));
        foreach (Schema::getColumnListing('access_assignments') as $column) {
            $this->assertTrue(DataClasses::has('access_assignments', $column), $column);
        }
        $this->assertArrayHasKey('access_assignments', CoreDescriptions::TABLES);
    }
}
