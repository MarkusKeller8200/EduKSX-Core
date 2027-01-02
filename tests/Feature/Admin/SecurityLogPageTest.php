<?php

namespace EduKSX\Core\Tests\Feature\Admin;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Admin\Navigation;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Tests\Feature\Access\ApprovesSecondPerson;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Seite «Sicherheitsprotokoll» (#680, E3-5) über den Leseweg des Core. */
final class SecurityLogPageTest extends TestCase
{
    use ApprovesSecondPerson;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const PURPOSE = ['purpose' => 'incident', 'case' => 'ISV-2027-0042'];

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'access-state', 'access-assignments', 'service-accounts'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'eduksx.module' => 'registry',
            'eduksx.access_state.enabled' => true,
            'eduksx.access_state.local' => true,
            'eduksx.access_state.ident_url' => null,
            'eduksx.access_mappings.enabled' => true,
            'eduksx.access_admin.enabled' => true,
            'eduksx.access_admin.middleware' => ['web'],
            'eduksx.access' => ['schema' => 2, 'mode' => 'organization', 'abilities' => [], 'roles' => [], 'function_roles' => []],
            'eduksx.step_up.routes' => true,
            'eduksx.admin_pages' => ['middleware' => ['web', 'auth'], 'pages' => ['security_log' => ['enabled' => true, 'view' => 'protokoll']]],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});
        AccessAdmin::using(fn (Request $request): array => ['organization' => self::ORG, 'account' => (string) $request->user()?->getAuthIdentifier()]);
        AdminPages::renderUsing(fn (string $view, array $data) => response()->json(['view' => $view] + $data));
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        foreach (['konto-5' => 'governance.data_owner', 'konto-9' => 'governance.security_officer', 'konto-17' => 'pedagogy.class_teacher'] as $subject => $role) {
            self::approved(Assignments::request(new Assignment('person', $subject, self::ORG, $role, [], ['organization' => self::ORG], new DateTimeImmutable('2026-08-17T00:00:00Z')), 'konto-1'), $role, 'konto-5');
        }
    }

    protected function tearDown(): void
    {
        AccessAdmin::using(null);
        AccessAudit::using(null);
        AdminPages::renderUsing(null);
        Navigation::forget();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function as(string $account): self
    {
        $this->actingAs(new GenericUser(['id' => $account]));

        return $this;
    }

    public function test_needs_the_right_of_the_access_administration(): void
    {
        $this->assertSame([], AdminPages::problems());
        $this->as('konto-17')->get('/admin/sicherheitsprotokoll')->assertForbidden();
        $this->postJson('/admin/sicherheitsprotokoll/entries', self::PURPOSE)->assertForbidden();
        $this->assertNotContains('eduksx.system', array_column(Navigation::admin(request()), 'id'));
        $response = $this->as('konto-9')->get('/admin/sicherheitsprotokoll')->assertOk();
        $this->assertSame(['purposes', 'can'], array_keys($response->json('security_log')));   // ohne Zweck kein Eintrag
        request()->setUserResolver(fn () => new GenericUser(['id' => 'konto-9']));
        $this->assertContains('eduksx.system', array_column(Navigation::admin(request()), 'id'));
    }

    public function test_every_query_names_purpose_and_case_and_is_logged(): void
    {
        $this->as('konto-9');
        $this->postJson('/admin/sicherheitsprotokoll/entries', ['purpose' => 'incident', 'case' => 'Lea Muster'])->assertJsonValidationErrors('purpose');
        $this->assertSame(0, DB::table('security_events')->where('action', 'access.audit.viewed')->count());
        $result = $this->postJson('/admin/sicherheitsprotokoll/entries', self::PURPOSE + ['action' => 'access.assignment.', 'from' => '2026-12-01'])->assertOk()->json('result');
        $this->assertNotEmpty($result['entries']);
        $this->assertArrayNotHasKey('details', $result['entries'][0]);
        $this->assertArrayNotHasKey('reason', $result['entries'][0]);
        $details = json_decode((string) DB::table('security_events')->where('action', 'access.audit.viewed')->value('details'), true);
        $this->assertSame(['incident', 'ISV-2027-0042'], [$details['purpose'], $details['case']]);
        $this->postJson('/admin/sicherheitsprotokoll/subject', self::PURPOSE + ['account' => 'konto-17'])->assertOk()->assertJsonStructure(['result' => ['subject' => ['entries', 'complete']]]);
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.audit.disclosed')->count());
    }

    public function test_export_needs_its_own_right_and_a_fresh_confirmation(): void
    {
        $input = self::PURPOSE + ['reason' => 'Auftrag der Aufsicht'];
        $this->as('konto-9')->postJson('/admin/sicherheitsprotokoll/export', $input)->assertStatus(423);
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => new GenericUser(['id' => 'konto-9']));
        StepUp::confirmed($request);
        $this->postJson('/admin/sicherheitsprotokoll/export', self::PURPOSE)->assertJsonValidationErrors('reason');
        $response = $this->postJson('/admin/sicherheitsprotokoll/export', $input)->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.audit.exported')->where('result', 'ok')->count());
    }
}
