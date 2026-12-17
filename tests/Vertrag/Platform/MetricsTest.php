<?php

namespace EduKSX\Core\Tests\Vertrag\Platform;

use EduKSX\Core\Platform\Metrics;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\Events\Failed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use RuntimeException;

/** Plattform S5: `GET /metrics` im Textformat von Prometheus, nur mit Token (Core #161). */
final class MetricsTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'nur-ein-testwert-mit-mindestens-32-zeichen';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.version', '1.4.0');
        $app['config']->set('cache.default', 'array');
    }

    protected function defineRoutes($router): void
    {
        Route::get('/demo', fn () => 'ok');
        Route::post('/demo', fn () => response('', 201));
        Route::get('/demo/export', ['eduksx_class' => 'export', 'uses' => fn () => 'ok']);
    }

    protected function tearDown(): void
    {
        Metrics::forget();
        parent::tearDown();
    }

    public function test_without_configured_token_the_path_does_not_exist_and_nothing_is_counted(): void
    {
        $this->get('/demo')->assertOk();
        $this->get('/metrics')->assertNotFound();
        $this->withToken('irgendetwas')->get('/metrics')->assertNotFound();

        config(['eduksx.metrics.token' => self::TOKEN]);
        $this->assertStringNotContainsString('eduksx_http_requests_total{', Metrics::render());
    }

    public function test_wrong_or_missing_token_is_rejected(): void
    {
        config(['eduksx.metrics.token' => self::TOKEN]);

        $this->get('/metrics')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
        $this->withToken('falsch')->get('/metrics')->assertUnauthorized();

        // ein zu kurzes Token gilt als nicht gesetzt
        config(['eduksx.metrics.token' => 'kurz']);
        $this->withToken('kurz')->get('/metrics')->assertNotFound();
    }

    public function test_output_has_fixed_names_and_counts_requests_by_class(): void
    {
        config(['eduksx.metrics.token' => self::TOKEN]);
        $this->get('/demo')->assertOk();
        $this->post('/demo')->assertCreated();
        $this->get('/demo/export')->assertOk();
        $this->withToken('ein-dienst-token')->get('/demo')->assertOk();
        $this->get('/health');
        event(new Failed('web', null, []));
        Metrics::gauge('notes_open', 'Offene Notizen', fn (): int => 7);
        Metrics::gauge('broken', 'Scheitert', fn (): int => throw new RuntimeException('geheimer Text'));

        $response = $this->withToken(self::TOKEN)->get('/metrics');

        $response->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('text/plain; version=0.0.4', (string) $response->headers->get('Content-Type'));
        $text = (string) $response->getContent();
        $this->assertStringContainsString('eduksx_build_info{module="demo",version="1.4.0",core="', $text);
        $this->assertStringContainsString('eduksx_http_requests_total{module="demo",class="read_public",status="2xx"} 1', $text);
        $this->assertStringContainsString('eduksx_http_requests_total{module="demo",class="write",status="2xx"} 1', $text);
        $this->assertStringContainsString('eduksx_http_requests_total{module="demo",class="export",status="2xx"} 1', $text);
        $this->assertStringContainsString('eduksx_http_requests_total{module="demo",class="read",status="2xx"} 1', $text);
        $this->assertStringContainsString('eduksx_http_request_duration_seconds_bucket{module="demo",class="write",le="+Inf"} 1', $text);
        $this->assertStringContainsString('eduksx_http_request_duration_seconds_count{module="demo",class="read_public"} 1', $text);
        $this->assertStringContainsString('eduksx_logins_total{module="demo",result="failed"} 1', $text);
        $this->assertStringContainsString('eduksx_demo_notes_open{module="demo"} 7', $text);
        // /health und /metrics selbst zählen nicht; ein gescheiterter Messwert fehlt, sein Fehlertext erscheint nie
        $this->assertStringNotContainsString('eduksx_demo_broken', $text);
        $this->assertStringNotContainsString('geheimer Text', $text);
        $this->assertStringNotContainsString('@', $text);
        $this->assertStringEndsWith("\n", $text);
    }

    public function test_gauge_names_are_checked(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Metrics::gauge('Nicht Erlaubt', 'x', fn (): int => 1);
    }

    public function test_unknown_class_counts_as_read_and_login_result_is_normalised(): void
    {
        config(['eduksx.metrics.token' => self::TOKEN]);
        Metrics::request('irgendwas', 503, 9.0);
        Metrics::login('ok');
        Metrics::login('person@schule.example');
        Metrics::request('write', 200, 0.2);
        Metrics::request('write', 200, 0.7);

        $text = Metrics::render();

        $this->assertStringContainsString('eduksx_http_requests_total{module="demo",class="read",status="5xx"} 1', $text);
        $this->assertStringContainsString('eduksx_http_request_duration_seconds_bucket{module="demo",class="read",le="5"} 0', $text);
        $this->assertStringContainsString('eduksx_http_request_duration_seconds_bucket{module="demo",class="read",le="+Inf"} 1', $text);
        $this->assertStringContainsString('eduksx_http_request_duration_seconds_sum{module="demo",class="read"} 9', $text);
        // Grenzen sind zusammengezählt: 0.2 s fällt unter 0.25, 0.7 s unter 1
        $this->assertStringContainsString('class="write",le="0.1"} 0', $text);
        $this->assertStringContainsString('class="write",le="0.5"} 1', $text);
        $this->assertStringContainsString('class="write",le="1"} 2', $text);
        $this->assertStringContainsString('class="write",le="5"} 2', $text);
        $this->assertStringContainsString('eduksx_logins_total{module="demo",result="ok"} 1', $text);
        $this->assertStringContainsString('eduksx_logins_total{module="demo",result="failed"} 1', $text);
        $this->assertStringNotContainsString('@', $text);
    }
}
