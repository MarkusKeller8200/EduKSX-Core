<?php

namespace EduKSX\Core\Tests\Feature\Http;

use EduKSX\Core\Security\PseudonymousKey;
use EduKSX\Core\Tests\Fixtures\Account as User;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use LogicException;

final class RateLimitTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.rate_limit.api', 2);
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('throttle:api')->get('api/v1/ping', fn () => ['data' => 'pong']);
    }

    public function test_limit_returns_problem_with_retry_after(): void
    {
        $this->getJson('/api/v1/ping')->assertOk();
        $this->getJson('/api/v1/ping')->assertOk();
        $r = $this->getJson('/api/v1/ping');

        $r->assertStatus(429)->assertJson(['code' => 'too_many_requests']);
        $this->assertTrue($r->headers->has('Retry-After'));
    }

    public function test_limit_is_per_token(): void
    {
        $this->getJson('/api/v1/ping')->assertOk();
        $this->getJson('/api/v1/ping')->assertOk();
        $this->getJson('/api/v1/ping', ['Authorization' => 'Bearer demo_sa_test'])->assertOk();
    }

    public function test_ip_adresse_nur_pseudonym_im_schluessel(): void
    {
        $request = Request::create('/api/v1/ping', server: ['REMOTE_ADDR' => '192.0.2.7']);
        $named = ['api' => 'eduksx-api', 'eduksx-events' => 'eduksx-events', 'eduksx-federation' => 'eduksx-federation',
            'eduksx-federation-link' => 'eduksx-federation-link', 'eduksx-metrics' => 'eduksx-metrics'];
        foreach ($named as $name => $purpose) {
            $limiter = RateLimiter::limiter($name);
            $this->assertNotNull($limiter);
            $limit = $limiter($request);
            $this->assertInstanceOf(Limit::class, $limit);
            $this->assertSame('ip:'.PseudonymousKey::of($purpose, '192.0.2.7'), $limit->key);
            $this->assertStringNotContainsString('192.0.2.7', (string) $limit->key);
            $this->assertStringNotContainsString(hash('sha256', '192.0.2.7'), (string) $limit->key);
            $this->assertStringNotContainsString(md5('192.0.2.7'), (string) $limit->key);
        }
        // angemeldet: Konto statt Adresse, ebenfalls pseudonym
        $user = new User;
        $user->id = 'konto-1';
        $request->setUserResolver(fn () => $user);
        $limit = RateLimiter::limiter('eduksx-federation')($request);
        $this->assertInstanceOf(Limit::class, $limit);
        $this->assertSame('user:'.PseudonymousKey::of('eduksx-federation', 'konto-1'), $limit->key);

        $this->assertNotSame(PseudonymousKey::of('eduksx-api', '192.0.2.7'), PseudonymousKey::of('eduksx-events', '192.0.2.7'), 'je Zweck eigener Schlüssel');

        config()->set('app.key', '');
        $this->expectException(LogicException::class);
        PseudonymousKey::of('eduksx-api', '192.0.2.7');
    }
}
