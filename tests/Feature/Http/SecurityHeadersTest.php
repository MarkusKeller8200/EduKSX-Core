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

    /** Eine Regel aus der Kopfzeile, mit Namen; leer, wenn sie fehlt. */
    private function rule(string $name, string $header = 'Content-Security-Policy', string $path = '/skript'): string
    {
        foreach (explode('; ', (string) $this->get($path)->headers->get($header)) as $rule) {
            if (explode(' ', $rule)[0] === $name) {
                return $rule;
            }
        }

        return '';
    }

    private const REPORT = 'Content-Security-Policy-Report-Only';

    private const CONTENT = "default-src 'self'; script-src 'self' 'nonce-%1\$s'; style-src 'self' 'nonce-%1\$s'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; media-src 'self'; worker-src 'self'; manifest-src 'self'; form-action 'self'";

    private const TYPES = "require-trusted-types-for 'script'; trusted-types 'none'";

    private const FIXED = "frame-ancestors 'self'; frame-src 'self'; object-src 'none'; base-uri 'self'";

    /** #530, #659: ab Werk nur melden, mit `enforce` blockieren; der Einmalwert gilt je Antwort und steht in den Tags von Vite. */
    public function test_content_only_from_self_or_with_nonce(): void
    {
        $response = $this->get('/skript');
        $nonce = (string) $response->getContent();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $nonce);
        $response->assertHeader(self::REPORT, sprintf(self::CONTENT, $nonce).'; '.self::TYPES."; frame-src 'self'");
        $response->assertHeader('Content-Security-Policy', self::FIXED);
        $this->assertNotSame($nonce, $this->get('/skript')->getContent(), 'je Antwort neu');
        $this->assertStringNotContainsString('report-', (string) $response->headers->get(self::REPORT), 'keine Adresse für Meldungen');

        config(['eduksx.security_headers.content_policy' => 'enforce']);
        $response = $this->get('/skript');
        $response->assertHeader('Content-Security-Policy', self::FIXED.'; '.sprintf(self::CONTENT, (string) $response->getContent()));
        $response->assertHeader(self::REPORT, self::TYPES);

        config(['eduksx.security_headers.trusted_types' => 'enforce', 'eduksx.security_headers.trusted_type_policies' => ['dompurify', "'allow-duplicates'", '*', 'a b']]);
        $response = $this->get('/skript');
        $this->assertStringEndsWith("; require-trusted-types-for 'script'; trusted-types dompurify 'allow-duplicates'", (string) $response->headers->get('Content-Security-Policy'));
        $response->assertHeaderMissing(self::REPORT);

        config(['eduksx.security_headers.content_policy' => 'off', 'eduksx.security_headers.trusted_types' => 'off']);
        $this->get('/skript')->assertHeader('Content-Security-Policy', self::FIXED)->assertHeaderMissing(self::REPORT);
    }

    public function test_nonce_set_by_the_module_wins(): void
    {
        $this->assertSame("script-src 'self' 'nonce-EigenerEinmalwert01'", $this->rule('script-src', self::REPORT, '/eigener-wert'));
    }

    public function test_additional_sources(): void
    {
        $sha = "'sha256-".base64_encode(hash('sha256', 'x', true))."'";
        $bad = ['*', 'https:', 'http://karten.example.ch', 'https://*.example.ch', "'unsafe-inline'", "'unsafe-eval'", 'https://a.example.ch; object-src *', '', null];
        config(['eduksx.security_headers.content_policy' => 'enforce', 'eduksx.system.checks' => ['content_policy'],
            'eduksx.security_headers.script_src' => ['https://karten.example.ch/js/', $sha, 'blob:', ...$bad],
            'eduksx.security_headers.img_src' => ['https://karten.example.ch', $sha, ...$bad],
            'eduksx.security_headers.connect_src' => ['wss://live.example.ch', 'ws://live.example.ch'],
            'eduksx.security_headers.worker_src' => ['blob:'],
            'eduksx.security_headers.form_action' => ['https://anmelden.example.ch'],
            'eduksx.security_headers.frame_src' => ["'self'", 'blob:', 'https://video.example.ch', 'https://x.example.ch; script-src *']]);
        $this->assertStringEndsWith(' https://karten.example.ch/js/ '.$sha, $this->rule('script-src'));
        $this->assertSame("img-src 'self' data: blob: https://karten.example.ch", $this->rule('img-src'));
        $this->assertSame("connect-src 'self' wss://live.example.ch", $this->rule('connect-src'));
        $this->assertSame("worker-src 'self' blob:", $this->rule('worker-src'));
        $this->assertSame("form-action 'self' https://anmelden.example.ch", $this->rule('form-action'));
        $this->assertSame("frame-src 'self' blob: https://video.example.ch", $this->rule('frame-src'));

        $checks = array_column(SystemChecks::run(), null, 'name');
        $this->assertSame(SystemCheck::OK, $checks['Zusätzlich erlaubt']->status);
        $this->assertStringContainsString('img_src: https://karten.example.ch', $checks['Zusätzlich erlaubt']->hint);
        $this->assertSame(SystemCheck::WARNING, $checks['Inhaltsregeln']->status);
        $this->assertStringContainsString("img_src: 'unsafe-inline'", $checks['Inhaltsregeln']->hint);
        $this->assertStringContainsString('connect_src: ws://live.example.ch', $checks['Inhaltsregeln']->hint);
    }

    public function test_style_attributes_only_when_switched_on(): void
    {
        $this->assertSame('', $this->rule('style-src-attr', self::REPORT));
        config(['eduksx.security_headers.style_attributes' => true]);
        $this->assertSame("style-src-attr 'unsafe-inline'", $this->rule('style-src-attr', self::REPORT));
        $this->assertStringNotContainsString('unsafe', $this->rule('style-src', self::REPORT).$this->rule('script-src', self::REPORT));
    }

    /** #659: Turnstile und die Anbieter der Anmeldung kommen von selbst dazu, aber nur eingeschaltet. */
    public function test_sources_of_active_building_blocks(): void
    {
        $providers = ['entra' => ['kind' => 'entra', 'tenant_id' => '11111111-2222-3333-4444-555555555555', 'client_id' => 'a'],
            'ident' => ['kind' => 'ident', 'issuer' => 'https://ident.example.ch:8443', 'client_id' => 'b'], 'kaputt' => ['kind' => 'generic', 'issuer' => 'http://x.example.ch', 'client_id' => 'c']];
        config(['eduksx.federation.providers' => $providers]);
        $this->assertSame("form-action 'self'", $this->rule('form-action', self::REPORT));
        config(['eduksx.federation.routes' => true, 'eduksx.spam' => ['provider' => 'turnstile', 'turnstile' => ['site_key' => 'k', 'secret' => 's']]]);

        $this->assertSame("form-action 'self' https://login.microsoftonline.com https://ident.example.ch:8443", $this->rule('form-action', self::REPORT));
        foreach (['script-src', 'connect-src'] as $rule) {
            $this->assertStringEndsWith(' '.SpamGuard::TURNSTILE_FRAME, $this->rule($rule, self::REPORT), $rule);
        }
        $this->assertSame("frame-src 'self' ".SpamGuard::TURNSTILE_FRAME, $this->rule('frame-src'));
    }

    /** #659: nur die genannte Seite, nur die genannten Websites, nur zum Lesen. */
    public function test_only_named_pages_may_be_embedded(): void
    {
        config(['eduksx.system.checks' => ['content_policy'], 'eduksx.security_headers.embeddable_paths' => ['/sitzungen/{sitzung}' => ['https://www.schule.example.ch', 'https://*.example.ch', 'https://www.schule.example.ch/pfad'],
            '/ok' => ['*'], '/' => 'https://www.schule.example.ch', '/{alles}' => ['https://boese.example.ch'], '*' => ['https://boese.example.ch']]]);

        $this->get('/sitzungen/7')->assertHeaderMissing('X-Frame-Options');
        $this->assertSame("frame-ancestors 'self' https://www.schule.example.ch", $this->rule('frame-ancestors', path: '/sitzungen/7'));
        foreach (['/ok', '/', '/sitzungen/7/aufnahme', '/diktat'] as $path) {
            $this->get($path)->assertHeader('X-Frame-Options', 'SAMEORIGIN');
            $this->assertSame("frame-ancestors 'self'", $this->rule('frame-ancestors', path: $path), $path);
        }
        $this->post('/sitzungen/7')->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        $checks = array_column(SystemChecks::run(), null, 'name');
        $this->assertSame('Andere Websites dürfen einbetten: /sitzungen/{sitzung} (https://www.schule.example.ch)', $checks['Einbetten']->hint);
        foreach (['/{alles}', 'embeddable_paths: *', 'https://*.example.ch'] as $text) {
            $this->assertStringContainsString($text, $checks['Inhaltsregeln']->hint);
        }
    }

    public function test_content_policy_check_names_the_mode(): void
    {
        config(['eduksx.system.checks' => ['content_policy']]);
        foreach (['content_policy', 'trusted_types'] as $i => $switch) {
            foreach (['report' => [SystemCheck::OK, 'Konsole'], 'enforce' => [SystemCheck::OK, 'blockiert'], 'off' => [SystemCheck::WARNING, 'weder'], 'an' => [SystemCheck::WARNING, 'kennt nur']] as $mode => [$status, $text]) {
                config(['eduksx.security_headers.'.$switch => $mode]);
                $check = SystemChecks::run()[$i];
                $this->assertSame($status, $check->status, $mode);
                $this->assertStringContainsString($text, (string) $check->hint);
            }
        }
        $this->assertNotSame('', $this->rule('script-src', self::REPORT), 'ungültiger Wert meldet weiterhin');
        $this->assertCount(2, SystemChecks::run());

        config(['eduksx.security_headers.script_policy' => 'report']);
        $this->assertStringContainsString('EDUKSX_SCRIPT_POLICY wirkt nicht mehr', (string) SystemChecks::run()[2]->hint);
    }

    /** Wer fremde Skripte unter dem früheren Schalter blockiert hat, verliert den Schutz mit dem Update nicht. */
    public function test_former_switch_keeps_blocking_foreign_scripts(): void
    {
        config(['eduksx.security_headers.script_policy' => 'enforce']);
        $policy = (string) $this->get('/skript')->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self' 'nonce-", $policy);
        $this->assertStringNotContainsString('style-src', $policy);
        $this->assertStringContainsString('blockiert der Browser weiterhin nur fremde Skripte', implode(' ', array_map(fn ($check): string => (string) $check->hint, SystemChecks::run())));

        config(['eduksx.security_headers.content_policy' => 'enforce']);
        $this->assertSame(1, substr_count((string) $this->get('/skript')->headers->get('Content-Security-Policy'), 'script-src '));
    }

    public function test_hsts_only_over_https(): void
    {
        $this->get('https://localhost/ok')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }
}
