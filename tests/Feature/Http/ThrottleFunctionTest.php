<?php

namespace EduKSX\Core\Tests\Feature\Http;

use EduKSX\Core\Security\PseudonymousKey;
use EduKSX\Core\Tests\Fixtures\Account;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Drosselung je Funktion (#525). */
final class ThrottleFunctionTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        // alle Routen des Core
        $app['config']->set(['eduksx.access_admin.enabled' => true, 'eduksx.step_up.routes' => true, 'eduksx.mail.routes' => true, 'eduksx.mail.middleware' => [],
            'eduksx.backups.routes' => true, 'eduksx.backups.middleware' => [], 'eduksx.backups.download_middleware' => []]);
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('eduksx.throttle:demo-import,2')->get('import', fn () => 'import');
        Route::middleware('eduksx.throttle:demo-import,2')->get('import-pruefen', fn () => 'pruefen');
        Route::middleware('eduksx.throttle:demo-export,2')->get('export', fn () => 'export');
        Route::middleware('eduksx.throttle:demo-vorgabe')->get('vorgabe', fn () => 'vorgabe');
    }

    private function account(string $id): Account
    {
        $account = new Account;
        $account->id = $id;

        return $account;
    }

    public function test_jede_funktion_zaehlt_fuer_sich(): void
    {
        $this->get('/import')->assertOk();
        $this->get('/import-pruefen')->assertOk()->assertHeader('X-RateLimit-Remaining', '0');   // gleicher Name, gleicher Zähler
        $this->getJson('/import')->assertStatus(429)->assertHeader('Retry-After');
        $this->get('/export')->assertOk();

        $this->travel(61)->seconds();
        $this->get('/import')->assertOk();
    }

    public function test_je_konto_und_ohne_anmeldung_je_adresse(): void
    {
        foreach (['konto-1', 'konto-2'] as $id) {
            $this->actingAs($this->account($id));
            $this->get('/import')->assertOk();
            $this->get('/import')->assertOk();
            $this->get('/import')->assertStatus(429);
        }
        $this->app['auth']->forgetGuards();
        $this->get('/import', ['REMOTE_ADDR' => '192.0.2.7'])->assertOk();
    }

    public function test_grenze_ab_werk_und_aus_der_konfiguration(): void
    {
        $this->get('/vorgabe')->assertHeader('X-RateLimit-Limit', '30');
        config(['eduksx.rate_limit.functions' => ['demo-export' => 60]]);
        $this->get('/export')->assertHeader('X-RateLimit-Limit', '60');
    }

    public function test_schluessel_im_cache_nur_pseudonym(): void
    {
        $keys = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$keys): void {
            $keys[] = $event->key;
        });
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.7'])->get('/import');
        $this->actingAs($this->account('konto-1'))->get('/import');

        $all = implode(' ', $keys);
        $this->assertStringContainsString('demo-import:ip:'.PseudonymousKey::of('demo-import', '192.0.2.7'), $all);
        $this->assertStringContainsString('demo-import:user:'.PseudonymousKey::of('demo-import', 'konto-1'), $all);
        foreach (['192.0.2.7', 'konto-1'] as $plain) {
            foreach ([$plain, sha1($plain), md5($plain), hash('sha256', $plain)] as $readable) {
                $this->assertStringNotContainsString($readable, $all);
            }
        }
    }

    #[DataProvider('invalid')]
    public function test_ungueltige_angaben_fallen_sofort_auf(string $middleware): void
    {
        Route::middleware($middleware)->get('falsch', fn () => 'nie');
        $this->withoutExceptionHandling();
        $this->expectException(InvalidArgumentException::class);
        $this->get('/falsch');
    }

    /** @return array<string, array{string}> */
    public static function invalid(): array
    {
        return ['ohne Name' => ['eduksx.throttle'], 'wie bei Laravel' => ['eduksx.throttle:30,1'], 'Grossbuchstaben' => ['eduksx.throttle:Demo,5'],
            'Grenze 0' => ['eduksx.throttle:demo,0'], 'keine Zahl' => ['eduksx.throttle:demo,viel']];
    }

    /** Keine Route des Core teilt sich mehr den Zähler von `throttle:N,M`; jeder Name hat genau eine Grenze. */
    public function test_alle_routen_des_core_mit_benannter_drosselung(): void
    {
        $limits = [];
        foreach (Route::getRoutes() as $route) {
            $this->assertInstanceOf(RoutingRoute::class, $route);
            foreach ($route->gatherMiddleware() as $middleware) {
                if (! is_string($middleware)) {
                    continue;
                }
                $this->assertDoesNotMatchRegularExpression('/^throttle:\d/', $middleware, $route->uri());
                if (str_starts_with($middleware, 'eduksx.throttle:eduksx-')) {
                    [$name, $limit] = explode(',', substr($middleware, 16));
                    $limits[$name][$limit] = true;
                }
            }
        }
        $this->assertGreaterThanOrEqual(20, count($limits));
        foreach ($limits as $name => $values) {
            $this->assertCount(1, $values, $name);
        }
        $this->assertArrayHasKey('eduksx-step-up', $limits);
        $this->assertArrayHasKey('eduksx-mail-test', $limits);
        $this->assertArrayHasKey('eduksx-backups-download', $limits);
    }
}
