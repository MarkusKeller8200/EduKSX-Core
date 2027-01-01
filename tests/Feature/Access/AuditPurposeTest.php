<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\AuditLog;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Http\Controllers\AccessAuditController;
use EduKSX\Core\Security\AuditPurpose;
use EduKSX\Core\Security\Disclosures;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityLogReader;
use EduKSX\Core\Security\ServiceAuditReader;
use EduKSX\Core\Service\ServiceAccountAudit;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Protokoll der Schule: Zweck und Geschäftsnummer (#436, AI3), Zugriffe von Diensten (#558, DT7), Auskunft zu einem Datensatz (#299).
 */
final class AuditPurposeTest extends TestCase
{
    use ApprovesSecondPerson;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const RECORD = '0193a1b2-0000-7000-8000-00000000d001';

    private const FOREIGN = '0193a1b2-0000-7000-8000-0000000000ff';

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'access-state', 'access-assignments', 'service-accounts'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $app['config']->set('eduksx.access_mappings.enabled', true);
        $app['config']->set('eduksx.access_admin.enabled', true);
        $app['config']->set('eduksx.access_admin.middleware', ['web']);
        $app['config']->set('eduksx.access', [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [], 'roles' => [], 'function_roles' => [],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        // das «Modul»: sagt nur, wer handelt; hier steht das Konto der Einfachheit halber in einer Kopfzeile
        AccessAdmin::using(fn (Request $request): array => ['organization' => self::ORG, 'account' => (string) $request->header('X-Konto')]);
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        self::role('konto-5', 'governance.data_owner');
        self::role('konto-8', 'ict.application_manager');
        self::role('konto-9', 'governance.security_officer');
        self::role('konto-17', 'pedagogy.class_teacher');
    }

    protected function tearDown(): void
    {
        AccessAdmin::using(null);
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private static function role(string $subject, string $role): string
    {
        return self::approved(Assignments::request(new Assignment('person', $subject, self::ORG, $role, [], ['organization' => self::ORG],
            new DateTimeImmutable('2026-08-17T00:00:00Z')), 'konto-1'), $role, 'konto-5');
    }

    /** @return array<string, string> */
    private static function as(string $account): array
    {
        return ['X-Konto' => $account];
    }

    private static function purpose(): AuditPurpose
    {
        return new AuditPurpose(AuditPurpose::SUBJECT_ACCESS, 'AUS-2027-3');
    }

    private function choose(): void
    {
        $this->post('/rechte/protokoll/zweck', ['zweck' => 'subject_access', 'geschaeftsnummer' => 'AUS-2027-3'], self::as('konto-9'))->assertSessionHasNoErrors();
    }

    /** @param  array<string, mixed>  $details */
    private static function service(string $action, array $details, string $organization = self::ORG, string $result = 'ok'): void
    {
        ServiceAccountAudit::query()->create(['action' => $action, 'actor_label' => 'Ident', 'details' => $details, 'result' => $result, 'organization_id' => $organization]);
    }

    public function test_purpose_is_fixed_and_the_case_holds_no_name(): void
    {
        foreach ([['neugier', 'ISV-1'], ['incident', ''], ['incident', 'Lea Muster'], ['incident', 'Muster'], ['incident', "ISV-1\n"], ['incident', str_repeat('1', 51)]] as [$category, $case]) {
            try {
                new AuditPurpose($category, $case);
                $this->fail("{$category} {$case}");
            } catch (InvalidArgumentException) {
                $this->assertNotSame([], AuditPurpose::problems($category, $case));
            }
        }
        $this->assertSame(['purpose' => 'subject_access', 'case' => 'AUS-2027-3'], self::purpose()->details());
    }

    public function test_purpose_ends_and_belongs_to_one_account(): void
    {
        $this->choose();
        $this->get('/rechte/protokoll', self::as('konto-9'))->assertOk()->assertSee('Zweck: Auskunft an eine betroffene Person, Geschäftsnummer AUS-2027-3.')->assertSee('Auskunft zu einem Datensatz');
        $entry = json_decode((string) DB::table('security_events')->where('action', 'access.audit.viewed')->value('details'), true);
        $this->assertSame(['subject_access', 'AUS-2027-3'], [$entry['purpose'], $entry['case']]);

        $stored = session(AccessAuditController::PURPOSE);
        $this->withSession([AccessAuditController::PURPOSE => ['who' => ['organization' => self::ORG, 'account' => 'konto-1']] + $stored])
            ->get('/rechte/protokoll', self::as('konto-9'))->assertOk()->assertSee('Zweck angeben');
        $this->choose();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(60));
        $this->travelTo(CarbonImmutable::now());
        $this->get('/rechte/protokoll', self::as('konto-9'))->assertOk()->assertSee('Zweck angeben')->assertDontSee('AUS-2027-3');
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.audit.viewed')->where('result', 'ok')->count());
    }

    public function test_sign_ins_only_by_explicit_choice(): void
    {
        foreach (['login.succeeded', 'logout.succeeded', 'session.expired', 'breakglass.login', 'auth.login', 'mfa.step_up', 'step_up.succeeded', 'access.account.suspended'] as $action) {
            SecurityLog::step($action, null, 'ok', self::ORG, [], null, new Actor('user', self::RECORD));
        }
        $actions = fn (array $rows): array => array_values(array_intersect(array_column($rows, 1), ['login.succeeded', 'logout.succeeded', 'session.expired', 'breakglass.login', 'auth.login', 'mfa.step_up', 'step_up.succeeded', 'access.account.suspended']));
        $this->assertSame(['access.account.suspended'], $actions(AuditLog::export(self::ORG, 'konto-9', self::purpose(), [], 'Auftrag 1')['rows']));
        $this->assertCount(8, $actions(AuditLog::export(self::ORG, 'konto-9', self::purpose(), [], 'Auftrag 1', true)['rows']));
        $this->assertSame([], SecurityLogReader::all(self::ORG, self::purpose(), ['action' => 'login.'])['entries'], 'auch beim direkten Lesen');

        $this->choose();
        $fresh = [StepUp::SESSION => now()->getTimestamp()];
        $form = ['begruendung' => 'Auftrag 1', 'format' => 'csv'];
        $file = (string) $this->withSession($fresh)->post('/rechte/protokoll/export', $form, self::as('konto-9'))->assertOk()->getContent();
        $this->assertStringContainsString('Ohne An- und Abmeldungen exportiert.', $file);
        $this->assertStringNotContainsString('login.succeeded', $file);
        $this->assertStringContainsString('login.succeeded', (string) $this->withSession($fresh)->post('/rechte/protokoll/export', $form + ['anmeldungen' => '1'], self::as('konto-9'))->getContent());
        $this->assertSame([false, true, false, true], DB::table('security_events')->where('action', 'access.audit.exported')->orderBy('id')->pluck('details')->map(fn (string $d): mixed => json_decode($d, true)['sign_ins'])->all());
    }

    public function test_school_sees_only_its_own_services(): void
    {
        self::service('service.access', ['service' => 'eigener-dienst', 'organization' => self::ORG, 'scopes' => ['demo:terms.read']]);
        self::service('service.records', ['service' => 'eigener-dienst', 'scopes' => ['demo:health.read'], 'selection' => 'dossiers.all', 'count' => 420]);
        self::service('service.access', ['service' => 'fremder-dienst', 'organization' => self::FOREIGN, 'scopes' => ['demo:terms.read']], self::FOREIGN);
        self::service('service.scopes', ['service' => 'verwaltung-nicht-gezeigt']);

        $this->get('/rechte/protokoll/dienste', self::as('konto-17'))->assertForbidden();
        $this->get('/rechte/protokoll/dienste', self::as('konto-9'))->assertOk()->assertSee('Zweck angeben')->assertDontSee('eigener-dienst');
        $this->post('/rechte/protokoll/zweck', ['zweck' => 'supervision', 'geschaeftsnummer' => 'AUF-1', 'zurueck' => 'dienste'], self::as('konto-9'))->assertRedirect('/rechte/protokoll/dienste');
        $this->get('/rechte/protokoll/dienste', self::as('konto-9'))->assertOk()->assertSee('eigener-dienst')->assertSee('420')->assertDontSee('fremder-dienst')->assertDontSee('verwaltung-nicht-gezeigt')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/rechte/protokoll/dienste?nur=schuetzenswert&von=2020-01-01', self::as('konto-9'))->assertOk()->assertSee('Massenabruf')->assertDontSee('demo:terms.read');
        $this->get('/rechte/protokoll/dienste?von=falsch', self::as('konto-9'))->assertSessionHasErrors('filter');
        $this->assertSame(2, DB::table('security_events')->where('action', 'access.audit.viewed')->where('result', 'ok')->where('details', 'like', '%"source"%services%')->count());

        $form = ['begruendung' => 'Auftrag 1', 'format' => 'csv', 'quelle' => 'dienste'];
        $file = (string) $this->withSession([StepUp::SESSION => now()->getTimestamp()])->post('/rechte/protokoll/export', $form, self::as('konto-9'))->assertOk()->getContent();
        $this->assertStringContainsString('eigener-dienst', $file);
        $this->assertStringNotContainsString('fremder-dienst', $file);
        foreach ([['fremd' => 1], ['from' => 'gestern']] as $filter) {
            try {
                ServiceAuditReader::page(self::ORG, self::purpose(), $filter);
                $this->fail('Filter angenommen');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Servicekonten', $e->getMessage());
            }
        }
    }

    /** #669: Der Filter zählt Tage der Schule. 22:30 Uhr UTC am 30.07. ist 00:30 Uhr am 31.07. */
    public function test_filter_counts_local_days(): void
    {
        foreach (['2026-07-30T21:30:00Z' => 'abend', '2026-07-30T22:30:00Z' => 'nacht', '2026-07-31T21:59:59Z' => 'tagesende', '2026-07-31T22:00:00Z' => 'folgetag'] as $time => $name) {
            $this->travelTo(CarbonImmutable::parse($time));
            CarbonImmutable::setTestNow(CarbonImmutable::parse($time));
            self::service('service.access', ['service' => 'dienst-'.$name, 'scopes' => ['demo:terms.read']]);
            SecurityLog::step('demo.'.$name, null, 'ok', self::ORG, [], null, new Actor('system'));
        }
        $this->travelTo(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        $this->choose();
        $this->get('/rechte/protokoll?aktion=demo.&von=2026-07-31&bis=2026-07-31', self::as('konto-9'))->assertOk()
            ->assertSee('demo.nacht')->assertSee('demo.tagesende')->assertDontSee('demo.abend')->assertDontSee('demo.folgetag')->assertSee('Ganze Tage in der Ortszeit der Schule');
        $this->get('/rechte/protokoll/dienste?von=2026-07-31&bis=2026-07-31', self::as('konto-9'))->assertOk()
            ->assertSee('dienst-nacht')->assertSee('dienst-tagesende')->assertDontSee('dienst-abend')->assertDontSee('dienst-folgetag');
    }

    public function test_disclosure_for_a_record_names_accesses_without_content_or_person(): void
    {
        $person = '0193a1b2-0000-7000-8000-00000000a777';
        $other = '0193a1b2-0000-7000-8000-00000000d002';
        $details = ['ability' => 'pupils.read_protected', 'elevated' => true, 'category' => 'functional'];
        SecurityLog::step('access.decision.allowed', null, 'ok', self::ORG, $details + ['records' => [$other, strtoupper(self::RECORD)]], null, new Actor('user', $person));
        SecurityLog::step('access.decision.allowed', null, 'ok', self::ORG, $details + ['records' => [$other]], null, new Actor('user', $person));
        SecurityLog::step('access.decision.allowed', null, 'ok', self::FOREIGN, ['ability' => 'fremd.read'] + $details + ['records' => [self::RECORD]]);
        Disclosures::record(self::ORG, 'export', 'pupils.export', 'law', 'vsg-zh:§12', array_key_first(Disclosures::CATEGORIES), [self::RECORD]);
        self::service('service.records', ['service' => 'dienst-1', 'scopes' => ['demo:health.read'], 'records' => [self::RECORD], 'count' => 1]);
        self::service('service.records', ['service' => 'dienst-2', 'scopes' => ['demo:health.read'], 'selection' => 'dossiers.all', 'count' => 9]);
        self::service('service.records', ['service' => 'dienst-3', 'scopes' => ['demo:health.read'], 'records' => [self::RECORD], 'count' => 1], self::FOREIGN);

        $result = AuditLog::record(self::ORG, self::RECORD, 'konto-9', self::purpose());
        $this->assertSame(['disclosure.made', 'access.decision.allowed'], array_column($result['entries'], 'action'));
        $this->assertSame(['pupils.read_protected', 'functional', 'user'], [$result['entries'][1]['ability'], $result['entries'][1]['category'], $result['entries'][1]['by']]);
        $this->assertSame([['dienst-1'], 1, true], [array_column($result['services'], 'service'), $result['bulk'], $result['complete']]);
        $this->assertStringNotContainsString($person, (string) json_encode($result));
        $this->assertStringNotContainsString($other, (string) json_encode($result));
        $logged = DB::table('security_events')->where('action', 'access.audit.disclosed')->sole();
        $this->assertSame(['record', self::RECORD, 'ok'], [$logged->target_type, $logged->target_id, $logged->result]);

        $this->choose();
        $this->post('/rechte/protokoll/datensatz', ['datensatz' => self::RECORD], self::as('konto-9'))->assertOk()->assertSee('dienst-1')->assertSee('pupils.read_protected')
            ->assertDontSee($person)->assertSee('1 Massenabrufe')->assertHeader('Cache-Control', 'no-store, private');
        $this->post('/rechte/protokoll/datensatz', ['datensatz' => 'Lea Muster'], self::as('konto-9'))->assertSessionHasErrors('datensatz');
        $this->post('/rechte/protokoll/datensatz', ['datensatz' => self::RECORD], self::as('konto-17'))->assertForbidden();
        $this->expectException(InvalidArgumentException::class);
        SecurityLogReader::record(self::ORG, self::purpose(), 'Lea Muster');
    }
}
