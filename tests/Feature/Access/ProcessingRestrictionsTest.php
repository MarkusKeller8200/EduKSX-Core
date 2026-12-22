<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\ManifestRelease;
use EduKSX\Core\Access\ManifestReleases;
use EduKSX\Core\Access\ProcessingRestricted;
use EduKSX\Core\Access\ProcessingRestrictionLifted;
use EduKSX\Core\Access\ProcessingRestrictionRefused;
use EduKSX\Core\Access\ProcessingRestrictionReviewDue;
use EduKSX\Core\Access\ProcessingRestrictions;
use EduKSX\Core\Access\RestrictionWithdrawals;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Data\CoreDescriptions;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;

/**
 * Eingeschränkte Bearbeitung (docs/KONZEPT-ROLLEN.md E84; DB-Standard B13 EB1–EB8; #318) im lokalen Betrieb. Jeder
 * Test nennt die Regel, die er belegt (R35). Nur erfundene Referenzen.
 */
final class ProcessingRestrictionsTest extends TestCase
{
    use ApprovesSecondPerson;
    use AssertsConformance;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const RECORD = '0193a1b2-0000-7000-8000-0000000000e1';

    private const HIDDEN = '0193a1b2-0000-7000-8000-0000000000e2';

    private const SCOPES = ['class' => ['class-3a']];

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
        $app['config']->set('eduksx.access', self::manifest());
    }

    /** Beispiel eines Moduls: Schreibzugriff in der Reihenfolge nach B13 EB7 (#338). */
    protected function defineRoutes($router): void
    {
        Route::put('api/v1/pupils/{id}', function (Request $request, string $id) {
            $claim = LocalClaim::forAccount(self::ORG, (string) $request->header('X-Account'), CarbonImmutable::now()->getTimestamp() - 60);
            ProcessingRestrictions::assertWritable($claim, 'pupils', $id, self::SCOPES, 'pupils.read');
            if (! AccessCheck::decide($claim, new AccessRequest('pupils.read', self::ORG, self::SCOPES, [$id]))->allowed) {
                throw ProblemException::common(404, 'not_found');
            }
            if (! is_string($request->input('name'))) {
                throw ProblemException::common(422, 'validation_failed');
            }

            return ['data' => ['id' => $id]];
        });
        // Import ohne Claim: nur Schreibrecht, kein Leserecht (#346). `X-Leak` stellt ein fehlerhaftes Modul nach.
        Route::put('api/v1/import/pupils/{id}', function (Request $request, string $id) {
            if ($request->header('X-Leak') === 'unchecked') {
                return response()->json(['data' => ['id' => $id]])->header('ETag', '"v2"');
            }
            ProcessingRestrictions::assertWritableFor(self::ORG, 'pupils', $id, false, true);

            return response()->json(['data' => ['id' => $id]])->header('ETag', '"v2"');
        });
        // Sammelaufruf: je Element zählt das Leserecht (#346). Der Datensatz HIDDEN liegt ausserhalb des Geltungsbereichs.
        Route::post('api/v1/pupils/bulk', function (Request $request) {
            $claim = LocalClaim::forAccount(self::ORG, (string) $request->header('X-Account'), CarbonImmutable::now()->getTimestamp() - 60);
            $readable = [];
            foreach ((array) $request->input('ids') as $id) {
                $readable[(string) $id] = $id !== self::HIDDEN
                    && AccessCheck::decide($claim, new AccessRequest('pupils.read', self::ORG, self::SCOPES, [(string) $id]))->allowed;
            }
            if ($request->header('X-Leak') === 'all') {
                $readable = array_map(fn (): bool => true, $readable);   // fehlerhaft: Leserecht nicht je Element
            }
            $refused = ProcessingRestrictions::refusedForWrite(self::ORG, 'pupils', $readable, false);
            if ($refused !== []) {
                throw ProblemException::common(403, 'processing_restricted', '', [], ['ids' => $refused]);
            }

            return ['data' => array_map(fn (string $id, bool $read): array => ['id' => $id, 'result' => $read ? 'updated' : 'not_found'],
                array_keys($readable), $readable)];
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        self::role('konto-30', 'board.president');   // genehmigt auch die Rolle mit dem Recht (EA1)
        self::role('konto-10', 'administration.clerk');
        self::role('konto-10', 'governance.subject_access');
        self::role('konto-12', 'pedagogy.teacher');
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
        $ability = [
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'level', 'class'],
            'label' => 'Lernende lesen',
        ];

        return [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'pupils.read' => $ability,
                'pupils.restrict_processing' => [...$ability, 'inheritable' => false, 'delegable' => false, 'protection' => 'privileged',
                    'step_up' => true, 'label' => 'Bearbeitung von Lernenden einschränken'],
            ],
            'roles' => ['reader' => ['pupils.read'], 'restrictor' => ['pupils.restrict_processing', 'pupils.read']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'governance.subject_access' => ['restrictor']],
        ];
    }

    private static function role(string $subject, string $role): string
    {
        return self::approved(Assignments::request(new Assignment(Assignment::PERSON, $subject, self::ORG, $role, [], ['organization' => self::ORG],
            new DateTimeImmutable('2026-08-17T00:00:00Z')), 'konto-1'), $role, 'konto-30');
    }

    /** Claim mit frischem zweitem Faktor (E84 b). */
    private static function claim(string $subject, bool $fresh = true): RoleClaim
    {
        return LocalClaim::forAccount(self::ORG, $subject, $fresh ? CarbonImmutable::now()->getTimestamp() - 60 : null);
    }

    private static function restrict(string $subject = 'konto-10'): string
    {
        return ProcessingRestrictions::restrict(self::claim($subject), 'pupils', self::RECORD, self::SCOPES, 'DS-2026-031', '2027-03-01');
    }

    /** Schalter und Manifest gelten als lange beobachtet (ohne Wechsel). */
    private static function watched(): void
    {
        RestrictionWithdrawals::observe();
        DB::table(RestrictionWithdrawals::WATCH)->update(['mappings_switched_at' => null, 'restrict_changed_at' => null]);
    }

    private function assertRefused(callable $step, string $needle = ''): void
    {
        try {
            $step();
            $this->fail('Der Schritt hätte abgewiesen werden müssen.');
        } catch (ProcessingRestrictionRefused $e) {
            $this->assertStringContainsString($needle, implode(' ', $e->problems));
        }
    }

    /** @return list<array{result: string, details: array<string, mixed>}> */
    private static function logged(string $action): array
    {
        return array_values(array_map(fn (object $row): array => [
            'result' => (string) $row->result,
            'details' => (array) json_decode((string) $row->details, true),
        ], DB::table('security_events')->where('action', $action)->orderBy('id')->get()->all()));
    }

    /** E84 c, g: Setzen wirkt sofort, steht mit Geschäftsnummer, Ressource und Datensatz im Protokoll und meldet nur IDs. */
    public function test_restrict_takes_effect_immediately(): void
    {
        Event::fake([ProcessingRestricted::class]);
        $id = self::restrict();

        $this->assertTrue(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
        $this->assertSame([self::RECORD], ProcessingRestrictions::restricted(self::ORG, 'pupils', [self::RECORD, 'anderer-datensatz']));
        $this->assertSame($id, ProcessingRestrictions::find(self::ORG, 'pupils', self::RECORD));
        Event::assertDispatched(ProcessingRestricted::class, fn (ProcessingRestricted $e): bool => $e->restrictionId === $id && $e->recordId === self::RECORD);
        $entry = self::logged('access.processing.restricted')[0];
        $this->assertSame('ok', $entry['result']);
        $this->assertSame(['pupils', 'DS-2026-031', '2027-03-01', 'konto-10'],
            [$entry['details']['resource'], $entry['details']['case_ref'], $entry['details']['review_on'], $entry['details']['by']]);
        // Datensatz als leerbare Angabe ausserhalb der Kette (A7a Regel 10, #372)
        $this->assertArrayNotHasKey('record_id', $entry['details']);
        $this->assertSame(['record'], array_keys($entry['details']['erasable']));
        $this->assertSame('pupils/'.self::RECORD, DB::table('security_events')->where('action', 'access.processing.restricted')->value('erasable_value'));
        $this->assertSame('sensitive', SecurityRetention::category('access.processing.restricted'));   // E84 g: 5 Jahre
    }

    /** B13 EB3: Schreibzugriffe auf einen eingeschränkten Datensatz beantwortet das Modul mit 403 «processing_restricted». */
    public function test_problem_for_write_access(): void
    {
        $problem = ProcessingRestrictions::problem();

        $this->assertSame([403, 'processing_restricted', true], [$problem->status, $problem->problemCode, $problem->common]);
        $this->assertStringNotContainsString('DS-', $problem->getMessage());
    }

    /** Tabelle nach den Datenbank-Standards: Hilfstabelle, jede Spalte mit Datenklasse und Beschreibung. */
    public function test_table_conforms_to_standard(): void
    {
        $this->assertSame([], TableKinds::problems(ProcessingRestrictions::TABLE));
        foreach (Schema::getColumnListing(ProcessingRestrictions::TABLE) as $column) {
            $this->assertTrue(DataClasses::has(ProcessingRestrictions::TABLE, $column), $column);
        }
        $this->assertArrayHasKey(ProcessingRestrictions::TABLE, CoreDescriptions::TABLES);
        // Beobachtung für die Sperrfrist (F100 c) und Zeitpunkt der Ablösung (F100 d)
        $this->assertSame([], TableKinds::problems(RestrictionWithdrawals::WATCH));
        foreach (Schema::getColumnListing(RestrictionWithdrawals::WATCH) as $column) {
            $this->assertTrue(DataClasses::has(RestrictionWithdrawals::WATCH, $column), $column);
        }
        $this->assertArrayHasKey(RestrictionWithdrawals::WATCH, CoreDescriptions::TABLES);
        foreach (['access_mappings', 'access_manifest_releases'] as $table) {
            $this->assertTrue(DataClasses::has($table, 'superseded_at'), $table);
        }
    }

    /** E84 b, f: Nur mit dem Recht und frischem zweitem Faktor; Lehrpersonen mit Leserecht nie. Jede Ablehnung steht im Protokoll. */
    public function test_restrict_needs_the_right_and_step_up(): void
    {
        $this->assertRefused(fn () => ProcessingRestrictions::restrict(self::claim('konto-10', false), 'pupils', self::RECORD, self::SCOPES, 'DS-1', '2027-03-01'), 'zweite Faktor');
        $this->assertRefused(fn () => ProcessingRestrictions::restrict(self::claim('konto-12'), 'pupils', self::RECORD, self::SCOPES, 'DS-1', '2027-03-01'));
        $this->assertRefused(fn () => ProcessingRestrictions::restrict(self::claim('konto-1'), 'pupils', self::RECORD, self::SCOPES, 'DS-1', '2027-03-01'));   // E84 f
        $this->assertRefused(fn () => ProcessingRestrictions::restrict(self::claim('konto-10'), 'reports', self::RECORD, self::SCOPES, 'DS-1', '2027-03-01'));   // kein Recht im Manifest

        $this->assertFalse(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
        $this->assertSame(['denied', 'denied', 'denied', 'denied'], array_column(self::logged('access.processing.restricted'), 'result'));
    }

    /** E84 c, g: Geschäftsnummer ohne Namen, Überprüfung in der Zukunft und höchstens ein Jahr voraus; je Datensatz eine Einschränkung. */
    public function test_restrict_checks_its_input(): void
    {
        $claim = self::claim('konto-10');
        $this->assertRefused(fn () => ProcessingRestrictions::restrict($claim, 'pupils', self::RECORD, self::SCOPES, 'Gesuch von Anna Muster', '2027-03-01'), 'Geschäftsnummer');
        $this->assertRefused(fn () => ProcessingRestrictions::restrict($claim, 'pupils', self::RECORD, self::SCOPES, 'DS-1', '2026-12-18'), 'Überprüfung');
        $this->assertRefused(fn () => ProcessingRestrictions::restrict($claim, 'pupils', self::RECORD, self::SCOPES, 'DS-1', '2028-01-01'), 'Überprüfung');
        $this->assertRefused(fn () => ProcessingRestrictions::restrict($claim, 'pupils', 'anna@example.org', self::SCOPES, 'DS-1', '2027-03-01'), 'ungültig');
        $this->assertRefused(fn () => ProcessingRestrictions::restrict($claim, 'pupils', '756.1234.5678.97', self::SCOPES, 'DS-1', '2027-03-01'), 'technischen ID');
        $this->assertRefused(fn () => ProcessingRestrictions::restrict($claim, 'pupils', self::RECORD, self::SCOPES, 'Muster.Anna', '2027-03-01'), 'Ziffer');

        self::restrict();
        $this->assertRefused(fn () => self::restrict(), 'bereits');
        // ungültige Angaben stehen nie im Protokoll (E84 g)
        $this->assertStringNotContainsString('example.org', (string) json_encode(self::logged('access.processing.restricted')));
        $this->assertStringNotContainsString('Muster', (string) json_encode(self::logged('access.processing.restricted')));
        $this->assertStringNotContainsString('756.1234', (string) json_encode(self::logged('access.processing.restricted')));
        // Zahlen als technische ID gehen
        $this->assertNotSame('', ProcessingRestrictions::restrict($claim, 'pupils', '4711', self::SCOPES, 'DS-2', '2027-03-01'));
    }

    /** E84 d: Aufheben ist ein Antrag; bestätigen kann nur eine zweite Person mit demselben Recht. */
    public function test_lift_needs_a_second_person(): void
    {
        self::role('konto-11', 'administration.clerk');
        self::role('konto-11', 'governance.subject_access');
        Event::fake([ProcessingRestrictionLifted::class]);
        $id = self::restrict();

        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        $this->assertRefused(fn () => ProcessingRestrictions::requestLift(self::claim('konto-11'), $id, self::SCOPES), 'bereits beantragt');
        $this->assertRefused(fn () => ProcessingRestrictions::confirmLift(self::claim('konto-10'), $id, self::SCOPES), 'zweite Person');
        $this->assertRefused(fn () => ProcessingRestrictions::confirmLift(self::claim('konto-12'), $id, self::SCOPES));
        $this->assertTrue(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));

        ProcessingRestrictions::confirmLift(self::claim('konto-11'), $id, self::SCOPES);
        $this->assertFalse(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
        Event::assertDispatched(ProcessingRestrictionLifted::class, fn (ProcessingRestrictionLifted $e): bool => $e->restrictionId === $id);
        $this->assertContains('ok', array_column(self::logged('access.processing.lift_confirmed'), 'result'));
    }

    /** E84 d: Zurückziehen oder Ablehnen lässt die Einschränkung bestehen; offene Anträge verfallen nach 30 Tagen. */
    public function test_withdraw_and_expiry_keep_the_restriction(): void
    {
        $id = self::restrict();
        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        ProcessingRestrictions::rejectLift(self::claim('konto-10'), $id, self::SCOPES);
        $this->assertTrue(self::logged('access.processing.lift_rejected')[0]['details']['withdrawn']);
        $this->assertNull(DB::table(ProcessingRestrictions::TABLE)->where('id', $id)->value('lift_requested_at'));

        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-18T08:00:00Z'));
        $this->assertSame(1, ProcessingRestrictions::expire());
        $this->assertSame(0, ProcessingRestrictions::expire());
        $this->assertTrue(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
        $this->assertNull(DB::table(ProcessingRestrictions::TABLE)->where('id', $id)->value('lift_requested_by_id'));
    }

    /** E84 e: Einsicht nur mit fester Zweckkategorie; sie nennt die Leserechte, die gelten, und steht mit dem Zweck im Protokoll. */
    public function test_inspect_needs_a_purpose(): void
    {
        $id = self::restrict();

        $this->assertRefused(fn () => ProcessingRestrictions::inspect(self::claim('konto-10'), $id, self::SCOPES, 'neugier'), 'Zweck');
        $this->assertRefused(fn () => ProcessingRestrictions::inspect(self::claim('konto-12'), $id, self::SCOPES, ProcessingRestrictions::PURPOSE_SUBJECT));
        $this->assertSame(['pupils.read'], ProcessingRestrictions::inspect(self::claim('konto-10'), $id, self::SCOPES, ProcessingRestrictions::PURPOSE_SUBJECT));

        $entries = self::logged('access.processing.inspected');
        $this->assertSame(['denied', 'denied', 'ok'], array_column($entries, 'result'));
        $this->assertSame(ProcessingRestrictions::PURPOSE_SUBJECT, $entries[2]['details']['purpose']);
    }

    /** E84 h: Ohne zweite Person bestätigt das Schulpräsidium; es sieht nur Antrag, Geschäftsnummer und Datum. */
    public function test_approving_authority_confirms_without_a_second_person(): void
    {
        $id = self::restrict();
        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        $now = CarbonImmutable::now()->getTimestamp();

        $open = ProcessingRestrictions::openForAuthority(self::ORG, 'konto-30');
        $this->assertSame([['id', 'case_ref', 'requested_at']], array_map(array_keys(...), $open));
        $this->assertSame([$id, 'DS-2026-031'], [$open[0]['id'], $open[0]['case_ref']]);
        $this->assertRefused(fn () => ProcessingRestrictions::openForAuthority(self::ORG, 'konto-12'), 'Schulpräsidium');

        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', null), 'zweiten Faktor');
        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-12', $now - 60), 'Schulpräsidium');
        $this->assertTrue(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));

        ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $now - 60);
        $this->assertFalse(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
        $confirmed = array_values(array_filter(self::logged('access.processing.lift_confirmed'), fn (array $e): bool => $e['result'] === 'ok'));
        $this->assertTrue($confirmed[0]['details']['authority']);
        $this->assertSame('konto-30', $confirmed[0]['details']['by']);
    }

    /** E84 h: Gibt es eine zweite Person mit dem Recht, oder wurde es in den letzten 30 Tagen entzogen, bestätigt das Schulpräsidium nicht. */
    public function test_approving_authority_only_as_last_resort(): void
    {
        self::role('konto-11', 'administration.clerk');
        $other = self::role('konto-11', 'governance.subject_access');
        $id = self::restrict();
        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        $now = CarbonImmutable::now()->getTimestamp();

        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $now - 60), 'zweite Person');

        Assignments::revoke($other, 'konto-1');
        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $now - 60), '30 Tagen');
        $this->assertTrue(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
    }

    /** F87 a (#330): Den zweiten Faktor liest der Core aus der Sitzung; eine Unix-Zeit in der Zukunft gilt nie. */
    public function test_approving_authority_reads_the_second_factor_from_the_session(): void
    {
        $id = self::restrict();
        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        $now = CarbonImmutable::now()->getTimestamp();
        $request = Request::create('/');
        $request->setLaravelSession($this->app->make('session.store'));
        $request->setUserResolver(fn () => new GenericUser(['id' => 'konto-30']));

        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $request), 'zweiten Faktor');
        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $now + 3600), 'zweiten Faktor');
        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $now - RoleClaim::STEP_UP_MAX_AGE - 1), 'zweiten Faktor');
        $request->session()->put(StepUp::SESSION, $now - (StepUp::minutes() * 60) - 1);
        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $request), 'zweiten Faktor');
        $this->assertTrue(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));

        StepUp::confirmed($request);
        // die Sitzung gehört der bestätigenden Person, sonst zählt ihr zweiter Faktor nicht
        self::role('konto-31', 'board.president');
        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-31', $request), 'zweiten Faktor');
        ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $request);
        $this->assertFalse(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
    }

    /** F87 b (#330): Ein Entzug über die Zuordnung sperrt das Schulpräsidium 30 Tage, wie ein Entzug über die Zuweisung. */
    public function test_withdrawal_through_the_mapping_blocks_the_approving_authority(): void
    {
        config(['eduksx.access_mappings.enabled' => true]);
        ManifestReleases::baseline(self::ORG);   // freigegebener Stand des Manifests (R28)
        self::watched();
        $id = self::restrict();
        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        $now = CarbonImmutable::now('UTC');
        // Version 1 gab der Lehrperson das Recht; Version 2 (vor 5 Tagen) nahm es ihr wieder (konto-12 hat die Rolle)
        $old = self::mapping(1, ['pedagogy.teacher' => ['reader', 'restrictor']], 'superseded', $now->subDays(60), $now->subDays(5));
        self::mapping(2, ['pedagogy.teacher' => ['reader']], 'published', $now->subDays(5), $now->subDays(5));

        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $now->getTimestamp() - 60), '30 Tagen');
        $this->assertTrue(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));

        // liegt die Ablösung länger als 30 Tage zurück, ist der Weg wieder offen
        DB::table('access_mappings')->where('id', $old)->update(['updated_at' => $now->subDays(31)]);
        DB::table('access_mappings')->where('version', 2)->update(['published_at' => $now->subDays(31), 'updated_at' => $now->subDays(31)]);
        ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $now->getTimestamp() - 60);
        $this->assertFalse(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
    }

    /** F87 b (#330): Galt bis zur ersten Version die Vorlage, zählt auch sie als frühere Zuordnung. */
    public function test_withdrawal_through_the_first_mapping_counts_the_template(): void
    {
        config(['eduksx.access_mappings.enabled' => true]);
        ManifestReleases::baseline(self::ORG);   // freigegebener Stand des Manifests (R28)
        self::watched();
        $id = self::restrict();
        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        $now = CarbonImmutable::now('UTC');
        self::mapping(1, ['governance.subject_access' => ['reader']], 'published', $now->subDays(2), $now->subDays(2));

        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $now->getTimestamp() - 60), '30 Tagen');

        DB::table('access_mappings')->where('version', 1)->update(['published_at' => $now->subDays(31), 'updated_at' => $now->subDays(31)]);
        ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $now->getTimestamp() - 60);
        $this->assertFalse(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
    }

    /** F100 a (#340): Ein abgelöster Stand des Manifests, der einer Rolle das Recht gab, sperrt das Schulpräsidium 30 Tage. */
    public function test_withdrawal_through_a_manifest_release_blocks_the_approving_authority(): void
    {
        config(['eduksx.access_mappings.enabled' => true]);
        ManifestReleases::baseline(self::ORG);
        self::watched();
        $id = self::restrict();
        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        $now = CarbonImmutable::now('UTC');
        // der abgelöste Stand gab der Lehrperson das Recht über die Vorlage (konto-12 hat die Rolle)
        $former = self::manifest();
        $former['function_roles']['pedagogy.teacher'] = ['reader', 'restrictor'];
        $old = (string) Str::uuid7();
        DB::table('access_manifest_releases')->insert([
            'id' => $old, 'organization_id' => self::ORG, 'snapshot' => json_encode(ManifestRelease::snapshot($former)), 'auto_release' => false,
            'state' => 'superseded', 'requested_by_id' => 'konto-1', 'created_at' => $now->subDays(60), 'created_by_id' => 'konto-1',
            'updated_at' => $now->subDays(3), 'updated_by_id' => 'konto-1', 'superseded_at' => $now->subDays(3),
        ]);

        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $now->getTimestamp() - 60), '30 Tagen');
        $denied = array_values(array_filter(self::logged('access.processing.lift_confirmed'), fn (array $e): bool => $e['result'] === 'denied'));
        $this->assertSame(RestrictionWithdrawals::WITHDRAWN, end($denied)['details']['block']);

        // massgebend ist der Zeitpunkt der Ablösung, nicht ein späterer Schreibvorgang (F100 d)
        DB::table('access_manifest_releases')->where('id', $old)->update(['superseded_at' => $now->subDays(31)]);
        ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $now->getTimestamp() - 60);
        $this->assertFalse(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
    }

    /** F100 c (#340): Ein Wechsel des Schalters der Zuordnung sperrt das Schulpräsidium 30 Tage ab der ersten Beobachtung. */
    public function test_switching_the_mapping_blocks_the_approving_authority(): void
    {
        self::watched();   // beobachtet: ausgeschaltet
        $id = self::restrict();
        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        config(['eduksx.access_mappings.enabled' => true]);
        ManifestReleases::baseline(self::ORG);

        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', CarbonImmutable::now()->getTimestamp() - 60), '30 Tagen');
        $denied = array_values(array_filter(self::logged('access.processing.lift_confirmed'), fn (array $e): bool => $e['result'] === 'denied'));
        $this->assertSame(RestrictionWithdrawals::CONFIGURATION, end($denied)['details']['block']);
        $this->assertNotNull(DB::table(RestrictionWithdrawals::WATCH)->value('mappings_switched_at'));

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(31));
        ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', CarbonImmutable::now()->getTimestamp() - 60);
        $this->assertFalse(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
    }

    /** F100 a (#340): Ändert ein Update des Moduls die Rechte für die eingeschränkte Bearbeitung, sperrt das 30 Tage. */
    public function test_manifest_change_blocks_the_approving_authority(): void
    {
        self::watched();
        $id = self::restrict();
        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        $changed = self::manifest();
        $changed['abilities']['pupils.restrict_processing']['scope_types'] = ['organization', 'class'];
        config(['eduksx.access' => $changed]);
        $label = self::manifest();
        $label['abilities']['pupils.restrict_processing']['label'] = 'Anderer Text';

        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', CarbonImmutable::now()->getTimestamp() - 60), '30 Tagen');
        $this->assertNotNull(DB::table(RestrictionWithdrawals::WATCH)->value('restrict_changed_at'));

        // Beschriftungen und andere Rechte zählen nicht
        config(['eduksx.access' => self::manifest()]);
        self::watched();
        config(['eduksx.access' => $label]);
        $this->assertNull(RestrictionWithdrawals::observe()?->restrict_changed_at);
        $label['abilities']['pupils.read']['scope_types'] = ['organization', 'class'];
        config(['eduksx.access' => $label]);
        $this->assertNull(RestrictionWithdrawals::observe()?->restrict_changed_at);
    }

    /** F100 (#340): Eine Zuweisung, die in den letzten 30 Tagen abgelaufen ist, zählt wie ein Entzug. */
    public function test_expired_assignment_blocks_the_approving_authority(): void
    {
        self::watched();
        self::role('konto-11', 'administration.clerk');
        $other = self::role('konto-11', 'governance.subject_access');
        $id = self::restrict();
        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        $now = CarbonImmutable::now('UTC');
        DB::table('access_assignments')->where('id', $other)->update(['valid_until' => $now->subDays(2)]);

        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $now->getTimestamp() - 60), '30 Tagen');

        DB::table('access_assignments')->where('id', $other)->update(['valid_until' => $now->subDays(31)]);
        ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $now->getTimestamp() - 60);
        $this->assertFalse(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
    }

    /** F100 c, Auflage A4 (#340): Ohne Beobachtung bleibt der Weg gesperrt; die erste Beobachtung zählt Hinweise als Wechsel. */
    public function test_approving_authority_is_blocked_without_observation(): void
    {
        $id = self::restrict();
        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        Schema::drop(RestrictionWithdrawals::WATCH);

        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', CarbonImmutable::now()->getTimestamp() - 60), 'Betrieb benachrichtigen');
        $denied = array_values(array_filter(self::logged('access.processing.lift_confirmed'), fn (array $e): bool => $e['result'] === 'denied'));
        $this->assertSame(RestrictionWithdrawals::UNOBSERVED, end($denied)['details']['block']);
        $this->assertTrue(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
    }

    /** F100 e (#340): Die Unix-Zeit ist abgekündigt; der Hinweis im Log nennt weder Konto noch Zeitwert. */
    public function test_unix_time_for_the_second_factor_is_deprecated(): void
    {
        self::watched();
        $id = self::restrict();
        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        $at = CarbonImmutable::now()->getTimestamp() - 60;
        Log::spy();

        ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', $at);

        $this->assertFalse(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'abgekündigt')
            && $context === [] && ! str_contains($message, 'konto-30') && ! str_contains($message, (string) $at))->once();
    }

    /** Auflage A3 (#340): Ausgeschaltet, aber mit Stand des Manifests: Die erste Beobachtung zählt als Wechsel. */
    public function test_first_observation_counts_hints_as_a_switch(): void
    {
        config(['eduksx.access_mappings.enabled' => true]);
        ManifestReleases::baseline(self::ORG);
        config(['eduksx.access_mappings.enabled' => false]);

        $this->assertNotNull(RestrictionWithdrawals::observe()?->mappings_switched_at);
    }

    /**
     * Version der Zuordnung direkt anlegen (die Schritte bis zur Veröffentlichung prüft RoleMappingsTest).
     *
     * @param  array<string, list<string>>  $content
     */
    private static function mapping(int $version, array $content, string $state, CarbonImmutable $publishedAt, CarbonImmutable $updatedAt): string
    {
        $id = (string) Str::uuid7();
        DB::table('access_mappings')->insert([
            'id' => $id, 'organization_id' => self::ORG, 'version' => $version, 'base_version' => $version - 1,
            'content' => json_encode($content), 'fingerprint' => str_repeat('a', 64), 'manifest' => str_repeat('b', 64),
            'state' => $state, 'needs_approval' => false, 'published_at' => $publishedAt, 'created_at' => $publishedAt,
            'created_by_id' => 'konto-1', 'updated_at' => $updatedAt, 'updated_by_id' => 'konto-1',
        ]);

        return $id;
    }

    /** E84 h: Mit Ident ist der Weg über das Schulpräsidium noch nicht festgelegt; die Einschränkung bleibt. */
    public function test_approving_authority_only_in_local_operation(): void
    {
        $id = self::restrict();
        config(['eduksx.access_state.local' => false]);

        // mit Ident nur über den geprüften Claim der Anfrage (EA2, #339), nie über eine Konto-ID
        $this->assertRefused(fn () => ProcessingRestrictions::openForAuthority(self::ORG, 'konto-30'), 'geprüften Claim');
        $this->assertRefused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, 'konto-30', CarbonImmutable::now()->getTimestamp()), 'geprüften Claim');
        $this->assertSame(['denied'], array_column(self::logged('access.processing.authority_viewed'), 'result'));   // E84 g: jede Ablehnung
    }

    /** E84 c: Am Datum meldet der Lauf die Überprüfung einmal, nach 30 weiteren Tagen ein zweites Mal; die Einschränkung endet nie von selbst. */
    public function test_reviews_are_reported_and_escalated(): void
    {
        Event::fake([ProcessingRestrictionReviewDue::class]);
        $id = self::restrict();
        $this->assertSame(0, ProcessingRestrictions::reviewsDue());

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-03-01T07:35:00Z'));
        $this->assertSame(1, ProcessingRestrictions::reviewsDue());
        $this->assertSame(0, ProcessingRestrictions::reviewsDue());
        Event::assertDispatched(ProcessingRestrictionReviewDue::class, fn (ProcessingRestrictionReviewDue $e): bool => $e->restrictionId === $id && ! $e->escalated);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-03-31T07:35:00Z'));
        $this->assertSame(1, ProcessingRestrictions::reviewsDue());
        Event::assertDispatched(ProcessingRestrictionReviewDue::class, fn (ProcessingRestrictionReviewDue $e): bool => $e->escalated);
        $this->assertTrue(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));

        ProcessingRestrictions::review(self::claim('konto-10'), $id, self::SCOPES, '2027-09-01');
        $this->assertNull(DB::table(ProcessingRestrictions::TABLE)->where('id', $id)->value('review_reported_at'));
    }

    /** B13 EB6, DB-Standard B3: Mit dem Datensatz entfällt die Einschränkung; mit dem Konto der Bezug auf die Person. */
    public function test_deletion_of_record_and_account(): void
    {
        $id = self::restrict();
        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);

        $this->assertSame(2, ProcessingRestrictions::forget('konto-10'));
        $expired = self::logged('access.processing.lift_expired')[0]['details'];
        $this->assertTrue($expired['account_deleted']);
        $this->assertStringNotContainsString('konto-10', (string) json_encode($expired));
        $row = DB::table(ProcessingRestrictions::TABLE)->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertNull($row->restricted_by_id);
        $this->assertNull($row->lift_requested_by_id);

        $this->assertTrue(ProcessingRestrictions::forgetRecord(self::ORG, 'pupils', self::RECORD));
        $this->assertFalse(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
        $removed = self::logged('access.processing.removed')[0];
        $this->assertSame('ok', $removed['result']);
        $this->assertSame(['resource' => 'pupils'], $removed['details']);   // #338: ohne Datensatz
        $this->assertStringNotContainsString(self::RECORD, (string) json_encode(DB::table('security_events')->where('action', 'access.processing.removed')->first()));
        $this->assertFalse(ProcessingRestrictions::forgetRecord(self::ORG, 'pupils', self::RECORD));
    }

    /** B13 EB7, DB-E30 (#338): Ohne Leserecht verrät der Schreibzugriff die Einschränkung nie; mit Leserecht wird nie geschrieben. */
    public function test_write_guard_checks_read_right_first(): void
    {
        $id = self::restrict();
        $nobody = LocalClaim::forAccount(self::ORG, 'konto-77', null);

        // ohne Lese- und Schreibrecht: kein processing_restricted, das Modul antwortet wie ohne Einschränkung
        ProcessingRestrictions::assertWritable($nobody, 'pupils', self::RECORD, self::SCOPES, 'pupils.read');
        ProcessingRestrictions::assertWritableFor(self::ORG, 'pupils', self::RECORD, false, false);

        // mit Leserecht, oder mit Schreibrecht ohne Leserecht (Import, Servicekonto): nie ausgeführt
        foreach ([
            fn () => ProcessingRestrictions::assertWritable(self::claim('konto-12'), 'pupils', self::RECORD, self::SCOPES, 'pupils.read'),
            fn () => ProcessingRestrictions::assertWritableFor(self::ORG, 'pupils', self::RECORD, true, false),
            fn () => ProcessingRestrictions::assertWritableFor(self::ORG, 'pupils', self::RECORD, false, true),
        ] as $step) {
            try {
                $step();
                $this->fail('Erwartet: processing_restricted.');
            } catch (ProblemException $e) {
                $this->assertSame(403, $e->status);
                $this->assertSame('processing_restricted', $e->problemCode);
            }
        }

        // ohne Einschränkung: nichts
        ProcessingRestrictions::forgetRecord(self::ORG, 'pupils', self::RECORD);
        ProcessingRestrictions::assertWritable(self::claim('konto-12'), 'pupils', self::RECORD, self::SCOPES, 'pupils.read');
        ProcessingRestrictions::assertWritableFor(self::ORG, 'pupils', self::RECORD, true, true);
        $this->assertNotSame('', $id);
    }

    /** DB-E33 (#373): Ein abgewiesener Schreibversuch steht einmal im Protokoll, nur wenn wirklich abgewiesen wird. */
    public function test_refused_write_is_logged_once(): void
    {
        $id = self::restrict();
        $nobody = LocalClaim::forAccount(self::ORG, 'konto-77', null);
        ProcessingRestrictions::assertWritable($nobody, 'pupils', self::RECORD, self::SCOPES, 'pupils.update');
        ProcessingRestrictions::assertWritableFor(self::ORG, 'pupils', self::RECORD, false, false, new Actor('service', null), 'pupils.import');
        $this->assertSame([], self::logged(ProcessingRestrictions::WRITE_REFUSED));   // Auflage 11: ohne Lese- und Schreibrecht nie

        for ($i = 0; $i < 3; $i++) {
            try {
                ProcessingRestrictions::assertWritable(self::claim('konto-12'), 'pupils', self::RECORD, self::SCOPES, 'pupils.update');
                $this->fail('Erwartet: processing_restricted.');
            } catch (ProblemException $e) {
                $this->assertSame('processing_restricted', $e->problemCode);
            }
        }
        $entries = self::logged(ProcessingRestrictions::WRITE_REFUSED);
        $this->assertCount(1, $entries);   // Auflage 15: gleiche Versuche zusammengefasst
        $this->assertSame('denied', $entries[0]['result']);
        $this->assertSame(['resource' => 'pupils', 'restriction' => $id, 'ability' => 'pupils.update', 'by' => 'konto-12'],
            array_diff_key($entries[0]['details'], ['erasable' => true]));
        $row = DB::table('security_events')->where('action', ProcessingRestrictions::WRITE_REFUSED)->first();
        $this->assertNotNull($row);
        $this->assertSame([ProcessingRestrictions::TARGET, $id, 'pupils/'.self::RECORD], [$row->target_type, $row->target_id, $row->erasable_value]);
        $this->assertStringNotContainsString('DS-2026-031', (string) $row->details);   // keine Geschäftsnummer, keine Nutzdaten
        $this->assertSame('security', SecurityRetention::category(ProcessingRestrictions::WRITE_REFUSED, 'denied'));   // 12 Monate

        // Import mit nur Schreibrecht: eigener Akteur, eigenes Recht, eigener Eintrag
        try {
            ProcessingRestrictions::assertWritableFor(self::ORG, 'pupils', self::RECORD, false, true, new Actor('service', '0193a1b2-0000-7000-8000-0000000000f1'), 'pupils.import');
            $this->fail('Erwartet: processing_restricted.');
        } catch (ProblemException) {
        }
        $import = DB::table('security_events')->where('action', ProcessingRestrictions::WRITE_REFUSED)->orderByDesc('id')->first();
        $this->assertNotNull($import);
        $this->assertSame(['service', '0193a1b2-0000-7000-8000-0000000000f1'], [$import->actor_type, $import->actor_id]);
        $this->assertSame('pupils.import', json_decode((string) $import->details, true)['ability']);
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** DB-E33 (#373, Auflage 15): Ein Sammelaufruf ergibt einen Eintrag mit Anzahl, ohne Datensatz-IDs. */
    public function test_bulk_refusal_is_one_entry_with_count(): void
    {
        self::restrict();
        ProcessingRestrictions::restrict(self::claim('konto-10'), 'pupils', self::HIDDEN, self::SCOPES, 'DS-2026-032', '2027-03-01');

        $this->assertSame([], ProcessingRestrictions::refusedForWrite(self::ORG, 'pupils', [self::RECORD => false, self::HIDDEN => false], false));
        $this->assertSame([], self::logged(ProcessingRestrictions::WRITE_REFUSED));

        $refused = ProcessingRestrictions::refusedForWrite(self::ORG, 'pupils', [self::RECORD => true, self::HIDDEN => true, '0193a1b2-0000-7000-8000-0000000000e9' => true], false,
            new Actor('user', '0193a1b2-0000-7000-8000-0000000000f2'), 'pupils.update');
        sort($refused);
        $this->assertSame([self::RECORD, self::HIDDEN], $refused);
        $entries = self::logged(ProcessingRestrictions::WRITE_REFUSED);
        $this->assertCount(1, $entries);
        $this->assertSame(['resource' => 'pupils', 'ability' => 'pupils.update', 'count' => 2], $entries[0]['details']);
        $row = DB::table('security_events')->where('action', ProcessingRestrictions::WRITE_REFUSED)->first();
        $this->assertNotNull($row);
        $this->assertNull($row->erasable_value);
        $this->assertNull($row->target_id);
    }

    /** DB-E32 (#372): Nach dem Löschen nennt kein Eintrag den Datensatz mehr; Geschäftsnummer bleibt, die Kette ist gültig. */
    public function test_forget_record_clears_the_reference(): void
    {
        $id = self::restrict();
        try {
            ProcessingRestrictions::assertWritable(self::claim('konto-12'), 'pupils', self::RECORD, self::SCOPES, 'pupils.update');
        } catch (ProblemException) {
        }
        ProcessingRestrictions::requestLift(self::claim('konto-10'), $id, self::SCOPES);
        // früher aufgehobene Einschränkung: Zeile weg, Einträge stehen noch
        DB::table(ProcessingRestrictions::TABLE)->where('id', $id)->delete();
        $this->assertGreaterThanOrEqual(3, DB::table('security_events')->where('erasable_value', 'pupils/'.self::RECORD)->count());

        $this->assertFalse(ProcessingRestrictions::forgetRecord(self::ORG, 'pupils', self::RECORD));   // Auflage 7: auch ohne Einschränkung

        $this->assertSame(0, DB::table('security_events')->where('erasable_value', 'like', '%'.self::RECORD.'%')->count());
        $this->assertSame(0, DB::table('security_events')->where('details', 'like', '%'.self::RECORD.'%')->count());
        $restricted = self::logged('access.processing.restricted')[0]['details'];
        $this->assertSame(['DS-2026-031', 'konto-10'], [$restricted['case_ref'], $restricted['by']]);
        $this->assertNull(DB::table('security_events')->where('action', 'access.processing.restricted')->value('erasable_salt'));
        $check = SecurityLog::verify();
        $this->assertTrue($check['valid']);
        $this->assertGreaterThanOrEqual(3, $check['cleared']);
        $proof = self::logged('security_log.erasable_cleared');
        $this->assertCount(1, $proof);
        $this->assertSame($check['cleared'], $proof[0]['details']['cleared']);
        $this->assertStringNotContainsString(self::RECORD, (string) json_encode($proof));
    }

    /** DB-E32 (#372, Auflage 8): Ein Halt geht vor; geleert wird beim Aufheben. Geänderter Wert bricht die Kette. */
    public function test_hold_defers_clearing_and_tampering_breaks_the_chain(): void
    {
        $id = self::restrict();
        $hold = SecurityHolds::place(self::ORG, 'ISV-2026-020', SecurityHolds::INCIDENT, ['target' => ['type' => ProcessingRestrictions::TARGET, 'id' => $id]], now()->addMonth());

        ProcessingRestrictions::forgetRecord(self::ORG, 'pupils', self::RECORD);
        $this->assertSame('pupils/'.self::RECORD, DB::table('security_events')->where('action', 'access.processing.restricted')->value('erasable_value'));
        $this->assertTrue(SecurityLog::verify()['valid']);

        SecurityHolds::release(self::ORG, $hold);
        $this->assertNull(DB::table('security_events')->where('action', 'access.processing.restricted')->value('erasable_value'));
        $this->assertTrue(SecurityLog::verify()['valid']);

        // geänderter Wert: Verweis passt nicht, Fehler; Salz ohne Wert ebenso
        $other = self::restrict();
        DB::table('security_events')->where('target_id', $other)->where('action', 'access.processing.restricted')->update(['erasable_value' => 'pupils/0193a1b2-0000-7000-8000-0000000000e3']);
        $this->assertFalse(SecurityLog::verify()['valid']);
        DB::table('security_events')->where('target_id', $other)->where('action', 'access.processing.restricted')->update(['erasable_value' => null, 'erasable_salt' => null]);
        $this->assertTrue(SecurityLog::verify()['valid']);   // geleert: gültig
    }

    /** #410: Ein zweiter Halt trägt das vorgemerkte Leeren weiter; geleert wird mit dem letzten Halt. */
    public function test_second_hold_keeps_the_pending_clearing(): void
    {
        $id = self::restrict();
        $select = ['target' => ['type' => ProcessingRestrictions::TARGET, 'id' => $id]];
        $value = fn (): mixed => DB::table('security_events')->where('action', 'access.processing.restricted')->value('erasable_value');
        $first = SecurityHolds::place(self::ORG, 'ISV-2026-021', SecurityHolds::INCIDENT, $select, now()->addMonth());
        ProcessingRestrictions::forgetRecord(self::ORG, 'pupils', self::RECORD);
        $second = SecurityHolds::place(self::ORG, 'ISV-2026-022', SecurityHolds::INCIDENT, $select, now()->addMonth());
        $this->assertTrue((bool) DB::table('security_hold_entries')->where('security_hold_id', $second)->value('clear_erasable'));

        // Halt von vor #410 ohne Vormerkung: sie geht beim Aufheben des ersten über
        DB::table('security_hold_entries')->where('security_hold_id', $second)->update(['clear_erasable' => false]);
        SecurityHolds::release(self::ORG, $first);
        $this->assertSame('pupils/'.self::RECORD, $value());
        SecurityHolds::release(self::ORG, $second);
        $this->assertNull($value());
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** A7a Regel 1, 10 (#372, Q9): Die Hülle leert Wert und Salz mit. */
    public function test_hull_clears_the_erasable_columns(): void
    {
        self::restrict();
        $row = DB::table('security_events')->where('action', 'access.processing.restricted')->first();
        $this->assertNotNull($row);
        SecurityRetention::erase([(int) $row->id]);
        $hull = DB::table('security_events')->where('id', $row->id)->first();
        $this->assertNotNull($hull);
        $this->assertSame([null, null], [$hull->erasable_value, $hull->erasable_salt]);
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** A7a Regel 10 h (#372): Ältere Einträge mit der Referenz im verketteten Inhalt werden zur Hülle. */
    public function test_legacy_entries_become_hulls(): void
    {
        SecurityLog::step('access.processing.inspected', ['type' => ProcessingRestrictions::TARGET, 'id' => '0193a1b2-0000-7000-8000-0000000000d1'], 'ok', self::ORG,
            ['resource' => 'pupils', 'record_id' => self::RECORD, 'purpose' => 'correction'], null, new Actor('user', null));
        SecurityLog::step('access.processing.inspected', ['type' => ProcessingRestrictions::TARGET, 'id' => '0193a1b2-0000-7000-8000-0000000000d2'], 'ok', self::ORG,
            ['resource' => 'grades', 'record_id' => self::RECORD, 'purpose' => 'correction'], null, new Actor('user', null));

        ProcessingRestrictions::forgetRecord(self::ORG, 'pupils', self::RECORD);

        $this->assertSame(1, DB::table('security_events')->where('action', 'access.processing.inspected')->count());   // nur die andere Ressource bleibt
        $this->assertSame(1, DB::table('security_events')->whereNotNull('erased_at')->count());
        $this->assertSame(1, self::logged('security_log.erasable_cleared')[0]['details']['erased']);   // Nachweis mit Anzahl
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** B13 EB7, EB8 (#338): Der Konformitätstest belegt die Reihenfolge an einem Endpunkt des Moduls. */
    public function test_conformance_checks_the_order_at_the_endpoint(): void
    {
        $toggle = function (bool $on): void {
            ProcessingRestrictions::forgetRecord(self::ORG, 'pupils', self::RECORD);
            if ($on) {
                self::restrict();
            }
        };
        $this->assertProcessingRestrictionOrderConforms(
            function (bool $on) use ($toggle) {
                $toggle($on);

                return $this->putJson('api/v1/pupils/'.self::RECORD, ['name' => 'Beispiel'], ['X-Account' => 'konto-77']);
            },
            function (bool $on) use ($toggle) {
                $toggle($on);

                return $this->putJson('api/v1/pupils/'.self::RECORD, [], ['X-Account' => 'konto-12']);
            },
            function (bool $on) use ($toggle) {
                $toggle($on);

                return $this->putJson('api/v1/import/pupils/'.self::RECORD, ['name' => 'Beispiel']);
            },
            fn (bool $hidden, bool $visible) => $this->bulk($hidden, $visible),
        );
    }

    /**
     * Sammelaufruf mit einem verborgenen und einem sichtbaren Element; die Argumente schränken sie ein.
     *
     * @param  array<string, string>  $headers
     */
    private function bulk(bool $hidden, bool $visible, array $headers = []): TestResponse
    {
        ProcessingRestrictions::forgetRecord(self::ORG, 'pupils', self::RECORD);
        ProcessingRestrictions::forgetRecord(self::ORG, 'pupils', self::HIDDEN);
        if ($visible) {
            self::restrict();
        }
        if ($hidden) {
            ProcessingRestrictions::restrict(self::claim('konto-10'), 'pupils', self::HIDDEN, self::SCOPES, 'DS-2026-032', '2027-03-01');
        }

        return $this->postJson('api/v1/pupils/bulk', ['ids' => [self::HIDDEN, self::RECORD]], ['X-Account' => 'konto-12', ...$headers]);
    }

    /** B13 EB7 (#346): Der Konformitätstest erkennt Kopfzeilen, «nur Schreibrecht» und Sammelaufrufe, die etwas verraten. */
    public function test_conformance_fails_for_endpoints_that_leak(): void
    {
        $toggle = function (bool $on): void {
            ProcessingRestrictions::forgetRecord(self::ORG, 'pupils', self::RECORD);
            if ($on) {
                self::restrict();
            }
        };
        $withoutRead = function (bool $on) use ($toggle) {
            $toggle($on);

            return $this->putJson('api/v1/pupils/'.self::RECORD, ['name' => 'Beispiel'], ['X-Account' => 'konto-77']);
        };
        $withReadInvalid = function (bool $on) use ($toggle) {
            $toggle($on);

            return $this->putJson('api/v1/pupils/'.self::RECORD, [], ['X-Account' => 'konto-12']);
        };
        $fails = function (Closure $check, string $expected): void {
            try {
                $check();
            } catch (AssertionFailedError $e) {
                $this->assertStringContainsString($expected, $e->getMessage());

                return;
            }
            $this->fail("Erwartet: Der Konformitätstest schlägt fehl ({$expected}).");
        };

        // Kopfzeile: gleiche Antwort, aber ein ETag nur mit Einschränkung
        $fails(fn () => $this->assertProcessingRestrictionOrderConforms(
            function (bool $on) use ($withoutRead) {
                $response = $withoutRead($on);
                if ($on) {
                    $response->headers->set('ETag', '"v1"');
                }

                return $response;
            },
            $withReadInvalid,
        ), 'Kopfzeile etag');

        // Abweisung mit Location
        $fails(fn () => $this->assertProcessingRestrictionOrderConforms(
            $withoutRead,
            function (bool $on) use ($withReadInvalid) {
                $response = $withReadInvalid($on);
                $response->headers->set('Location', '/api/v1/pupils/'.self::RECORD);

                return $response;
            },
        ), 'Kopfzeile Location');

        // Abweisung mit Geschäftsnummer
        $fails(fn () => $this->assertProcessingRestrictionOrderConforms(
            $withoutRead,
            function (bool $on) use ($withReadInvalid) {
                $response = $withReadInvalid($on);
                if ($on) {
                    $response->setContent((string) json_encode([...(array) json_decode((string) $response->getContent(), true), 'case_ref' => 'DS-2026-031']));
                }

                return $response;
            },
        ), 'keine weiteren Felder');

        // nur Schreibrecht: Das Modul schreibt, ohne die Einschränkung zu prüfen
        $fails(fn () => $this->assertProcessingRestrictionOrderConforms($withoutRead, $withReadInvalid,
            function (bool $on) use ($toggle) {
                $toggle($on);

                return $this->putJson('api/v1/import/pupils/'.self::RECORD, ['name' => 'Beispiel'], ['X-Leak' => 'unchecked']);
            },
        ), 'Nur mit Schreibrecht');

        // Sammelaufruf: Leserecht nicht je Element, das verborgene Element verrät seine Einschränkung
        $fails(fn () => $this->assertProcessingRestrictionOrderConforms($withoutRead, $withReadInvalid, null,
            fn (bool $hidden, bool $visible) => $this->bulk($hidden, $visible, ['X-Leak' => 'all']),
        ), 'Sammelaufruf, Element ohne Leserecht');
    }

    /** B13 EB7 (#338): Im Sammelaufruf zählt das Leserecht je Element. */
    public function test_bulk_write_counts_read_right_per_element(): void
    {
        self::restrict();
        $other = '0193a1b2-0000-7000-8000-0000000000e2';
        ProcessingRestrictions::restrict(self::claim('konto-10'), 'pupils', $other, self::SCOPES, 'DS-2026-032', '2027-03-01');
        $free = '0193a1b2-0000-7000-8000-0000000000e3';

        $this->assertSame([self::RECORD], ProcessingRestrictions::refusedForWrite(self::ORG, 'pupils', [self::RECORD => true, $other => false, $free => true], false));
        $refused = ProcessingRestrictions::refusedForWrite(self::ORG, 'pupils', [self::RECORD => false, $other => false, $free => false], true);
        sort($refused);
        $this->assertSame([self::RECORD, $other], $refused);
        $this->assertSame([], ProcessingRestrictions::refusedForWrite(self::ORG, 'pupils', [self::RECORD => false, $other => false], false));
    }

    /** E84 g gestuft (#338): Schritte 5 Jahre, abgewiesene Versuche, Erinnerungen und die Übersicht des Schulpräsidiums 12 Monate. */
    public function test_retention_is_graded(): void
    {
        foreach (['restricted', 'reviewed', 'lift_requested', 'lift_confirmed', 'lift_rejected', 'lift_expired', 'inspected', 'removed'] as $step) {
            $this->assertSame('sensitive', SecurityRetention::category('access.processing.'.$step, 'ok'), $step);
            $this->assertSame('security', SecurityRetention::category('access.processing.'.$step, 'denied'), $step);
        }
        foreach (['review_due', 'review_escalated', 'authority_viewed'] as $step) {
            $this->assertSame('security', SecurityRetention::category('access.processing.'.$step, 'ok'), $step);
        }
        $this->assertSame('sensitive', SecurityRetention::category('access.processing.restricted', 'failed'));   // technisch gescheitert: Frist des Schritts
        $this->assertSame('roles', SecurityRetention::category('access.assignment.granted', 'denied'));   // andere Bereiche unverändert

        $id = self::restrict();
        $this->assertRefused(fn () => ProcessingRestrictions::requestLift(self::claim('konto-12'), $id, self::SCOPES));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMonths(13));
        SecurityRetention::run();

        $kept = DB::table('security_events')->where('action', 'like', 'access.processing.%')->whereNull('erased_at')->pluck('result')->all();
        $this->assertSame(['ok'], array_values(array_unique(array_map(strval(...), $kept))));
        $this->assertSame(0, DB::table('security_events')->whereNull('erased_at')->where('action', 'like', 'access.processing.%')->where('result', 'denied')->count());
    }
}
