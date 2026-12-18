<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\TokenSet;
use EduKSX\Core\Platform\IdentModules;
use EduKSX\Core\Tests\TestCase;
use Firebase\JWT\JWT;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LogicException;
use OpenSSLAsymmetricKey;
use Symfony\Component\HttpFoundation\Response;

/**
 * Modulliste aus Ident bei der Anmeldung (S7 Stufe 2, #232; Auflagen P3, N1–N8). Anbieter und Ident sind mit
 * Http::fake nachgestellt; alle Werte erfunden.
 */
final class IdentModulesTest extends TestCase
{
    private const ISSUER = 'https://id.example.test';

    private const IDENT = 'https://ident.example.test';

    private const ORG = '0193a1b2-0000-7000-8000-0000000b0001';

    private static ?OpenSSLAsymmetricKey $key = null;

    private ?string $issuedNonce = null;

    /** Antwort von Ident: ok, role, other_org, error, redirect */
    private string $identMode = 'ok';

    private bool $loginSucceeds = true;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.federation.routes', true);
        $app['config']->set('eduksx.federation.providers', [
            'ident' => ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1'],
            'gen' => ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1'],
        ]);
        $app['config']->set('eduksx.federation.ident_provider', 'ident');
        $app['config']->set('eduksx.modules_from_ident.url', self::IDENT);
        $app['config']->set('eduksx.modules', [['module' => 'glossary', 'name' => 'Glossary', 'url' => 'https://glossary.example.test']]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        putenv('EDUKSX_FEDERATION_IDENT_SECRET=geheim-0001');
        putenv('EDUKSX_FEDERATION_GEN_SECRET=geheim-0002');
        Http::preventStrayRequests();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T10:00:00Z'));
        self::$key ??= openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $details = openssl_pkey_get_details(self::$key);
        $jwk = ['kty' => 'RSA', 'kid' => 'rsa-1', 'n' => JWT::urlsafeB64Encode($details['rsa']['n']), 'e' => JWT::urlsafeB64Encode($details['rsa']['e'])];
        Http::fake([
            self::ISSUER.'/.well-known/openid-configuration' => Http::response([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => self::ISSUER.'/authorize',
                'token_endpoint' => self::ISSUER.'/token',
                'jwks_uri' => self::ISSUER.'/keys',
            ]),
            self::ISSUER.'/keys' => Http::response(['keys' => [$jwk]]),
            self::ISSUER.'/token' => function () {
                $now = CarbonImmutable::now()->getTimestamp();

                return Http::response([
                    'id_token' => JWT::encode([
                        'iss' => self::ISSUER, 'aud' => 'client-1', 'sub' => 'sub-0001', 'iat' => $now, 'exp' => $now + 300,
                        'nonce' => $this->issuedNonce,
                        'eduksx_roles' => ['organization_id' => self::ORG, 'version' => '1', 'actor' => 'person', 'modules' => []],
                    ], self::$key, 'RS256', 'rsa-1'),
                    'access_token' => 'zugang-0001',
                    'refresh_token' => 'erneuern-0001',
                ]);
            },
            self::IDENT.'/api/v1/me/modules*' => function () {
                $modules = [['module' => 'registry', 'name' => 'Registry', 'url' => 'https://registry.example.test']];

                return match ($this->identMode) {
                    'role' => Http::response(['organization' => self::ORG, 'modules' => [$modules[0] + ['role' => 'admin']]]),
                    'other_org' => Http::response(['organization' => '0193a1b2-0000-7000-8000-0000000b0002', 'modules' => $modules]),
                    'error' => Http::response(['detail' => 'Fehler für '.self::ORG], 500),
                    'redirect' => Http::response('', 302, ['Location' => 'https://andere.example.test/']),
                    'down' => throw new ConnectionException('Verbindung abgebrochen'),
                    default => Http::response(['organization' => self::ORG, 'modules' => $modules]),
                };
            },
        ]);
        Federation::completeUsing(function (Request $request, Identity $identity): Response {
            if ($this->loginSucceeds) {
                Auth::guard()->login(new GenericUser(['id' => '0193a1b2-0000-7000-8000-0000000a0001']));
            }

            return redirect('/start');
        });
    }

    protected function tearDown(): void
    {
        putenv('EDUKSX_FEDERATION_IDENT_SECRET');
        putenv('EDUKSX_FEDERATION_GEN_SECRET');
        Federation::completeUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function login(string $provider = 'ident'): void
    {
        $response = $this->get('/anmelden/extern/'.$provider);
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->issuedNonce = $query['nonce'];
        $this->get('/anmelden/extern/'.$provider.'/rueck?code=code-0001&state='.$query['state'])->assertRedirect('/start');
    }

    /** @return list<array<string, string>>|null */
    private function stored(): ?array
    {
        return IdentModules::fromSession(session()->driver(), self::ORG);
    }

    public function test_liste_aus_ident_liegt_in_der_sitzung_ohne_token(): void
    {
        $this->login();

        $this->assertSame([['module' => 'registry', 'name' => 'Registry', 'url' => 'https://registry.example.test']], $this->stored());
        Http::assertSent(fn (ClientRequest $r) => str_starts_with($r->url(), self::IDENT.'/api/v1/me/modules?organization='.self::ORG)
            && $r->hasHeader('Authorization', 'Bearer zugang-0001'));
        $session = (string) json_encode(session()->all());
        $this->assertStringNotContainsString('zugang-0001', $session);
        $this->assertStringNotContainsString('erneuern-0001', $session);
        // andere Organisation in der Sitzung → Stufe 1
        $this->assertNull(IdentModules::fromSession(session()->driver(), '0193a1b2-0000-7000-8000-0000000b0003'));
    }

    public function test_ungueltige_antworten_lassen_keine_liste_zurueck(): void
    {
        foreach (['role', 'other_org', 'error', 'redirect', 'down'] as $mode) {
            $this->identMode = 'ok';
            $this->login();
            $this->assertNotNull($this->stored(), $mode);

            // neue Anmeldung mit Fehler: die alte Liste ist weg (N4)
            $this->identMode = $mode;
            $this->login();
            $this->assertNull($this->stored(), $mode);
        }
        Http::assertNotSent(fn (ClientRequest $r) => str_starts_with($r->url(), 'https://andere.example.test'));
    }

    public function test_ohne_aktuelle_organisation_gilt_stufe_eins_und_die_sitzung_kennt_nur_den_hash(): void
    {
        $this->login();

        $this->assertNull(IdentModules::fromSession(session()->driver(), null));
        $this->assertStringNotContainsString(self::ORG, (string) json_encode(session()->all()));
    }

    public function test_abschluss_ohne_neue_anmeldung_fuellt_nicht_die_sitzung_der_angemeldeten_person(): void
    {
        $this->login();
        $this->assertNotNull($this->stored());

        $this->loginSucceeds = false;
        $this->login();

        $this->assertSame(1, $this->identCalls());
        $this->assertNull($this->stored());
    }

    private function identCalls(): int
    {
        return Http::recorded(fn (ClientRequest $r) => str_starts_with($r->url(), self::IDENT))->count();
    }

    public function test_fehler_protokolliert_nur_den_grund(): void
    {
        $logged = [];
        Log::listen(function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message.' '.json_encode($message->context);
        });
        $this->identMode = 'error';

        $this->login();

        $this->assertContains('eduksx.modules.ident_failed {"reason":"status"}', $logged);
        $all = implode("\n", $logged);
        foreach (['zugang-0001', self::ORG, 'sub-0001'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    public function test_kein_abruf_ohne_erfolgreiche_anmeldung_oder_bei_anderem_anbieter(): void
    {
        $this->loginSucceeds = false;
        $this->login();
        $this->loginSucceeds = true;
        $this->login('gen');

        Http::assertNotSent(fn (ClientRequest $r) => str_starts_with($r->url(), self::IDENT));
        $this->assertNull($this->stored());
    }

    public function test_tokenset_gibt_das_token_nie_preis(): void
    {
        $tokens = new TokenSet('id-0001', 'zugang-0001');

        $this->assertStringNotContainsString('zugang-0001', print_r($tokens, true));
        $this->assertStringNotContainsString('zugang-0001', (string) $tokens);
        $this->expectException(LogicException::class);
        serialize($tokens);
    }
}
