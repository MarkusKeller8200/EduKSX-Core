<?php

namespace EduKSX\Core\Tests\Feature\Spam;

use EduKSX\Core\Http\Middleware\SecurityHeaders;
use EduKSX\Core\Spam\SpamGuard;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/** Spam-Schutz für öffentliche Formulare (#97). */
final class SpamGuardTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('s', 32)));
    }

    /** @param  array<string, mixed>  $data */
    private function request(array $data): Request
    {
        return Request::create('/kontakt', 'POST', $data);
    }

    /** @return array<string, string> */
    private function honeypotData(int $secondsAgo, string $website = ''): array
    {
        return [
            SpamGuard::HONEYPOT_FIELD => $website,
            SpamGuard::TIME_FIELD => Crypt::encryptString((string) (now()->getTimestamp() - $secondsAgo)),
        ];
    }

    public function test_vorgabe_honeypot_ohne_externen_dienst(): void
    {
        Http::preventStrayRequests();

        $fields = SpamGuard::fields();
        $this->assertSame('honeypot', $fields['provider']);
        $this->assertSame(SpamGuard::HONEYPOT_FIELD, $fields['honeypot_field']);
        $this->assertArrayNotHasKey('site_key', $fields);

        $this->assertTrue(SpamGuard::passes($this->request($this->honeypotData(10))));
        $this->assertFalse(SpamGuard::passes($this->request($this->honeypotData(10, 'https://spam.example'))), 'Feld gefüllt');
        $this->assertFalse(SpamGuard::passes($this->request($this->honeypotData(1))), 'zu schnell');
        $this->assertFalse(SpamGuard::passes($this->request($this->honeypotData(7201))), 'zu alt');
        $this->assertFalse(SpamGuard::passes($this->request([SpamGuard::TIME_FIELD => 'gefälscht'])), 'nicht entschlüsselbar');
        $this->assertFalse(SpamGuard::passes($this->request([])), 'Zeitpunkt fehlt');
        $this->assertFalse(SpamGuard::passes($this->request([SpamGuard::HONEYPOT_FIELD => ['x']] + $this->honeypotData(10))), 'Feld als Liste');
        $this->assertFalse(SpamGuard::passes($this->request([SpamGuard::TIME_FIELD => ['x']])), 'Zeitpunkt als Liste');
    }

    /** Wie im Browser: das versteckte Feld kommt leer an und wird von der Standard-Middleware zu null (#380). */
    public function test_leeres_feld_gilt_auch_nach_convert_empty_strings_to_null(): void
    {
        Route::post('/kontakt', function (Request $request): string {
            SpamGuard::check($request);

            return $request->input(SpamGuard::HONEYPOT_FIELD) === null ? 'angenommen, Feld null' : 'angenommen';
        })->middleware(ConvertEmptyStringsToNull::class);

        $this->postJson('/kontakt', $this->honeypotData(10))->assertOk()->assertSeeText('angenommen, Feld null');
        $this->postJson('/kontakt', $this->honeypotData(10, 'https://spam.example'))->assertUnprocessable()->assertJsonValidationErrors('form');
        $this->postJson('/kontakt', $this->honeypotData(1))->assertUnprocessable()->assertJsonValidationErrors('form');
    }

    public function test_zeitpunkt_aus_fields_gilt_nach_wartezeit(): void
    {
        $time = SpamGuard::fields()['time'] ?? '';
        $this->travel(5)->seconds();

        $this->assertTrue(SpamGuard::passes($this->request([SpamGuard::TIME_FIELD => $time])));
    }

    public function test_check_wirft_mit_festem_text(): void
    {
        try {
            SpamGuard::check($this->request([]));
            $this->fail('nicht abgewiesen');
        } catch (ValidationException $e) {
            $this->assertSame(['form' => [__('eduksx::spam.failed')]], $e->errors());
            $this->assertStringContainsStringIgnoringCase('spam', __('eduksx::spam.failed'));
        }
    }

    public function test_turnstile_ohne_ip_und_bei_ausfall_abgewiesen(): void
    {
        config(['eduksx.spam.provider' => 'turnstile', 'eduksx.spam.turnstile.site_key' => 'site', 'eduksx.spam.turnstile.secret' => 'geheim']);
        Http::fake([SpamGuard::TURNSTILE_VERIFY => Http::sequence()
            ->push(['success' => true])
            ->push(['success' => false])
            ->pushStatus(500)]);

        $this->assertSame(['provider' => 'turnstile', 'site_key' => 'site', 'token_field' => SpamGuard::TURNSTILE_FIELD], SpamGuard::fields());
        $this->assertTrue(SpamGuard::passes($this->request([SpamGuard::TURNSTILE_FIELD => 'token'])));
        $this->assertFalse(SpamGuard::passes($this->request([SpamGuard::TURNSTILE_FIELD => 'token'])));
        $this->assertFalse(SpamGuard::passes($this->request([SpamGuard::TURNSTILE_FIELD => 'token'])));
        $this->assertFalse(SpamGuard::passes($this->request([])), 'ohne Token keine Anfrage');

        Http::assertSentCount(3);
        Http::assertSent(fn (ClientRequest $r): bool => $r['secret'] === 'geheim' && $r['response'] === 'token' && ! isset($r['remoteip']));
    }

    public function test_turnstile_nicht_erreichbar(): void
    {
        config(['eduksx.spam.provider' => 'turnstile', 'eduksx.spam.turnstile.site_key' => 'site', 'eduksx.spam.turnstile.secret' => 'geheim']);
        Http::fake(fn () => throw new ConnectionException('Netz weg mit token'));
        Log::spy();

        $this->assertFalse(SpamGuard::passes($this->request([SpamGuard::TURNSTILE_FIELD => 'token'])));
        Log::shouldHaveReceived('warning')->with('eduksx.spam.turnstile_unreachable', ['exception' => ConnectionException::class]);
    }

    public function test_turnstile_ohne_schluessel_faellt_auf_honeypot_zurueck(): void
    {
        config(['eduksx.spam.provider' => 'turnstile', 'eduksx.spam.turnstile.secret' => null]);

        $this->assertSame('honeypot', SpamGuard::active());
        $this->assertSame([], SpamGuard::frameSources());
    }

    public function test_none_und_unbekannt(): void
    {
        config(['eduksx.spam.provider' => 'none']);
        $this->assertTrue(SpamGuard::passes($this->request([])));
        $this->assertSame(['provider' => 'none'], SpamGuard::fields());

        config(['eduksx.spam.provider' => '']);
        $this->assertSame('honeypot', SpamGuard::active());

        config(['eduksx.spam.provider' => 'captcha']);
        $this->assertSame([], SpamGuard::frameSources());
        $this->expectException(InvalidArgumentException::class);
        SpamGuard::active();
    }

    public function test_kopfzeilen_erlauben_turnstile_nur_wenn_aktiv(): void
    {
        $csp = fn (): string => (string) (new SecurityHeaders)->handle(Request::create('/'), fn () => new Response('x'))->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("frame-src 'self';", $csp());

        config(['eduksx.spam.provider' => 'turnstile', 'eduksx.spam.turnstile.site_key' => 'site', 'eduksx.spam.turnstile.secret' => 'geheim']);
        $this->assertStringContainsString("frame-src 'self' ".SpamGuard::TURNSTILE_FRAME.';', $csp());
    }
}
