<?php

namespace EduKSX\Core\Tests\Feature\Http;

use EduKSX\Core\Spam\SpamGuard;
use EduKSX\Core\System\SystemCheck;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;

final class SecurityHeadersTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        foreach (['ok', '/', 'diktat', 'diktat/alt', 'sitzungen/{sitzung}/aufnahme', 'sitzungen/{sitzung}'] as $uri) {
            Route::get($uri, fn () => 'ok');
        }
        Route::get('skript', fn () => (string) Vite::cspNonce());
        Route::get('eigener-wert', fn () => Vite::useCspNonce('EigenerEinmalwert01'));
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

    private function scripts(string $header): string
    {
        return preg_match('/script-src [^;]*/', (string) $this->get('/skript')->headers->get($header), $m) === 1 ? $m[0] : '';
    }

    /** #530: ab Werk nur melden, mit `enforce` blockieren; der Einmalwert gilt je Antwort und steht in den Tags von Vite. */
    public function test_scripts_only_from_self_or_with_nonce(): void
    {
        $response = $this->get('/skript');
        $nonce = (string) $response->getContent();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $nonce);
        $response->assertHeader('Content-Security-Policy-Report-Only', "script-src 'self' 'nonce-{$nonce}'");
        $this->assertStringNotContainsString('script-src', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertNotSame($nonce, $this->get('/skript')->getContent(), 'je Antwort neu');

        config(['eduksx.security_headers.script_policy' => 'enforce']);
        $response = $this->get('/skript');
        $this->assertStringEndsWith("; base-uri 'self'; script-src 'self' 'nonce-{$response->getContent()}'", (string) $response->headers->get('Content-Security-Policy'));
        $response->assertHeaderMissing('Content-Security-Policy-Report-Only');

        config(['eduksx.security_headers.script_policy' => 'off']);
        $this->assertSame(['', ''], [$this->scripts('Content-Security-Policy'), $this->scripts('Content-Security-Policy-Report-Only')]);
    }

    public function test_nonce_set_by_the_module_wins(): void
    {
        $response = $this->get('/eigener-wert');
        $response->assertHeader('Content-Security-Policy-Report-Only', "script-src 'self' 'nonce-EigenerEinmalwert01'");
    }

    public function test_additional_script_sources(): void
    {
        $sha = "'sha256-".base64_encode(hash('sha256', 'x', true))."'";
        config(['eduksx.security_headers.script_policy' => 'enforce', 'eduksx.system.checks' => ['script_policy'],
            'eduksx.security_headers.script_src' => ['https://karten.example.ch/js/', $sha, '*', 'https:', 'http://karten.example.ch', 'https://*.example.ch', "'unsafe-inline'", "'unsafe-eval'", 'https://a.example.ch; object-src *', '', null]]);
        $this->assertStringEndsWith(' https://karten.example.ch/js/ '.$sha, $this->scripts('Content-Security-Policy'));

        config(['eduksx.spam' => ['provider' => 'turnstile', 'turnstile' => ['site_key' => 'k', 'secret' => 's']]]);
        $this->assertStringContainsString(SpamGuard::TURNSTILE_FRAME, $this->scripts('Content-Security-Policy'));

        $checks = SystemChecks::run();
        $this->assertSame([SystemCheck::OK, SystemCheck::WARNING], array_column($checks, 'status'));
        $this->assertStringContainsString("'unsafe-inline'", (string) $checks[1]->hint);
    }

    public function test_script_policy_check_names_the_mode(): void
    {
        config(['eduksx.system.checks' => ['script_policy']]);
        foreach (['report' => [SystemCheck::OK, 'Konsole'], 'enforce' => [SystemCheck::OK, 'blockiert'], 'off' => [SystemCheck::WARNING, 'weder'], 'an' => [SystemCheck::WARNING, 'kennt nur']] as $mode => [$status, $text]) {
            config(['eduksx.security_headers.script_policy' => $mode]);
            $check = SystemChecks::run()[0];
            $this->assertSame($status, $check->status, $mode);
            $this->assertStringContainsString($text, (string) $check->hint);
        }
        $this->assertNotSame('', $this->scripts('Content-Security-Policy-Report-Only'), 'ungültiger Wert meldet weiterhin');
    }

    public function test_hsts_only_over_https(): void
    {
        $this->get('https://localhost/ok')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }
}
