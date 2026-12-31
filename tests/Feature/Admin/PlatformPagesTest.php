<?php

namespace EduKSX\Core\Tests\Feature\Admin;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\PlatformClaim;
use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Admin\Navigation;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Testing\ReleasedState;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/** Seiten zur ganzen Instanz mit dem neuen Rechtemodell (Schema 2, #600, ADS8): Es zählt nur der Claim der Plattform. */
final class PlatformPagesTest extends TestCase
{
    use RefreshDatabase;

    private static bool $claim = true;

    private static bool $factor = true;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $ability = ['inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional', 'actors' => ['person'], 'sensitive' => false, 'approval' => false,
            'step_up' => false, 'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'class'], 'context' => 'organization'];
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state', ['enabled' => true, 'local' => false, 'ident_url' => 'https://ident.example/', 'token' => 'test-token-nur-fuer-tests']);
        $app['config']->set('eduksx.access', [
            'schema' => 2, 'mode' => 'hybrid',
            'abilities' => [
                'pupils.read' => ['label' => 'Lernende lesen'] + $ability,
                'system.read' => ['label' => 'System ansehen', 'inheritable' => false, 'delegable' => false, 'category' => 'technical', 'expiry_required' => true, 'protection' => 'privileged',
                    'step_up' => true, 'scope_types' => [], 'context' => 'platform'] + $ability,
            ],
            'roles' => ['reader' => ['pupils.read'], 'editor' => ['system.read']],
            'function_roles' => ['pedagogy.teacher' => ['reader']],
        ]);
        $app['config']->set('eduksx.step_up.routes', true);
        $app['config']->set('eduksx.admin_pages', ['middleware' => ['web', 'platform-claim', 'auth'], 'pages' => ['schema' => ['enabled' => true, 'ability' => 'system.read', 'view' => 'schema']]]);
    }

    protected function defineRoutes($router): void
    {
        Route::aliasMiddleware('platform-claim', self::class.'Claim');
        app()->bind(self::class.'Claim', fn () => new class
        {
            public function handle(Request $request, \Closure $next): mixed
            {
                PlatformPagesTest::attach($request);

                return $next($request);
            }
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::$claim = self::$factor = true;
        CarbonImmutable::setTestNow('2026-12-17T22:31:00Z');
        AccessAudit::using(function (array $entry): void {});
        Http::preventStrayRequests();
        AccessState::applyState(['context' => 'platform', 'module' => 'registry', 'security_version' => 3, 'configuration_version' => '7', 'generated_at' => '2026-12-17T22:31:00Z',
            'complete' => true, 'released' => ReleasedState::of(), 'entries' => []]);
        AccessGates::registerFromRequest();
        AdminPages::renderUsing(fn (string $view, array $data) => response()->json(['view' => $view]));
        $this->actingAs(new GenericUser(['id' => 'konto-1']));
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        AdminPages::renderUsing(null);
        Navigation::forget();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public static function attach(Request $request): void
    {
        if (! self::$claim) {
            return;
        }
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/plattformrolle.json'), true, flags: JSON_THROW_ON_ERROR);
        $claims['iat'] = CarbonImmutable::now()->getTimestamp() - 10;
        $claims['exp'] = $claims['iat'] + 300;
        $request->attributes->set(AccessGates::PLATFORM_CLAIM, PlatformClaim::read(self::$factor ? ['amr' => ['mfa'], 'auth_time' => $claims['iat'] - 60] + $claims : array_diff_key($claims, ['amr' => 1, 'auth_time' => 1]), 'registry', 'registry', CarbonImmutable::now()));
    }

    /** @return list<string> */
    private static function menu(): array
    {
        $request = request();
        $request->attributes->remove(AccessGates::PLATFORM_CLAIM);
        self::attach($request);

        return array_column(Navigation::admin($request), 'id');
    }

    public function test_page_and_menu_follow_the_platform_claim(): void
    {
        $this->assertSame([], AdminPages::problems());
        $this->getJson('/admin/datenbankschema')->assertStatus(423);   // Seite verlangt die Bestätigung im Modul
        $this->withSession([StepUp::SESSION => now()->getTimestamp()]);
        $this->getJson('/admin/datenbankschema')->assertOk()->assertJsonPath('view', 'schema');
        $this->assertNotSame([], self::menu());

        self::$claim = false;   // angemeldet, auch mit Rolle in einer Schule: ohne Claim der Plattform kein Zugang
        $this->getJson('/admin/datenbankschema')->assertForbidden();
        $this->assertSame([], self::menu());
    }

    public function test_page_needs_a_fresh_second_factor(): void
    {
        self::$factor = false;
        $this->withSession([StepUp::SESSION => now()->getTimestamp()]);
        $this->getJson('/admin/datenbankschema')->assertForbidden();
        $this->assertNotSame([], self::menu(), 'der Eintrag bleibt, die Seite verlangt die Bestätigung');
    }

    public function test_organization_right_is_refused_for_the_whole_instance(): void
    {
        config(['eduksx.admin_pages.pages.schema.ability' => 'pupils.read']);
        $this->assertStringContainsString('platform', implode(' ', AdminPages::problems()));
    }
}
