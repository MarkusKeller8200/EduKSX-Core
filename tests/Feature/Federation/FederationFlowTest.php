<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Federation\AuthorizationRequest;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Tests\TestCase;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenSSLAsymmetricKey;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ablauf mit PKCE, Routen und Controller (docs/PLAN-OIDC-CLIENT-2026-12.md §3 Regeln 1 und 5, Auflage P3; #218). Der
 * Anbieter ist mit Http::fake nachgestellt; alle Werte sind erfunden (Auflage P9).
 */
final class FederationFlowTest extends TestCase
{
    // Fehlversuche landen im Sicherheitsprotokoll, falls eine frühere Testklasse dessen Tabelle angelegt hat: unter
    // PostgreSQL bleibt sie bestehen, ohne Transaktion blieben die Einträge für spätere Klassen stehen (#310).
    use DatabaseTransactions;

    private const ISSUER = 'https://id.example.test';

    private static ?OpenSSLAsymmetricKey $key = null;

    /** Zuletzt an den Token-Endpunkt gesendete Formularfelder. */
    private array $tokenRequest = [];

    private ?string $issuedNonce = null;

    private int $tokenCalls = 0;

    /** Verhalten des Token-Endpunkts: ok, error (500) oder down (Verbindungsfehler). */
    private string $tokenMode = 'ok';

    /** @var list<Identity> */
    private array $completed = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.federation.routes', true);
        $app['config']->set('eduksx.federation.providers', ['gen' => ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1']]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        putenv('EDUKSX_FEDERATION_GEN_SECRET=geheim-0001');
        Http::preventStrayRequests();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T03:00:00Z'));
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
            self::ISSUER.'/token' => function (ClientRequest $request) {
                $this->tokenCalls++;
                parse_str($request->body(), $this->tokenRequest);
                if ($this->tokenMode === 'down') {
                    throw new ConnectionException('Verbindung abgebrochen');
                }
                if ($this->tokenMode === 'error') {
                    return Http::response(['error' => 'invalid_grant', 'error_description' => 'Code code-geheim-0001 ungültig'], 500);
                }
                $now = CarbonImmutable::now()->getTimestamp();

                return Http::response([
                    'id_token' => JWT::encode(['iss' => self::ISSUER, 'aud' => 'client-1', 'sub' => 'sub-0001', 'iat' => $now, 'exp' => $now + 300, 'nonce' => $this->issuedNonce, 'email' => 'person@example.test'], self::$key, 'RS256', 'rsa-1'),
                    'access_token' => 'zugang-0001',
                    'refresh_token' => 'erneuern-0001',
                ]);
            },
        ]);
        Federation::completeUsing(function (Request $request, Identity $identity): Response {
            $this->completed[] = $identity;

            return redirect('/start');
        });
    }

    protected function tearDown(): void
    {
        putenv('EDUKSX_FEDERATION_GEN_SECRET');
        Federation::completeUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, string> Abfrage der Weiterleitung zum Anbieter */
    private function start(): array
    {
        $response = $this->get('/anmelden/extern/gen');
        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith(self::ISSUER.'/authorize?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->issuedNonce = $query['nonce'];

        /** @var array<string, string> $query */
        return $query;
    }

    public function test_ablauf_mit_pkce_und_ohne_tokens_in_der_sitzung(): void
    {
        $query = $this->start();
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('client-1', $query['client_id']);
        $this->assertSame('openid', $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('http://localhost/anmelden/extern/gen/rueck', $query['redirect_uri']);
        $sessionId = session()->getId();

        $response = $this->get('/anmelden/extern/gen/rueck?code=code-0001&state='.$query['state']);

        $response->assertRedirect('/start');
        $this->assertCount(1, $this->completed);
        $this->assertSame('sub-0001', $this->completed[0]->subject);
        // PKCE: der Prüfwert passt zur Herausforderung
        $this->assertSame($query['code_challenge'], AuthorizationRequest::challenge($this->tokenRequest['code_verifier']));
        $this->assertSame('authorization_code', $this->tokenRequest['grant_type']);
        $this->assertSame($query['redirect_uri'], $this->tokenRequest['redirect_uri']);
        Http::assertSent(fn (ClientRequest $r) => $r->url() === self::ISSUER.'/token' && $r->hasHeader('Authorization', 'Basic '.base64_encode('client-1:geheim-0001')));
        // Sitzungs-ID erneuert, nichts vom Token in der Sitzung
        $this->assertNotSame($sessionId, session()->getId());
        $session = (string) json_encode(session()->all());
        foreach (['zugang-0001', 'erneuern-0001', 'person@example.test', $this->tokenRequest['code_verifier'], $query['state']] as $secret) {
            $this->assertStringNotContainsString($secret, $session);
        }
    }

    public function test_falscher_und_wiederholter_state_wird_abgelehnt(): void
    {
        $query = $this->start();

        $this->get('/anmelden/extern/gen/rueck?code=code-0001&state=falsch')->assertRedirect('/anmelden')->assertSessionHas(Federation::FAILURE);
        $this->get('/anmelden/extern/gen/rueck?code=code-0001&state='.$query['state'])->assertRedirect('/start');
        // wiederholter Code mit demselben state
        $this->get('/anmelden/extern/gen/rueck?code=code-0001&state='.$query['state'])->assertRedirect('/anmelden');
        $this->assertSame(1, $this->tokenCalls);
        $this->assertCount(1, $this->completed);
    }

    public function test_state_gilt_nur_einmal_auch_nach_fehler(): void
    {
        $query = $this->start();

        $this->get('/anmelden/extern/gen/rueck?error=access_denied&state='.$query['state'])->assertRedirect('/anmelden');
        $this->get('/anmelden/extern/gen/rueck?code=code-0001&state='.$query['state'])->assertRedirect('/anmelden');
        $this->assertSame(0, $this->tokenCalls);
    }

    public function test_falsche_ruecksprungadresse_wird_abgelehnt(): void
    {
        $query = $this->start();

        $this->get('https://other.example.test/anmelden/extern/gen/rueck?code=code-0001&state='.$query['state'])->assertRedirect('/anmelden');
        $this->assertSame(0, $this->tokenCalls);
    }

    public function test_antwort_eines_anderen_ausstellers_wird_abgelehnt(): void
    {
        $query = $this->start();

        $this->get('/anmelden/extern/gen/rueck?code=code-0001&iss='.urlencode('https://evil.example.test').'&state='.$query['state'])->assertRedirect('/anmelden');
        $this->assertSame(0, $this->tokenCalls);
    }

    public function test_falsche_nonce_wird_abgelehnt(): void
    {
        $query = $this->start();
        $this->issuedNonce = 'fremd';

        $this->get('/anmelden/extern/gen/rueck?code=code-0001&state='.$query['state'])->assertRedirect('/anmelden');
        $this->assertCount(0, $this->completed);
    }

    public function test_ohne_geheimnis_oder_abschluss_keine_anmeldung(): void
    {
        $query = $this->start();
        Federation::completeUsing(null);

        $this->get('/anmelden/extern/gen/rueck?code=code-0001&state='.$query['state'])->assertRedirect('/anmelden');

        putenv('EDUKSX_FEDERATION_GEN_SECRET');
        $query = $this->start();
        $this->get('/anmelden/extern/gen/rueck?code=code-0002&state='.$query['state'])->assertRedirect('/anmelden');
        $this->assertSame(1, $this->tokenCalls);
    }

    public function test_geheimnis_code_und_pruefwert_nie_in_protokoll_antwort_oder_sitzung(): void
    {
        $logged = [];
        Log::listen(function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message.' '.json_encode($message->context);
        });
        foreach (['error', 'down'] as $mode) {
            $this->tokenMode = $mode;
            $query = $this->start();
            $response = $this->get('/anmelden/extern/gen/rueck?code=code-geheim-0001&state='.$query['state']);

            $response->assertRedirect('/anmelden');
            $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
            $everything = implode("\n", $logged).(string) $response->getContent().json_encode(session()->all()).json_encode($response->headers->all());
            foreach (['geheim-0001', 'code-geheim-0001', $this->tokenRequest['code_verifier']] as $secret) {
                $this->assertStringNotContainsString($secret, $everything, $mode);
            }
        }
        $this->assertSame(2, $this->tokenCalls);
    }

    public function test_unbekannter_anbieter_404(): void
    {
        $this->get('/anmelden/extern/google')->assertNotFound();
        $this->get('/anmelden/extern/Gen')->assertNotFound();
    }

    public function test_hoechstens_fuenf_offene_anmeldungen(): void
    {
        $first = $this->start();
        foreach (range(1, AuthorizationRequest::MAX_PENDING) as $i) {
            $this->start();
        }

        $this->assertCount(AuthorizationRequest::MAX_PENDING, (array) session(AuthorizationRequest::SESSION));
        $this->get('/anmelden/extern/gen/rueck?code=code-0001&state='.$first['state'])->assertRedirect('/anmelden');
    }

    public function test_offene_anmeldung_verfaellt_nach_zehn_minuten(): void
    {
        $query = $this->start();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(AuthorizationRequest::TTL + 1));

        $this->get('/anmelden/extern/gen/rueck?code=code-0001&state='.$query['state'])->assertRedirect('/anmelden');
    }
}
