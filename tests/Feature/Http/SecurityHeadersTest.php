<?php

namespace EduKSX\Core\Tests\Feature\Http;

use EduKSX\Core\System\SystemCheck;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Support\Facades\Route;

final class SecurityHeadersTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        foreach (['ok', '/', 'diktat', 'diktat/alt', 'sitzungen/{sitzung}/aufnahme', 'sitzungen/{sitzung}'] as $uri) {
            Route::get($uri, fn () => 'ok');
        }
    }

    public function test_headers_are_set(): void
    {
        $r = $this->get('/ok');

        $r->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $r->headers->get('Content-Security-Policy'));
        $this->assertFalse($r->headers->has('Strict-Transport-Security'));
        $this->assertTrue($r->headers->has('X-Request-Id'));
    }

    private function policy(string $path): string
    {
        return (string) $this->get($path)->headers->get('Permissions-Policy');
    }

    private const LOCKED = 'camera=(), microphone=(), geolocation=(), payment=(), usb=()';

    /** #531, #562: Ohne Einstellung ist alles gesperrt; mit Einstellung öffnet nur die genannte Seite, nur für die eigene Herkunft. */
    public function test_microphone_and_location_only_on_named_pages(): void
    {
        $this->assertSame(self::LOCKED, $this->policy('/diktat'));

        config(['eduksx.security_headers.microphone_paths' => ['/diktat', '/sitzungen/{sitzung}/aufnahme'], 'eduksx.security_headers.geolocation_paths' => ['/']]);
        foreach (['/diktat', '/diktat?x=1', '/sitzungen/7/aufnahme'] as $open) {
            $this->assertSame('camera=(), microphone=(self), geolocation=(), payment=(), usb=()', $this->policy($open), $open);
        }
        $this->assertSame('camera=(), microphone=(), geolocation=(self), payment=(), usb=()', $this->policy('/'));
        foreach (['/ok', '/diktat/alt', '/sitzungen/7', '/fehlt'] as $locked) {
            $this->assertSame(self::LOCKED, $this->policy($locked), $locked);
        }
    }

    /** #562: nie für alle Seiten und nie für fremde Herkunft; Ungültiges öffnet nichts und steht in der Systemprüfung. */
    public function test_invalid_pages_open_nothing_and_are_reported(): void
    {
        config(['eduksx.security_headers.microphone_paths' => ['*', '/*', '/{alles}', 'diktat', 'https://fremd.example.ch/diktat', '//fremd.example.ch', '', null],
            'eduksx.security_headers.geolocation_paths' => ['/stempeln'], 'eduksx.system.checks' => ['browser_permissions']]);

        foreach (['/', '/ok', '/diktat'] as $path) {
            $this->assertSame(self::LOCKED, $this->policy($path), $path);
        }
        $checks = array_map(fn (SystemCheck $c): array => [$c->name, $c->status, $c->hint], SystemChecks::run());
        $this->assertSame(['Mikrofon', SystemCheck::OK, 'auf allen Seiten gesperrt'], $checks[0]);
        $this->assertSame(SystemCheck::WARNING, $checks[1][1]);
        $this->assertStringContainsString('/{alles}', $checks[1][2]);
        $this->assertSame(['Standort', SystemCheck::OK, 'erlaubt auf: /stempeln'], $checks[2]);
    }

    public function test_hsts_only_over_https(): void
    {
        $this->get('https://localhost/ok')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }
}
