<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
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

    private static function admin(string $subject, string $grantor = 'konto-1'): string
    {
        return Assignments::request(self::assignment(['subject' => $subject, 'functionRole' => 'org_admin', 'scopes' => ['organization' => self::ORG]]), $grantor);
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
        $this->assertEquals(self::assignment(), Assignments::find($id));
    }

    /** R34: Eine unzulässige Zuweisung wird abgewiesen und nicht gespeichert. */
    public function test_invalid_assignment_is_refused(): void
    {
        $this->assertNotSame([], self::refused(fn () => Assignments::request(self::assignment(['scopes' => []]), 'konto-1')));
        $this->assertNotSame([], self::refused(fn () => Assignments::request(self::assignment(), 'vorname.name@schule.example')));
        $this->assertNotSame([], self::refused(fn () => Assignments::request(self::assignment(['delegatedFrom' => self::OTHER, 'validUntil' => new DateTimeImmutable('2027-08-01T00:00:00Z')]), 'konto-1')));
        $this->assertSame(0, DB::table('access_assignments')->count());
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
        $id = Assignments::request(self::assignment(), 'konto-17');

        $this->assertSame(Assignments::REQUESTED, Assignments::state($id));
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-17'));
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-17')));   // R32
        $this->assertSame(Assignments::REQUESTED, Assignments::state($id));

        Assignments::approve($id, 'konto-2');
        $this->assertSame(Assignments::ACTIVE, Assignments::state($id));
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-17'));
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

    /** E26: Bei einer Stellvertretung genehmigt auch die vertretene Person nicht. */
    public function test_substituted_person_does_not_approve(): void
    {
        $id = Assignments::request(self::assignment(['substituteFor' => 'konto-9', 'validUntil' => new DateTimeImmutable('2027-02-01T00:00:00Z')]), 'konto-1', sensitive: true);

        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-9')));
        Assignments::approve($id, 'konto-2');
        $this->assertSame(Assignments::ACTIVE, Assignments::state($id));
    }

    /** E36: Ein Servicekonto erhält Modulrollen nie ohne zweite Person; wer es erfasst, genehmigt nicht. */
    public function test_service_account_always_needs_approval(): void
    {
        $service = self::assignment(['actor' => 'service', 'subject' => 'dienst-export', 'functionRole' => null, 'moduleRoles' => ['reader'],
            'scopes' => ['organization' => self::ORG], 'validUntil' => new DateTimeImmutable('2027-08-01T00:00:00Z'), 'basis' => 'Auftrag 2026-031']);
        $id = Assignments::request($service, 'konto-1');

        $this->assertSame(Assignments::REQUESTED, Assignments::state($id));
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-1')));
        Assignments::approve($id, 'konto-2');
        $this->assertSame(['reader'], Assignments::effective(self::ORG, 'dienst-export')[$id]->moduleRoles);
    }

    /** Ein Antrag lässt sich ablehnen oder zurückziehen; danach wird er nie mehr wirksam. */
    public function test_request_can_be_rejected(): void
    {
        $id = Assignments::request(self::assignment(), 'konto-17');
        Assignments::reject($id, 'konto-17');

        $this->assertSame(Assignments::REJECTED, Assignments::state($id));
        $this->assertNotSame([], self::refused(fn () => Assignments::approve($id, 'konto-2')));
        $this->assertSame([], Assignments::effective(self::ORG, 'konto-17'));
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

        Assignments::request(self::assignment([...$officer, 'subject' => 'konto-20']), 'konto-1');
        $this->assertNotSame([], self::refused(fn () => self::admin('konto-20')));
        $this->assertSame(Assignments::ACTIVE, Assignments::state(Assignments::request(self::assignment([...$officer, 'subject' => 'konto-20', 'organizationId' => self::OTHER, 'scopes' => ['organization' => self::OTHER]]), 'konto-1')));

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
        $first = self::admin('konto-17');
        $this->assertNotSame([], self::refused(fn () => Assignments::revoke($first, 'konto-1')));

        $second = self::admin('konto-18');
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'locked', 'konto-18');
        $this->assertNotSame([], self::refused(fn () => Assignments::revoke($first, 'konto-1')));   // gesperrtes Konto zählt nicht
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'unlocked', 'konto-18');

        Assignments::revoke($first, 'konto-1');
        $this->assertNotSame([], self::refused(fn () => Assignments::revoke($second, 'konto-1')));
        $this->assertSame(Assignments::ACTIVE, Assignments::state($second));
    }

    /** E69, R37: Auch der letzte Organisations-Admin lässt sich sofort sperren; das wird gemeldet, entsperren darf nur eine zweite Person. */
    public function test_last_org_admin_can_be_suspended_with_notice(): void
    {
        Event::fake([LastOrgAdminSuspended::class]);
        $first = self::admin('konto-17');
        $second = self::admin('konto-18');

        Assignments::suspend($first, 'konto-1');
        Event::assertNotDispatched(LastOrgAdminSuspended::class);   // es gibt noch einen zweiten

        Assignments::suspend($second, 'konto-1');
        Event::assertDispatched(LastOrgAdminSuspended::class, fn (LastOrgAdminSuspended $e): bool => $e->organizationId === self::ORG && $e->assignmentId === $second);
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.assignment.last_admin_suspended')->count());
        $this->assertNotSame([], self::refused(fn () => Assignments::resume($second, 'konto-18')));
        Assignments::resume($second, 'konto-2');
        $this->assertCount(1, Assignments::effective(self::ORG, 'konto-18'));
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

        $events = DB::table('security_events')->orderBy('id')->get();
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
        $own = Assignments::request(self::assignment(), 'konto-17');
        $sensitive = Assignments::request(self::assignment(['subject' => 'konto-18']), 'konto-1', sensitive: true);

        foreach ([
            [$own, ['state' => 'active']],
            [$own, ['state' => 'active', 'decided_by_id' => 'konto-17', 'decided_at' => '2026-12-18 08:00:00']],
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
