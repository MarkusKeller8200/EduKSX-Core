<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Federation\AuthorizationRequest;
use EduKSX\Core\Federation\Discovery;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Federation\ProviderLogin;
use EduKSX\Core\Settings\Settings;
use EduKSX\Core\Testing\FakeIdent;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use LogicException;

/**
 * Anmeldung über den Anbieter ohne lokales Konto (#514), wie sie das Portal von Ident braucht. Der Anbieter ist nicht unter
 * `eduksx.federation.providers` eingetragen, es gibt weder Konten noch Tabellen. Alle Werte erfunden.
 */
final class ProviderLoginTest extends TestCase
{
    private FakeIdent $ident;

    private ProviderLogin|FederationFailed|null $result = null;

    private string $seen = '';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-30T10:00:00Z'));
        $this->ident = FakeIdent::install(module: 'registry');
        config(['eduksx.federation.providers' => []]);
        app(Settings::class)->define('federation.portal.client_secret', ['type' => 'secret', 'label' => 'Client-Geheimnis Portal', 'env' => 'EDUKSX_FEDERATION_PORTAL_SECRET']);
        putenv('EDUKSX_FEDERATION_PORTAL_SECRET=fake-secret-0001');
        Route::middleware('web')->group(function (): void {
            Route::get('/portal/start', fn (Request $request) => redirect()->away(AuthorizationRequest::start($request, self::portal(), Discovery::metadata(self::portal()), url('/portal/zurueck'),
                stepUp: $request->query('art') === 'bestaetigen', freshLogin: $request->query('art') === 'neu', organizationId: $request->query('art') === 'organisation' ? '00000000-0000-4000-8000-000000000001' : null)));
            Route::get('/portal/zurueck', function (Request $request) {
                try {
                    $this->result = Federation::receive($request, self::portal());
                } catch (FederationFailed $e) {
                    $this->result = $e;
                }
                $this->seen = $request->fullUrl();

                return 'ok';
            });
        });
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        putenv('EDUKSX_FEDERATION_PORTAL_SECRET');
        putenv('EDUKSX_FEDERATION_IDENT_SECRET');
        parent::tearDown();
    }

    private static function portal(): Provider
    {
        return Provider::fromArray('portal', ['kind' => 'ident', 'issuer' => FakeIdent::ISSUER, 'client_id' => 'fake-client-1', 'second_factor' => true, 'scopes' => ['openid', 'offline_access']]);
    }

    private function login(string $kind = ''): string
    {
        $url = $this->ident->authorize((string) $this->get('/portal/start?art='.$kind)->assertRedirect()->headers->get('Location'));
        $this->get($url)->assertOk();

        return $url;
    }

    private function success(): ProviderLogin
    {
        $this->assertInstanceOf(ProviderLogin::class, $this->result, $this->result instanceof FederationFailed ? $this->result->reason : '');

        return $this->result;
    }

    private function assertRefused(string $reason): void
    {
        $this->assertInstanceOf(FederationFailed::class, $this->result);
        $this->assertSame($reason, $this->result->reason);
    }

    public function test_liefert_identitaet_beleg_zeitpunkt_und_token_ohne_konto(): void
    {
        $this->ident->amr = ['user', 'mfa'];
        $this->ident->authTime = CarbonImmutable::now()->subMinutes(20)->getTimestamp();
        $this->login();

        $login = $this->success();
        $this->assertSame([FakeIdent::ISSUER, 'fake-sub-0001', 'portal'], [$login->identity->issuer, $login->identity->subject, $login->identity->provider]);
        $this->assertTrue($login->passkey);
        $this->assertFalse($login->confirmed);
        $this->assertSame($this->ident->authTime, $login->authenticatedAt);
        $this->assertSame('fake-sub-0001', $login->claims['sub']);
        $this->assertCount(3, explode('.', $login->idToken));
        $this->assertTrue(Auth::guest());
        $this->assertCount(1, $this->ident->revoked, 'Refresh-Token sofort widerrufen');
        $this->assertStringNotContainsString('code=', $this->seen.json_encode(session()->all()));
        $this->assertStringNotContainsString('fake-sub-0001', (string) json_encode(session()->all()));
    }

    public function test_ohne_passkey_und_mit_vorgehender_uhr(): void
    {
        $this->ident->amr = ['pwd', 'otp', 'mfa'];
        $this->ident->authTime = CarbonImmutable::now()->addSeconds(30)->getTimestamp();
        $this->login();

        $this->assertFalse($this->success()->passkey);
        $this->assertSame(CarbonImmutable::now()->getTimestamp(), $this->success()->authenticatedAt);
    }

    public function test_bestaetigung_und_neue_anmeldung_brauchen_einen_beleg(): void
    {
        $this->login('bestaetigen');
        $this->assertTrue($this->success()->confirmed);
        $this->login('neu');
        $this->assertFalse($this->success()->confirmed);

        $this->ident->freshLogin = false;
        $this->ident->authTime = CarbonImmutable::now()->subHour()->getTimestamp();
        foreach (['bestaetigen', 'neu'] as $kind) {
            $this->login($kind);
            $this->assertRefused('login_not_fresh');
        }
        $this->assertCount(4, $this->ident->revoked, 'auch nach einem Fehler bleibt kein Refresh-Token zurück');
    }

    public function test_antwort_gilt_nur_einmal_und_nur_fuer_diese_sitzung(): void
    {
        $url = $this->login();
        $this->success();
        $this->get($url);
        $this->assertRefused('state');

        $this->get('/portal/zurueck?state=fremd&code=x');
        $this->assertRefused('state');
    }

    public function test_abbruch_fremder_aussteller_und_andere_organisation(): void
    {
        $url = fn (): string => $this->ident->authorize((string) $this->get('/portal/start')->headers->get('Location'));
        $this->get($url().'&error=access_denied');
        $this->assertRefused('denied');
        $this->get(str_replace(rawurlencode(FakeIdent::ISSUER), rawurlencode('https://andere.example'), $url()));
        $this->assertRefused('issuer');

        $this->login('organisation');
        $this->success();
        $this->ident->organization = '00000000-0000-4000-8000-000000000002';
        $this->login('organisation');
        $this->assertRefused('organization_mismatch');
    }

    public function test_ergebnis_laesst_sich_nicht_speichern_und_zeigt_nichts(): void
    {
        $this->login();
        $dump = print_r($this->success(), true);
        $this->assertStringNotContainsString('fake-sub-0001', $dump);
        $this->assertStringNotContainsString($this->success()->idToken, $dump);

        $this->expectException(LogicException::class);
        serialize($this->success());
    }
}
