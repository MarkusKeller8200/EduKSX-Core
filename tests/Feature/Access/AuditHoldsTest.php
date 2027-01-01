<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\AuditHolds;
use EduKSX\Core\Access\RestrictionWithdrawals;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Data\CoreDescriptions;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Halt im Sicherheitsprotokoll mit eigenem Recht und zweiter Person (docs/KONZEPT-ROLLEN.md E76, F78, F83; Core #188).
 * Jeder Test nennt die Regel, die er belegt (R35). Nur erfundene Referenzen.
 */
final class AuditHoldsTest extends TestCase
{
    use ApprovesSecondPerson;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const PERSON = '0193a1b2-0000-7000-8000-00000000b017';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-assignments');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/processing-restrictions');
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
            'function_roles' => ['pedagogy.teacher' => ['reader']],
        ]);
    }

    private string $second = '';

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        // Ausgangslage: Organisations-Admin (konto-1), zwei Personen der Informationssicherheit (konto-9, konto-10)
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        self::role('konto-2', 'org_admin');
        self::role('konto-9', 'governance.security_officer');
        $this->second = self::role('konto-10', 'governance.security_officer');
        SecurityLog::step('login.failed', null, 'failed', self::ORG, [], null, new Actor('user', self::PERSON));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private static function role(string $subject, string $role): string
    {
        return self::approved(Assignments::request(new Assignment('person', $subject, self::ORG, $role, [], ['organization' => self::ORG],
            new DateTimeImmutable('2026-08-17T00:00:00Z')), 'konto-1'), $role, 'konto-2');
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

    /** @return array<string, mixed> */
    private static function place(): array
    {
        return ['case_ref' => 'ISV-2026-014', 'kind' => SecurityHolds::INCIDENT, 'actor_id' => self::PERSON, 'review_on' => '2027-03-01'];
    }

    /** E76: Ein Halt wirkt erst, wenn eine zweite Person mit demselben Recht bestätigt hat; niemand bestätigt den eigenen Antrag. */
    public function test_hold_takes_effect_after_a_second_person_confirms(): void
    {
        $request = AuditHolds::request(self::ORG, 'konto-9', AuditHolds::PLACE, self::place());
        $this->assertSame(0, DB::table('security_holds')->count(), 'der Antrag allein hält nichts');

        $this->assertNotSame([], self::refused(fn () => AuditHolds::confirm(self::ORG, $request, 'konto-9')), 'eigener Antrag');
        $overview = AuditHolds::overview(self::ORG, 'konto-10');
        $this->assertSame(['ISV-2026-014', 'actor: '.self::PERSON, false], [$overview['requests'][0]['case_ref'], $overview['requests'][0]['selection'], $overview['requests'][0]['own']]);

        $hold = AuditHolds::confirm(self::ORG, $request, 'konto-10');
        $this->assertSame(1, DB::table('security_hold_entries')->where('security_hold_id', $hold)->count());
        $row = DB::table('security_hold_requests')->where('id', $request)->sole();
        $this->assertSame(['confirmed', null, 'konto-10', $hold], [$row->state, $row->payload, $row->decided_by_id, $row->security_hold_id]);
        $this->assertNotSame([], self::refused(fn () => AuditHolds::confirm(self::ORG, $request, 'konto-10')), 'schon entschieden');

        // Verlängern und Aufheben laufen gleich; je Halt ist nur ein Antrag offen
        $extend = AuditHolds::request(self::ORG, 'konto-10', AuditHolds::EXTEND, ['hold_id' => $hold, 'review_on' => '2027-06-01']);
        $this->assertNotSame([], self::refused(fn () => AuditHolds::request(self::ORG, 'konto-9', AuditHolds::RELEASE, ['hold_id' => $hold])));
        $overview = AuditHolds::overview(self::ORG, 'konto-9');
        $this->assertTrue($overview['holds'][0]['pending']);
        $this->assertSame(['ISV-2026-014', $hold], [$overview['requests'][0]['case_ref'], $overview['requests'][0]['hold_id']], 'die zweite Person sieht, welcher Halt gemeint ist');
        AuditHolds::confirm(self::ORG, $extend, 'konto-9');
        $this->assertSame('2027-06-01', substr((string) DB::table('security_holds')->value('review_on'), 0, 10));
        $release = AuditHolds::request(self::ORG, 'konto-9', AuditHolds::RELEASE, ['hold_id' => $hold]);
        AuditHolds::reject(self::ORG, $release, 'konto-9');   // zurückgezogen
        $this->assertNull(DB::table('security_holds')->value('released_at'));
        $release = AuditHolds::request(self::ORG, 'konto-9', AuditHolds::RELEASE, ['hold_id' => $hold]);
        AuditHolds::confirm(self::ORG, $release, 'konto-10');
        $this->assertNotNull(DB::table('security_holds')->value('released_at'));
        $this->assertSame(0, DB::table('security_hold_entries')->count());
        // DB-E25: Mit dem Halt enden auch seine vier Anträge; ab jetzt läuft die Frist ihrer Einträge
        $this->assertSame(['security_hold' => 1, 'security_hold_request' => 4],
            array_map(intval(...), DB::table('security_target_ends')->selectRaw('target_type, count(*) as n')->groupBy('target_type')->orderBy('target_type')->pluck('n', 'target_type')->all()));

        // im Protokoll steht jeder Schritt, ohne Geschäftsnummer und ohne Auswahl
        $logged = DB::table('security_events')->where('action', 'like', 'access.audit.hold%')->get();
        $this->assertSame(4, $logged->where('action', 'access.audit.hold_requested')->count());
        $this->assertSame(3, $logged->where('action', 'access.audit.hold_confirmed')->where('result', 'ok')->count());
        $this->assertSame(1, $logged->where('action', 'access.audit.hold_confirmed')->where('result', 'denied')->count());
        $this->assertSame(1, $logged->where('action', 'access.audit.hold_rejected')->count());
        foreach ($logged as $entry) {
            $this->assertStringNotContainsString('ISV-2026-014', (string) $entry->details);
            $this->assertStringNotContainsString(self::PERSON, (string) $entry->details);
        }
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** HI6 (#320, E102): Hat ausser der antragstellenden Person niemand das Recht, bestätigt das Schulpräsidium – mit frischem zweitem Faktor, nie bei einem Entzug in den letzten 30 Tagen. */
    /** #669: «bis und mit 31.07.» umfasst den ganzen Tag in der Zeit der Schule. */
    public function test_period_of_a_hold_counts_local_days(): void
    {
        $now = CarbonImmutable::now();
        $ids = [];
        foreach (['2026-07-30T21:30:00Z', '2026-07-30T22:30:00Z', '2026-07-31T21:59:59Z', '2026-07-31T22:00:00Z'] as $time) {
            CarbonImmutable::setTestNow(CarbonImmutable::parse($time));
            $this->travelTo(CarbonImmutable::parse($time));
            SecurityLog::step('demo.step', null, 'ok', self::ORG, [], null, new Actor('user', self::PERSON));
            $ids[] = (int) DB::table('security_events')->max('id');
        }
        CarbonImmutable::setTestNow($now);
        $this->travelTo($now);
        $hold = AuditHolds::confirm(self::ORG, AuditHolds::request(self::ORG, 'konto-9', AuditHolds::PLACE, ['from' => '2026-07-31', 'to' => '2026-07-31'] + self::place()), 'konto-10');
        $this->assertSame([$ids[1], $ids[2]], DB::table('security_hold_entries')->where('security_hold_id', $hold)->orderBy('security_event_id')->pluck('security_event_id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    public function test_approving_authority_confirms_when_nobody_else_holds_the_right(): void
    {
        self::role('konto-30', 'board.president');
        $id = AuditHolds::request(self::ORG, 'konto-9', AuditHolds::PLACE, self::place());
        $session = function (string $account): Request {
            $request = Request::create('/');
            $request->setLaravelSession($this->app->make('session.store'));
            $request->setUserResolver(fn () => new GenericUser(['id' => $account]));
            StepUp::confirmed($request);

            return $request;
        };

        // eine zweite Person hat das Recht: Sie bestätigt, nicht das Schulpräsidium
        $this->assertStringContainsString('zurzeit nicht möglich', implode(' ', self::refused(fn () => AuditHolds::confirmAsApprovingAuthority(self::ORG, $id, 'konto-30', $session('konto-30')))));
        $this->assertNotSame([], self::refused(fn () => AuditHolds::confirmAsApprovingAuthority(self::ORG, $id, 'konto-10', $session('konto-10'))), 'nur das Schulpräsidium');

        // Entzug vor wenigen Tagen: 30 Tage gesperrt
        Assignments::revoke($this->second, 'konto-1');
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(5));
        RestrictionWithdrawals::observe();
        DB::table(RestrictionWithdrawals::WATCH)->update(['mappings_switched_at' => null, 'restrict_changed_at' => null]);
        $this->assertStringContainsString('zurzeit nicht möglich', implode(' ', self::refused(fn () => AuditHolds::confirmAsApprovingAuthority(self::ORG, $id, 'konto-30', $session('konto-30')))));
        $this->assertSame(0, DB::table('security_holds')->count());

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(AuditHolds::AUTHORITY_BLOCK_DAYS));
        $this->assertStringContainsString('zweiten Faktor', implode(' ', self::refused(fn () => AuditHolds::confirmAsApprovingAuthority(self::ORG, $id, 'konto-30'))));
        $this->assertStringContainsString('zweiten Faktor', implode(' ', self::refused(fn () => AuditHolds::confirmAsApprovingAuthority(self::ORG, $id, 'konto-30', $session('konto-31')))), 'fremde Sitzung');

        $this->assertSame([['step' => AuditHolds::PLACE, 'selection' => 'actor']], array_map(fn (array $r): array => ['step' => $r['step'], 'selection' => $r['selection']], AuditHolds::openForAuthority(self::ORG, 'konto-30')));
        $hold = AuditHolds::confirmAsApprovingAuthority(self::ORG, $id, 'konto-30', $session('konto-30'));
        $this->assertSame(1, DB::table('security_hold_entries')->where('security_hold_id', $hold)->count());

        $logged = DB::table('security_events')->where('action', 'access.audit.hold_confirmed')->get();
        $this->assertSame(1, $logged->where('result', 'ok')->count());
        $this->assertStringContainsString('"authority":true', (string) $logged->where('result', 'ok')->first()?->details);
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.audit.holds_authority_viewed')->count());
        foreach (DB::table('security_events')->get() as $entry) {
            $this->assertStringNotContainsString('ISV-2026-014', (string) $entry->details);
        }
    }

    /** E76, R26: Der Halt verlangt das eigene Recht `access.audit.hold`; ab Werk haben es nur Informationssicherheit und Datenschutz, und der abgewiesene Versuch steht im Protokoll. */
    public function test_hold_needs_its_own_right(): void
    {
        $this->assertNotSame([], self::refused(fn () => AuditHolds::request(self::ORG, 'konto-1', AuditHolds::PLACE, self::place())), 'Organisations-Admin');
        $this->assertNotSame([], self::refused(fn () => AuditHolds::overview(self::ORG, 'konto-2')));
        $request = AuditHolds::request(self::ORG, 'konto-9', AuditHolds::PLACE, self::place());
        $this->assertNotSame([], self::refused(fn () => AuditHolds::confirm(self::ORG, $request, 'konto-1')));
        $this->assertNotSame([], self::refused(fn () => AuditHolds::reject(self::ORG, $request, 'konto-1')));
        $this->assertSame(4, DB::table('security_events')->where('action', 'like', 'access.audit.hold%')->where('result', 'denied')->count());
        $this->assertSame('open', DB::table('security_hold_requests')->value('state'));

        // verliert die antragstellende Person das Recht, lässt sich ihr Antrag nicht mehr bestätigen
        $other = AuditHolds::request(self::ORG, 'konto-10', AuditHolds::PLACE, self::place());
        Assignments::revoke($this->second, 'konto-1');
        $this->assertNotSame([], self::refused(fn () => AuditHolds::confirm(self::ORG, $other, 'konto-9')));
        $this->assertSame('open', DB::table('security_hold_requests')->where('id', $other)->value('state'));
        $this->assertSame(0, DB::table('security_holds')->count());

        $holders = array_values(array_filter(AccessAdministration::roles(), fn (string $role): bool => AccessAdministration::grants($role, AccessAdministration::AUDIT_HOLD)));
        sort($holders);
        $this->assertSame(['governance.data_protection_officer', 'governance.security_officer'], $holders);
    }

    /** F83: Ungültige Angaben werden abgewiesen; offene Anträge verfallen, entschiedene bleiben ein Jahr; nennt ein offener Antrag ein vergessenes Konto, verfällt er. */
    public function test_requests_are_validated_and_pruned(): void
    {
        foreach ([
            ['case_ref' => 'Vorname Name'], ['kind' => 'sonst'], ['actor_id' => 'konto-17'], ['actor_id' => null], ['review_on' => '2028-03-01'],
            ['review_on' => '01.03.2027'], ['from' => 'gestern'],
        ] as $wrong) {
            $this->assertNotSame([], self::refused(fn () => AuditHolds::request(self::ORG, 'konto-9', AuditHolds::PLACE, [...self::place(), ...$wrong])), (string) json_encode($wrong));
        }
        $this->assertNotSame([], self::refused(fn () => AuditHolds::request(self::ORG, 'konto-9', AuditHolds::RELEASE, ['hold_id' => self::PERSON])), 'unbekannter Halt');
        $this->assertNotSame([], self::refused(fn () => AuditHolds::request(self::ORG, 'konto-9', 'sonst', [])));
        $this->assertSame(0, DB::table('security_hold_requests')->count());

        // die Auswahl trifft nichts: Die Bestätigung scheitert, der Antrag bleibt offen
        $empty = AuditHolds::request(self::ORG, 'konto-9', AuditHolds::PLACE, [...self::place(), 'actor_id' => null, 'target' => ['type' => 'account', 'id' => 'konto-99']]);
        $this->assertNotSame([], self::refused(fn () => AuditHolds::confirm(self::ORG, $empty, 'konto-10')));
        $this->assertSame('open', DB::table('security_hold_requests')->where('id', $empty)->value('state'));

        $named = AuditHolds::request(self::ORG, 'konto-9', AuditHolds::PLACE, self::place());
        SecurityLog::forget(self::PERSON);
        $this->assertFalse(DB::table('security_hold_requests')->where('id', $named)->exists(), 'das vergessene Konto steht in keinem offenen Antrag mehr');

        AuditHolds::reject(self::ORG, $empty, 'konto-10');
        $this->assertTrue(DB::table('security_target_ends')->where('target_id', $empty)->exists(), 'abgelehnt: Die Frist der Einträge läuft');
        $open = AuditHolds::request(self::ORG, 'konto-9', AuditHolds::PLACE, [...self::place(), 'actor_id' => null, 'target' => ['type' => 'account', 'id' => 'konto-98']]);
        // Vergessen: entschiedene Anträge verlieren das Konto, offene Anträge des Kontos fallen weg
        $this->assertSame(1, AuditHolds::forget('konto-10'));
        $this->assertSame(['rejected', null, 'konto-9'], array_values((array) DB::table('security_hold_requests')->where('id', $empty)->first(['state', 'decided_by_id', 'requested_by_id'])));
        $own = AuditHolds::request(self::ORG, 'konto-10', AuditHolds::PLACE, [...self::place(), 'actor_id' => null, 'target' => ['type' => 'account', 'id' => 'konto-97']]);
        $this->assertSame(1, AuditHolds::forget('konto-10'));
        $this->assertFalse(DB::table('security_hold_requests')->where('id', $own)->exists());
        $this->travel(31)->days();
        $this->assertSame(1, AuditHolds::prune());
        $this->assertFalse(DB::table('security_hold_requests')->where('id', $open)->exists());
        $this->assertTrue(DB::table('security_hold_requests')->where('id', $empty)->exists(), 'entschieden: bleibt als Nachweis');
        $this->travel(340)->days();
        $this->assertSame(1, AuditHolds::prune());
    }

    /** Tabelle nach den Datenbank-Standards: Hilfstabelle, jede Spalte mit Datenklasse und Beschreibung. */
    public function test_table_conforms_to_standard(): void
    {
        $this->assertSame([], TableKinds::problems('security_hold_requests'));
        foreach (Schema::getColumnListing('security_hold_requests') as $column) {
            $this->assertTrue(DataClasses::has('security_hold_requests', $column), $column);
        }
        $this->assertArrayHasKey('security_hold_requests', CoreDescriptions::TABLES);
    }
}
