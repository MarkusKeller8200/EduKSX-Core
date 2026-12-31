<?php

namespace EduKSX\Core\Tests\Feature\Admin;

use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\System\EnvironmentOverview;
use EduKSX\Core\System\SystemCheck;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/** «Systemzustand» (#603) und «Umgebungsvariablen» (#604). Nur erfundene Werte. */
final class SystemPagesTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string|false> */
    private array $env = [];

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.access', [
            'abilities' => [
                'system.read' => ['scope_action' => 'admin', 'label' => 'System ansehen'],
                'environment.read' => ['scope_action' => 'admin', 'label' => 'Umgebungsvariablen ansehen', 'sensitive' => true],
            ],
            'roles' => ['reader' => [], 'editor' => [], 'admin' => ['system.read'], 'umgebung' => ['environment.read']],
        ]);
        $app['config']->set('eduksx.step_up.routes', true);
        $app['config']->set('eduksx.admin_pages', ['middleware' => ['web', 'auth'], 'single_organization' => true, 'pages' => [
            'system' => ['enabled' => true, 'ability' => 'system.read', 'view' => 'system'],
            'environment' => ['enabled' => true, 'ability' => 'environment.read', 'view' => 'umgebung'],
        ]]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Abilities::registerGates(fn (mixed $user): array => (array) $user->roles, null, fn (mixed $user): bool => in_array('super', (array) $user->roles, true));
        AdminPages::renderUsing(fn (string $view, array $data) => response()->json(['view' => $view] + $data));
    }

    protected function tearDown(): void
    {
        AdminPages::renderUsing(null);
        $this->app['env'] = 'testing';   // sonst fragen die Migrationen beim Aufräumen nach
        SystemChecks::forget();
        foreach ($this->env as $name => $before) {
            putenv($before === false ? $name : "{$name}={$before}");
            if ($before === false) {
                unset($_SERVER[$name], $_ENV[$name]);
            } else {
                $_SERVER[$name] = $_ENV[$name] = $before;
            }
        }
        parent::tearDown();
    }

    private function env(string $name, string $value): void
    {
        $this->env[$name] ??= getenv($name);
        putenv("{$name}={$value}");
        $_SERVER[$name] = $_ENV[$name] = $value;   // Laravel liest zuerst dort (Tests auf PostgreSQL setzen DB_HOST)
    }

    private function as(string $role): self
    {
        $this->actingAs(new GenericUser(['id' => '0190aaaa-0000-7000-8000-000000000001', 'roles' => [$role]]));

        return $this;
    }

    private function confirmed(): self
    {
        $this->as('umgebung')->withSession([StepUp::SESSION => now()->getTimestamp()]);

        return $this;
    }

    /** @return array<string, array<string, mixed>> */
    private function rows(): array
    {
        return array_column(EnvironmentOverview::page(), null, 'name');
    }

    public function test_system_page_names_failed_checks_without_server_details(): void
    {
        Http::fake();
        $this->env('DB_HOST', 'db-intern.example');
        $this->env('DEMO_SECRET', 'ganzgeheim');
        config(['app.url' => 'https://modul-geheim.example', 'queue.default' => 'redis', 'eduksx.security_headers.script_sources' => ['http://boese.example'],
            'eduksx.system.checks' => ['url', 'queue', 'database', 'script_policy', 'modules'], 'eduksx.modules' => [['module' => 'Falsch Geschrieben']]]);
        SystemChecks::register('suchindex', fn () => SystemCheck::error('Daten', 'Suchindex', 'Kein Zugriff auf db-intern.example unter '.base_path('index').' mit ganzgeheim. Index neu aufbauen.'));

        $this->as('umgebung')->get('/admin/system')->assertForbidden();
        $system = $this->as('admin')->get('/admin/system')->assertOk()->json('system');
        $body = (string) json_encode($system, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $checks = array_column($system['checks'], null, 'name');
        $this->assertTrue($system['has_errors']);
        $this->assertSame('error', $checks['Suchindex']['status']);
        $this->assertStringContainsString('Index neu aufbauen.', $checks['Suchindex']['hint']);
        $this->assertSame('', $checks['Warteschlange (QUEUE_CONNECTION)']['hint']);
        foreach (['db-intern', 'ganzgeheim', base_path(), 'modul-geheim', 'redis', 'Falsch Geschrieben', 'boese', PHP_VERSION] as $value) {
            $this->assertStringNotContainsString($value, $body);
        }
        $this->assertArrayNotHasKey('environment', $system);
        $this->assertFalse($system['update']['enabled']);
        Http::assertNothingSent();   // keine Abfrage bei GitHub ab Werk
    }

    public function test_setup_problems_never_repeat_the_configured_value(): void
    {
        config(['eduksx.system.checks' => ['ident_reconciliation'], 'eduksx.federation.ident_provider' => 'tippfehlerwert',
            'eduksx.ident_reconciliation.enabled' => true, 'eduksx.events.enabled' => true]);
        $system = $this->as('admin')->get('/admin/system')->assertOk()->json('system');
        $this->assertSame('error', $system['checks'][0]['status']);
        $this->assertStringContainsString('eduksx:anmeldung-pruefen', $system['checks'][0]['hint']);
        $this->assertStringNotContainsString('tippfehlerwert', (string) json_encode($system));
    }

    public function test_environment_needs_own_right_fresh_factor_and_leaves_an_entry(): void
    {
        $this->as('admin')->get('/admin/umgebungsvariablen')->assertForbidden();
        $this->as('super')->get('/admin/umgebungsvariablen')->assertForbidden();
        $this->as('umgebung')->get('/admin/umgebungsvariablen')->assertRedirect(route('eduksx.step-up'));
        $this->assertSame(0, DB::table('security_events')->where('action', 'system.environment_viewed')->count());

        $this->env('APP_NAME_DEMO', 'x');
        $this->env('DB_HOST', 'db.example');
        $response = $this->confirmed()->get('/admin/umgebungsvariablen')->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('db.example', array_column($response->json('environment'), 'value', 'name')['DB_HOST']);
        $entry = DB::table('security_events')->where('action', 'system.environment_viewed')->sole();
        $this->assertSame('0190aaaa-0000-7000-8000-000000000001', $entry->actor_id);
        $this->assertStringNotContainsString('db.example', (string) json_encode($entry));
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    public function test_environment_stays_closed_without_log(): void
    {
        Schema::drop('security_events');
        $this->confirmed()->get('/admin/umgebungsvariablen')->assertStatus(503);
    }

    public function test_same_scope_in_production_as_on_test(): void
    {
        $this->env('DB_HOST', 'db.example');
        config(['app.env' => 'staging']);
        $test = $this->rows();
        config(['app.env' => 'production']);
        $this->app['env'] = 'production';
        $this->assertSame($test, $this->rows());
    }

    /** @return iterable<string, array{string}> */
    public static function secretNames(): iterable
    {
        foreach (['APP_KEY', 'X_SECRET', 'X_PASS', 'X_PWD', 'X_PW', 'X_TOKEN', 'X_DSN', 'X_CREDENTIAL', 'X_PRIVATE', 'X_AUTH', 'X_SALT', 'X_COOKIE', 'X_WEBHOOK_URL',
            'X_HMAC', 'X_SIGNING', 'X_SIGNATURE', 'X_LOGIN', 'DB_USERNAME', 'X_USER', 'X_CODE', 'APP_PREVIOUS_KEYS', 'AWS_ACCESS_KEY_ID', 'x_token'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('secretNames')]
    public function test_secret_names_never_show_a_value_even_if_listed(string $name): void
    {
        $this->env($name, 'erfunden-1');
        config(['eduksx.system.environment' => [[$name, 'Demo', false, 'falsch als sichtbar geführt']]]);
        $row = $this->rows()[$name];
        $this->assertSame(['set', 'secret', null], [$row['state'], $row['hidden'], $row['value']]);
        $this->assertStringNotContainsString('erfunden-1', (string) json_encode([$this->rows(), EnvironmentOverview::items()]));
    }

    public function test_only_confirmed_values_are_visible(): void
    {
        foreach (['EDUKSX_UNBEKANNT' => 'unbekannter wert', 'DEMO_A' => 'kontakt anna.muster@privat.example, b', 'DEMO_B' => 'sekretariat@schule.example', 'DEMO_C' => 'Anna Muster',
            'DEMO_D' => 'https://nutzer:wort@dienst.example/pfad?code=abc#teil', 'DEMO_E' => 'https://nutzer:wo@rt@dienst.example', 'DEMO_F' => 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6',
            'DEMO_G' => 'base64:abc', 'DEMO_H' => '0193a1b2-0000-7000-8000-00000000a001', 'DEMO_I' => '', 'DEMO_K_FILE' => '/run/geheimer-pfad'] as $name => $value) {
            $this->env($name, $value);
        }
        config(['eduksx.system.environment' => [
            ['DEMO_A', 'Demo', false, 'A'], ['DEMO_B', 'Demo', false, 'B', EnvironmentOverview::FUNCTION_ADDRESS], ['DEMO_C', 'Demo', false, 'C', EnvironmentOverview::PERSON],
            ['DEMO_D', 'Demo', false, 'D'], ['DEMO_E', 'Demo', false, 'E'], ['DEMO_F', 'Demo', false, 'F'], ['DEMO_G', 'Demo', false, 'G'], ['DEMO_H', 'Demo', false, 'H'],
            ['DEMO_I', 'Demo', false, 'I'], ['DEMO_K', 'Demo', false, 'K'], ['DEMO_L', 'Demo', false, 'L'],
        ]]);
        $rows = $this->rows();
        $seen = array_map(fn (string $name): array => [$rows[$name]['state'], $rows[$name]['hidden'], $rows[$name]['value']], ['x' => 'EDUKSX_UNBEKANNT', 'a' => 'DEMO_A', 'b' => 'DEMO_B', 'c' => 'DEMO_C', 'd' => 'DEMO_D',
            'e' => 'DEMO_E', 'f' => 'DEMO_F', 'g' => 'DEMO_G', 'h' => 'DEMO_H', 'i' => 'DEMO_I', 'k' => 'DEMO_K', 'l' => 'DEMO_L']);
        $this->assertSame([
            'x' => ['set', 'unlisted', null], 'a' => ['set', null, 'kontakt •••, b'], 'b' => ['set', null, 'sekretariat@schule.example'], 'c' => ['set', 'person', null],
            'd' => ['set', null, 'https://***@dienst.example/pfad?code=***#***'], 'e' => ['set', 'secret', null], 'f' => ['set', 'secret', null], 'g' => ['set', 'secret', null],
            'h' => ['set', null, '0193a1b2-0000-7000-8000-00000000a001'], 'i' => ['empty', null, null], 'k' => ['set', null, null], 'l' => ['unset', null, null],
        ], $seen);
        $this->assertTrue($rows['DEMO_K']['from_file']);
        $this->assertStringNotContainsString('geheimer-pfad', (string) json_encode($rows));
        $this->assertArrayNotHasKey('PATH', $rows);
    }

    public function test_defaults_and_examples_follow_the_same_rules(): void
    {
        file_put_contents(base_path('.env.example'), "# Kommentar\nDEMO_X=\"hallo\"\n#DEMO_Y=person@privat.example\nDEMO_TOKEN=beispielwort\nDEMO_Z=zz\n");
        file_put_contents(config_path('demo.php'), "<?php return ['x' => env('DEMO_X', 'vorgabe'), 'n' => env('DEMO_TOKEN', 'vorgabewort'), 'z' => env('DEMO_Z', 5)];");
        try {
            config(['eduksx.system.environment' => [['DEMO_X', 'Demo', false, 'X'], ['DEMO_Y', 'Demo', false, 'Y']]]);
            $rows = $this->rows();
        } finally {
            unlink(base_path('.env.example'));
            unlink(config_path('demo.php'));
        }
        $this->assertSame(['vorgabe', 'hallo'], [$rows['DEMO_X']['default'], $rows['DEMO_X']['example']]);
        $this->assertSame('•••', $rows['DEMO_Y']['example']);
        $this->assertSame([null, null, 'secret'], [$rows['DEMO_TOKEN']['default'], $rows['DEMO_TOKEN']['example'], $rows['DEMO_TOKEN']['hidden']]);
        $this->assertSame([null, null, 'unlisted'], [$rows['DEMO_Z']['default'], $rows['DEMO_Z']['example'], $rows['DEMO_Z']['hidden']]);
    }

    public function test_environment_right_must_stand_alone(): void
    {
        config(['eduksx.access.roles' => ['admin' => ['system.read', 'environment.read'], 'umgebung' => ['environment.read'], 'leitung' => ['umgebung']],
            'eduksx.access.abilities' => ['environment.read' => ['label' => 'x']], 'eduksx.access.function_roles' => ['ict.system_admin' => ['umgebung']],
            'eduksx.admin_pages.pages.system.ability' => 'environment.read']);
        $problems = implode("\n", AdminPages::problems());
        foreach (['öffnet auch «system»', 'nicht zusammen mit anderen in «admin»', 'Super-Admin', '«leitung» schliesst', 'Funktionsrolle «ict.system_admin»'] as $text) {
            $this->assertStringContainsString($text, $problems);
        }
    }
}
