<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AccountDisclosure;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\PlatformReviewOverdue;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Access\RoleProposals;
use EduKSX\Core\Access\RoleTakeoverSource;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

/**
 * Plattformrollen im lokalen Betrieb und Übernahme bestehender Rollen als Vorschlag (docs/KONZEPT-ROLLEN.md E82, E83;
 * Architektur KONZEPT-ROLLEN RO9, RO10; #292). Jeder Test nennt die Regel, die er belegt (R35). Nur erfundene Referenzen.
 */
final class PlatformAssignmentsTest extends TestCase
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
        $app['config']->set('eduksx.module', 'glossary');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $app['config']->set('eduksx.access', self::manifest());
        $app['config']->set('eduksx.access_platform.operator_role', 'platform_admin');
        $app['config']->set('eduksx.access_takeover.map', [
            'lehrperson' => 'pedagogy.teacher', 'redaktion' => ['platform' => 'global_editor'], 'unbekannt' => 'gibt.es.nicht',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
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
        $platform = ['inheritable' => false, 'delegable' => false, 'expiry_required' => true, 'protection' => 'privileged',
            'step_up' => true, 'scope_types' => [], 'context' => 'platform'];

        return [
            'schema' => 2,
            'mode' => 'hybrid',
            'abilities' => [
                'terms.read' => self::ability('Begriffe lesen'),
                'terms.publish_global' => self::ability('Begriffe für alle veröffentlichen', $platform),
                'platform.manage' => self::ability('Plattform verwalten', [...$platform, 'category' => 'technical']),
            ],
            'roles' => ['reader' => ['terms.read'], 'global_editor' => ['terms.publish_global'], 'platform_admin' => ['platform.manage']],
            'function_roles' => ['pedagogy.teacher' => ['reader']],
        ];
    }

    /** Zwei Personen des Plattformbetriebs per Installationsbefehl. */
    private function operators(): void
    {
        PlatformAssignments::installOperator('betrieb-1', 'GS-2026-17');
        PlatformAssignments::installOperator('betrieb-2', 'GS-2026-17');
    }

    private static function until(int $months = 6): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->addMonths($months);
    }

    private static function allowed(string $subject, string $ability, bool $factor = true): bool
    {
        return AccessCheck::decidePlatform(LocalClaim::forPlatform($subject, $factor ? CarbonImmutable::now()->getTimestamp() - 30 : null), $ability)->allowed;
    }

    /** @return list<string> ohne die Einträge zum Lauf der Befehle (#555) */
    private static function actions(): array
    {
        return array_map(strval(...), DB::table(SecurityLog::table())->where('action', 'not like', 'access.command.%')->orderBy('id')->pluck('action')->all());
    }

    /** E82 (P2): Die Betriebsrolle setzt der Installationsbefehl mit Auftragsreferenz, solange weniger als zwei bestehen. */
    public function test_install_command_sets_operators_while_fewer_than_two(): void
    {
        $this->artisan('eduksx:plattformbetrieb', ['konto' => 'betrieb-1'])->assertFailed();   // ohne Auftrag
        $this->artisan('eduksx:plattformbetrieb', ['konto' => 'betrieb-1', '--auftrag' => 'GS-2026-17', '--kuerzel' => 'ab'])->assertSuccessful();
        $this->artisan('eduksx:plattformbetrieb', ['konto' => 'betrieb-1', '--auftrag' => 'GS-2026-17', '--kuerzel' => 'ab'])->assertFailed();   // dasselbe Konto
        $this->artisan('eduksx:plattformbetrieb', ['konto' => 'betrieb-2', '--auftrag' => 'GS-2026-17', '--kuerzel' => 'ab'])->assertSuccessful();
        $this->artisan('eduksx:plattformbetrieb', ['konto' => 'betrieb-3', '--auftrag' => 'GS-2026-17', '--kuerzel' => 'ab'])->assertFailed();   // schon zwei

        $this->assertTrue(PlatformAssignments::isOperator('betrieb-1'));
        $this->assertFalse(PlatformAssignments::isOperator('betrieb-3'));
        $this->assertSame(['access.platform.installed', 'access.platform.installed'], self::actions());
        $this->assertSame('GS-2026-17', DB::table(SecurityLog::table())->where('action', 'access.platform.installed')->value('reason'));
        $this->assertNull(DB::table(SecurityLog::table())->value('organization_id'));   // R45: keine Organisation
    }

    /** E82 (P2): Namen und Adressen sind weder als Konto noch als Auftrag zulässig. */
    public function test_install_refuses_addresses_and_free_text(): void
    {
        foreach ([['person@schule.example', 'GS-1'], ['betrieb-1', 'Auftrag von Frau Muster']] as [$account, $reference]) {
            try {
                PlatformAssignments::installOperator($account, $reference);
                $this->fail('Erwartet: abgewiesen.');
            } catch (AssignmentRefused $e) {
                $this->assertNotSame([], $e->problems);
            }
        }
        $this->assertSame(0, DB::table(PlatformAssignments::TABLE)->count());
    }

    /** E82 (P3), E41: Jede Vergabe ist ein Antrag und wirkt erst mit der Bestätigung einer zweiten Person. */
    public function test_role_takes_effect_only_after_second_person(): void
    {
        $this->operators();
        $id = PlatformAssignments::request(Assignment::PERSON, 'redaktion-1', 'global_editor', self::until(), 'betrieb-1', true);

        $this->assertSame(PlatformAssignments::REQUESTED, PlatformAssignments::state($id));
        $this->assertFalse(self::allowed('redaktion-1', 'terms.publish_global'));
        foreach (['betrieb-1', 'redaktion-1', 'fremd-9'] as $by) {   // antragstellend, begünstigt, ohne Betriebsrolle
            try {
                PlatformAssignments::approve($id, $by, true);
                $this->fail('Erwartet: abgewiesen.');
            } catch (AssignmentRefused) {
                $this->assertSame(PlatformAssignments::REQUESTED, PlatformAssignments::state($id));
            }
        }
        // auch der Versuch, die zweite Person zu umgehen, steht im Protokoll
        $this->assertSame(3, DB::table(SecurityLog::table())->where('action', 'access.platform.approved')->where('result', 'denied')->count());
        PlatformAssignments::approve($id, 'betrieb-2', true);

        $this->assertSame(PlatformAssignments::ACTIVE, PlatformAssignments::state($id));
        $this->assertTrue(self::allowed('redaktion-1', 'terms.publish_global'));
        $this->assertFalse(self::allowed('redaktion-1', 'platform.manage'));   // nur die eigene Rolle
        $this->assertContains('access.platform.approved', self::actions());
    }

    /** E82 (P3): Ohne zweite Person bleibt der Antrag offen, höchstens 30 Tage; die begünstigte Person bestätigt nie sich selbst. */
    public function test_request_stays_open_without_second_person(): void
    {
        PlatformAssignments::installOperator('betrieb-1', 'GS-2026-17');
        $id = PlatformAssignments::request(Assignment::PERSON, 'betrieb-9', 'platform_admin', self::until(), 'betrieb-1', true);

        $this->expectException(AssignmentRefused::class);
        try {
            PlatformAssignments::approve($id, 'betrieb-1', true);
        } finally {
            $this->assertSame(PlatformAssignments::REQUESTED, PlatformAssignments::state($id));
        }
    }

    /** #678 (E2-3): Auch ein Antrag auf eine Plattformrolle verfällt nach 30 Tagen und steht danach einem neuen nicht im Weg. */
    public function test_open_request_expires_and_is_deleted(): void
    {
        $this->operators();
        $start = CarbonImmutable::now('UTC');
        $id = PlatformAssignments::request(Assignment::PERSON, 'redaktion-1', 'global_editor', self::until(), 'betrieb-1', true);

        $this->travelTo($start->addDays(30));
        $this->assertNotContains($id, array_column(PlatformAssignments::overview('betrieb-2', true), 'id'));
        try {
            PlatformAssignments::approve($id, 'betrieb-2', true);
            $this->fail('Erwartet: abgewiesen.');
        } catch (AssignmentRefused $e) {
            $this->assertStringContainsString('verfallen', implode(' ', $e->problems));
        }
        $new = PlatformAssignments::request(Assignment::PERSON, 'redaktion-1', 'global_editor', self::until(), 'betrieb-1', true);
        $this->assertSame(['expired' => 1, 'pruned' => 0], PlatformAssignments::expireRequests());
        $this->assertSame(PlatformAssignments::REQUESTED, PlatformAssignments::state($new));
        $this->assertContains('access.platform.request_expired', self::actions());

        $this->travelTo($start->addDays(60));
        $this->assertSame(['expired' => 1, 'pruned' => 1], PlatformAssignments::expireRequests());
        $this->assertNull(PlatformAssignments::state($id));
    }

    /** E82 (P3), E41: Antrag und Bestätigung verlangen den frischen zweiten Faktor; der Versuch ohne steht im Protokoll. */
    public function test_steps_need_fresh_second_factor(): void
    {
        $this->operators();
        try {
            PlatformAssignments::request(Assignment::PERSON, 'redaktion-1', 'global_editor', self::until(), 'betrieb-1', false);
            $this->fail('Erwartet: abgewiesen.');
        } catch (AssignmentRefused) {
            $this->assertSame(2, DB::table(PlatformAssignments::TABLE)->count());
        }
        $row = DB::table(SecurityLog::table())->where('action', 'access.platform.requested')->first();

        $this->assertNotNull($row);
        $this->assertSame('denied', $row->result);
        $this->assertStringContainsString('step_up', (string) $row->details);
    }

    /** E41: höchstens 12 Monate; E64: keine Gäste; R45: nur Plattformrollen des Manifests. */
    public function test_request_checks_duration_actor_and_role(): void
    {
        $this->operators();
        foreach ([[Assignment::PERSON, 'global_editor', self::until(13)], ['guest', 'global_editor', self::until()], [Assignment::PERSON, 'reader', self::until()],
            [Assignment::PERSON, 'global_editor', CarbonImmutable::now('UTC')->subDay()]] as [$actor, $role, $until]) {
            try {
                PlatformAssignments::request($actor, 'redaktion-1', $role, $until, 'betrieb-1', true);
                $this->fail('Erwartet: abgewiesen.');
            } catch (AssignmentRefused $e) {
                $this->assertCount(1, $e->problems);
            }
        }
        $this->assertSame(2, DB::table(PlatformAssignments::TABLE)->count());
    }

    /** E65: Ein Plattformrecht gibt nur mit frischem zweitem Faktor frei; R45: Es gilt nie in einer Organisation. */
    public function test_local_claim_respects_step_up_and_context(): void
    {
        $this->operators();
        $claim = LocalClaim::forPlatform('betrieb-1', CarbonImmutable::now()->getTimestamp() - 30);

        $this->assertSame(RoleClaim::PERSON, $claim->actor);
        $this->assertSame(LocalClaim::VERSION, $claim->version);
        $this->assertSame(['platform_admin'], array_map(fn ($entry): string => $entry->role, $claim->entries));
        $this->assertTrue(self::allowed('betrieb-1', 'platform.manage'));
        $this->assertFalse(self::allowed('betrieb-1', 'platform.manage', false));
        $this->assertSame([], LocalClaim::forPlatform('fremd-9')->entries);
        $this->assertSame([], LocalClaim::forAccount(self::ORG, 'betrieb-1')->entries);   // keine Rechte in einer Organisation
    }

    /** Etappe 6b: Die Gates des Moduls prüfen Plattformrechte lokal gegen den lokalen Claim. */
    public function test_gates_use_local_platform_claim(): void
    {
        $this->operators();
        $at = CarbonImmutable::now()->getTimestamp() - 30;
        AccessGates::register(fn (mixed $user) => null, fn (mixed $user) => LocalClaim::forPlatform((string) $user->getAuthIdentifier(), $at));

        $this->assertTrue(Gate::forUser(new GenericUser(['id' => 'betrieb-1']))->allows('platform.manage'));
        $this->assertFalse(Gate::forUser(new GenericUser(['id' => 'fremd-9']))->allows('platform.manage'));
        $this->assertFalse(Gate::forUser(new GenericUser(['id' => 'betrieb-1']))->allows('terms.read', [['organization' => [self::ORG]]]));
    }

    /** E41, E82 (P3): Die letzte wirksame Betriebsrolle lässt sich nicht entziehen; jede andere schon, mit sofortiger Wirkung. */
    public function test_last_operator_cannot_be_revoked(): void
    {
        $this->operators();
        $ids = DB::table(PlatformAssignments::TABLE)->orderBy('id')->pluck('id', 'subject');
        PlatformAssignments::revoke((string) $ids['betrieb-2'], 'betrieb-1', true);

        $this->assertFalse(PlatformAssignments::isOperator('betrieb-2'));
        $this->assertFalse(self::allowed('betrieb-2', 'platform.manage'));
        try {
            PlatformAssignments::revoke((string) $ids['betrieb-1'], 'betrieb-1', true);
            $this->fail('Erwartet: abgewiesen.');
        } catch (AssignmentRefused) {
            $this->assertTrue(PlatformAssignments::isOperator('betrieb-1'));
        }
        PlatformAssignments::installOperator('betrieb-3', 'GS-2027-02');   // wieder weniger als zwei: Auftrag genügt

        $this->assertTrue(PlatformAssignments::isOperator('betrieb-3'));
    }

    /** E41: Halbjährliche Überprüfung; 30 Tage danach gesperrt. Die letzte Betriebsrolle bleibt und wird gemeldet. */
    public function test_overdue_review_suspends_but_keeps_last_operator(): void
    {
        Event::fake([PlatformReviewOverdue::class]);
        $this->operators();
        $id = PlatformAssignments::request(Assignment::PERSON, 'redaktion-1', 'global_editor', self::until(11), 'betrieb-1', true);
        PlatformAssignments::approve($id, 'betrieb-2', true);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-07-01T08:00:00Z'));   // 6 Monate + 13 Tage: noch in der Nachfrist
        $this->assertSame(['suspended' => 0, 'reported' => 0], PlatformAssignments::lockOverdue());
        $ids = DB::table(PlatformAssignments::TABLE)->orderBy('id')->pluck('id', 'subject');
        PlatformAssignments::review((string) $ids['betrieb-2'], 'betrieb-1', true);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-07-20T08:00:00Z'));   // 6 Monate + 32 Tage
        // nicht überprüft: die Redaktion und betrieb-1; betrieb-2 ist überprüft und bleibt als Betrieb übrig
        $this->assertSame(['suspended' => 2, 'reported' => 0], PlatformAssignments::lockOverdue());
        $this->assertSame(PlatformAssignments::SUSPENDED, PlatformAssignments::state($id));
        $this->assertFalse(self::allowed('redaktion-1', 'terms.publish_global'));
        $this->assertSame(PlatformAssignments::SUSPENDED, PlatformAssignments::state((string) $ids['betrieb-1']));
        $this->assertTrue(PlatformAssignments::isOperator('betrieb-2'));
        PlatformAssignments::resume($id, 'betrieb-2', true);
        $this->assertTrue(self::allowed('redaktion-1', 'terms.publish_global'));
        Event::assertNotDispatched(PlatformReviewOverdue::class);
    }

    /** E41: Die letzte Betriebsrolle wird bei versäumter Überprüfung nicht gesperrt, sondern einmal am Tag gemeldet. */
    public function test_last_operator_is_reported_not_suspended(): void
    {
        Event::fake([PlatformReviewOverdue::class]);
        PlatformAssignments::installOperator('betrieb-1', 'GS-2026-17');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-07-20T08:00:00Z'));

        $this->assertSame(['suspended' => 0, 'reported' => 1], PlatformAssignments::lockOverdue());
        $this->assertSame(['suspended' => 0, 'reported' => 0], PlatformAssignments::lockOverdue());   // am selben Tag nicht nochmals
        $this->assertTrue(PlatformAssignments::isOperator('betrieb-1'));
        Event::assertDispatchedTimes(PlatformReviewOverdue::class, 1);
    }

    /** E41: Nach 12 Monaten gilt die Rolle nicht mehr; der Ablauf steht einmal im Protokoll (E40). */
    public function test_role_expires_after_twelve_months(): void
    {
        $this->operators();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-12-19T08:00:00Z'));

        $this->assertFalse(PlatformAssignments::isOperator('betrieb-1'));
        $this->assertSame([], LocalClaim::forPlatform('betrieb-1')->entries);
        $this->assertSame(2, PlatformAssignments::closeExpired());
        $this->assertSame(0, PlatformAssignments::closeExpired());
    }

    /** E62: Ein im Sperrstand der Plattform gesperrtes Konto hat lokal keine Plattformrolle. */
    public function test_blocked_account_has_no_platform_role(): void
    {
        $this->operators();
        AccessState::record(AccessState::PLATFORM, AccessState::ACCOUNT, 'locked', 'betrieb-2');

        $this->assertFalse(PlatformAssignments::isOperator('betrieb-2'));
        $this->assertSame([], LocalClaim::forPlatform('betrieb-2')->entries);
    }

    /** E83 (U1): Der Befehl legt aus den bisherigen Rollen Vorschläge an; wirksam wird nichts, und er lässt sich wiederholen. */
    public function test_takeover_creates_proposals_only(): void
    {
        $this->app->bind(RoleTakeoverSource::class, fn () => new class implements RoleTakeoverSource
        {
            public function accounts(): iterable
            {
                yield ['organization_id' => '0193a1b2-0000-7000-8000-00000000a001', 'subject' => 'konto-17', 'role' => 'lehrperson'];
                yield ['subject' => 'redaktion-1', 'role' => 'redaktion'];
                yield ['organization_id' => '0193a1b2-0000-7000-8000-00000000a001', 'subject' => 'konto-18', 'role' => 'unbekannt'];
                yield ['subject' => 'konto-19', 'role' => 'lehrperson'];   // Funktionsrolle ohne Organisation
            }
        });
        $this->artisan('eduksx:rollen-uebernehmen', ['--auftrag' => 'GS-2026-20', '--kuerzel' => 'ab', '--probe' => true])->assertSuccessful();
        $this->assertSame(0, DB::table(RoleProposals::TABLE)->count());
        $this->artisan('eduksx:rollen-uebernehmen', ['--auftrag' => 'GS-2026-20', '--kuerzel' => 'ab'])->assertSuccessful();
        $this->artisan('eduksx:rollen-uebernehmen', ['--auftrag' => 'GS-2026-20', '--kuerzel' => 'ab'])->assertSuccessful();

        $this->assertSame(2, DB::table(RoleProposals::TABLE)->where('state', RoleProposals::OPEN)->count());
        $this->assertSame(0, DB::table('access_assignments')->count());
        $this->assertSame(0, DB::table(PlatformAssignments::TABLE)->count());
        $this->assertSame(['access.proposal.created', 'access.proposal.created'], self::actions());
        $this->assertStringNotContainsString('konto-17', (string) DB::table(SecurityLog::table())->pluck('details')->implode(' '));
    }

    /** E83 (U2), E29: Der Organisations-Admin bestätigt und wählt den Geltungsbereich; niemand bestätigt für sich selbst. */
    public function test_org_admin_confirms_proposal_with_scope(): void
    {
        Assignments::installFirstAdmin(self::ORG, 'admin-1');
        RoleProposals::propose([['organization_id' => self::ORG, 'subject' => 'konto-17', 'role' => 'lehrperson'],
            ['organization_id' => self::ORG, 'subject' => 'admin-1', 'role' => 'lehrperson']], 'GS-2026-20');
        $open = RoleProposals::open(self::ORG, 'admin-1');
        $byAccount = array_column($open, 'id', 'subject');

        $this->assertCount(2, $open);
        foreach ([[$byAccount['konto-17'], 'konto-17'], [$byAccount['konto-17'], 'fremd-9'], [$byAccount['admin-1'], 'admin-1']] as [$id, $by]) {
            try {
                RoleProposals::confirm($id, $by, ['class' => 'class-3a'], self::until(7));
                $this->fail('Erwartet: abgewiesen.');
            } catch (AssignmentRefused) {
                $this->assertSame(1, DB::table('access_assignments')->count());
            }
        }
        $assignment = RoleProposals::confirm($byAccount['konto-17'], 'admin-1', ['class' => 'class-3a'], self::until(7));   // Klasse gilt je Schuljahr: Ende Pflicht (R9)

        $this->assertSame(Assignments::ACTIVE, Assignments::state($assignment));
        $this->assertSame(['class' => 'class-3a'], Assignments::find($assignment)?->scopes);
        $this->assertSame(RoleProposals::CONFIRMED, DB::table(RoleProposals::TABLE)->where('id', $byAccount['konto-17'])->value('state'));
        $this->assertContains('access.proposal.confirmed', self::actions());
        RoleProposals::reject($byAccount['admin-1'], 'admin-1');   // die betroffene Person lehnt für sich ab
        $this->assertSame([], RoleProposals::open(self::ORG, 'admin-1'));
        $this->assertSame(0, DB::table(RoleProposals::TABLE)->whereNotNull('previous_role')->count());   // Datenminimierung
        $this->assertSame(3, DB::table(SecurityLog::table())->where('action', 'access.proposal.confirmed')->where('result', 'denied')->count());
        // Abgelehntes kommt mit demselben Auftrag nicht wieder
        $again = RoleProposals::propose([['organization_id' => self::ORG, 'subject' => 'admin-1', 'role' => 'lehrperson']], 'GS-2026-20');
        $this->assertSame(['created' => 0, 'known' => 1, 'skipped' => 0], $again);
    }

    /** E83 (U2): Ein Vorschlag für eine Plattformrolle wird zum Antrag, den die zweite Person bestätigt (E41). */
    public function test_platform_proposal_becomes_request(): void
    {
        $this->operators();
        RoleProposals::propose([['subject' => 'redaktion-1', 'role' => 'redaktion']], 'GS-2026-20');
        $open = RoleProposals::open(null, 'betrieb-1');
        $id = RoleProposals::confirmPlatform($open[0]['id'], 'betrieb-1', self::until(), true);

        $this->assertSame(PlatformAssignments::REQUESTED, PlatformAssignments::state($id));
        $this->assertFalse(self::allowed('redaktion-1', 'terms.publish_global'));
        PlatformAssignments::approve($id, 'betrieb-2', true);
        $this->assertTrue(self::allowed('redaktion-1', 'terms.publish_global'));
        $this->expectException(AssignmentRefused::class);
        RoleProposals::open(null, 'redaktion-1');   // sehen darf nur der Plattformbetrieb
    }

    /** F129, #365: Die Auskunft zu einem Konto nennt seine Plattformrollen und Vorschläge, je Stelle getrennt und ohne Dritte. */
    public function test_disclosure_names_platform_roles_and_proposals(): void
    {
        $this->operators();
        RoleProposals::propose([['subject' => 'konto-17', 'role' => 'redaktion'], ['organization_id' => self::ORG, 'subject' => 'konto-17', 'role' => 'lehrperson']], 'GS-2026-20');
        $platform = AccountDisclosure::proposals(null, 'konto-17');
        $this->assertSame(['redaktion', 'open', 'GS-2026-20', null], [$platform[0]['previous_role'], $platform[0]['state'], $platform[0]['reference'], $platform[0]['decided_at']]);

        PlatformAssignments::approve(RoleProposals::confirmPlatform(RoleProposals::open(null, 'betrieb-1')[0]['id'], 'betrieb-1', self::until(), true), 'betrieb-2', true);
        $roles = AccountDisclosure::platformRoles('konto-17');
        $this->assertCount(1, $roles);
        $this->assertSame(PlatformAssignments::ACTIVE, $roles[0]['state']);
        $this->assertNotNull($roles[0]['decided_at']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $roles[0]['valid_until']);

        $platform = AccountDisclosure::proposals(null, 'konto-17');
        $this->assertSame([RoleProposals::CONFIRMED, null], [$platform[0]['state'], $platform[0]['previous_role']]);
        $own = AccountDisclosure::proposals(strtoupper(self::ORG), 'konto-17');
        $this->assertSame(['lehrperson'], array_column($own, 'previous_role'));
        $this->assertSame([], AccountDisclosure::proposals('0193a1b2-0000-7000-8000-00000000a009', 'konto-17'), 'andere Schule');
        $this->assertStringNotContainsString('betrieb-', (string) json_encode([$roles, $platform, $own]));

        // auch unter der Kennung aus Ident; entzogene Rollen bleiben bis zum Ende der Frist in der Auskunft
        PlatformAssignments::revoke((string) DB::table(PlatformAssignments::TABLE)->where('subject', 'konto-17')->value('id'), 'betrieb-1', true);
        $this->assertSame([PlatformAssignments::REVOKED], array_column(AccountDisclosure::platformRoles('konto-anders', ['konto-17']), 'state'));
        $this->assertSame([], AccountDisclosure::platformRoles(''));
        $uuid = '0193a1b2-0000-7000-8000-00000000c017';
        RoleProposals::propose([['organization_id' => self::ORG, 'subject' => $uuid, 'role' => 'lehrperson']], 'GS-2026-21');
        $this->assertCount(1, AccountDisclosure::proposals(self::ORG, strtoupper($uuid)), 'Schreibweise einer UUID spielt keine Rolle');
    }

    /** E83 (U4): Offene Vorschläge verfallen nach der Frist; entschiedene und verfallene werden nach einem Jahr gelöscht. */
    public function test_open_proposals_expire(): void
    {
        Assignments::installFirstAdmin(self::ORG, 'admin-1');
        RoleProposals::propose([['organization_id' => self::ORG, 'subject' => 'konto-17', 'role' => 'lehrperson']], 'GS-2026-20');
        $id = (string) DB::table(RoleProposals::TABLE)->value('id');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-18T08:00:00Z'));

        try {
            RoleProposals::confirm($id, 'admin-1', ['class' => 'class-3a'], self::until(7));
            $this->fail('Erwartet: abgewiesen.');
        } catch (AssignmentRefused) {
            $this->assertSame(['expired' => 1, 'pruned' => 0], RoleProposals::expire());
        }
        $this->assertContains('access.proposal.expired', self::actions());
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2028-01-19T08:00:00Z'));
        $this->assertSame(['expired' => 0, 'pruned' => 1], RoleProposals::expire());
    }

    /** E82, E83: Die Befehle sagen, was fehlt, und legen dann nichts an. */
    public function test_commands_report_missing_setup(): void
    {
        $this->artisan('eduksx:rollen-uebernehmen')->assertFailed();   // ohne Auftrag
        $this->artisan('eduksx:rollen-uebernehmen', ['--auftrag' => 'GS-2026-20', '--kuerzel' => 'ab'])->assertFailed();   // keine Quelle gebunden
        $this->app->bind(RoleTakeoverSource::class, fn () => new class implements RoleTakeoverSource
        {
            public function accounts(): iterable
            {
                return [['subject' => 'redaktion-1', 'role' => 'redaktion']];
            }
        });
        $this->artisan('eduksx:rollen-uebernehmen', ['--auftrag' => 'ohne Nummer', '--kuerzel' => 'ab'])->assertFailed();   // Auftrag ohne Ziffer
        config(['eduksx.access_takeover.map' => []]);
        $this->artisan('eduksx:rollen-uebernehmen', ['--auftrag' => 'GS-2026-20', '--kuerzel' => 'ab'])->assertFailed();   // keine Zuordnung
        config(['eduksx.access_platform.operator_role' => 'reader']);   // keine Plattformrolle
        $this->artisan('eduksx:plattformbetrieb', ['konto' => 'betrieb-1', '--auftrag' => 'GS-2026-17', '--kuerzel' => 'ab'])->assertFailed();

        $this->assertFalse(PlatformAssignments::enabled());
        $this->assertSame(0, DB::table(RoleProposals::TABLE)->count());
        $this->assertSame(0, DB::table(PlatformAssignments::TABLE)->count());
    }

    /** E41, E83 (U4): Der tägliche Befehl sperrt Versäumtes, meldet die letzte Betriebsrolle und lässt Vorschläge verfallen. */
    public function test_daily_command_handles_platform_roles_and_proposals(): void
    {
        Event::fake([PlatformReviewOverdue::class]);
        $this->operators();
        RoleProposals::propose([['subject' => 'redaktion-1', 'role' => 'redaktion']], 'GS-2026-20');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-07-20T08:00:00Z'));

        $this->artisan('eduksx:zuweisungen-pruefen')
            ->expectsOutputToContain('verfallen 1')
            ->expectsOutputToContain('Plattformrollen: gesperrt 1, gemeldet 1.')
            ->assertSuccessful();

        $this->assertSame(RoleProposals::EXPIRED, DB::table(RoleProposals::TABLE)->value('state'));
        $this->assertSame(1, DB::table(PlatformAssignments::TABLE)->where('state', PlatformAssignments::SUSPENDED)->count());
        Event::assertDispatchedTimes(PlatformReviewOverdue::class, 1);
    }
}
