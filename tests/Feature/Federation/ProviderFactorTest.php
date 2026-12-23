<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Federation\ProviderFactor;
use EduKSX\Core\Tests\TestCase;
use Firebase\JWT\JWT;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Faktor des Anbieters aus `acr`/`amr`, frische Bestätigung über den Anbieter und Protokoll beim Abmelden (#353,
 * Auflagen R6, R12, R14). Der Anbieter ist mit Http::fake nachgestellt; alle Werte sind erfunden, Adressen auf `.example`.
 */
final class ProviderFactorTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://id.example.test';

    private const ACCOUNT = '0f1e2d3c-0000-4000-8000-000000000017';

    private static ?OpenSSLAsymmetricKey $key = null;

    /** @var array<string, mixed> zusätzliche Claims des nächsten ID-Tokens */
    private array $claims = [];

    private ?string $issuedNonce = null;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/settings');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.federation.routes', true);
        $app['config']->set('eduksx.federation.providers', [
            'gen' => ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1', 'second_factor' => true],
            'ohne' => ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1'],
        ]);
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
            self::ISSUER.'/token' => function () {
                $now = CarbonImmutable::now()->getTimestamp();

                return Http::response(['id_token' => JWT::encode($this->claims + [
                    'iss' => self::ISSUER, 'aud' => 'client-1', 'sub' => 'sub-0001', 'iat' => $now, 'exp' => $now + 300, 'nonce' => $this->issuedNonce,
                ], self::$key, 'RS256', 'rsa-1')]);
            },
        ]);
        Federation::accountsUsing(new TestAccounts([['id' => self::ACCOUNT, 'login' => 'lehrperson@schule.example', 'password' => 'Passwort-0001']]));
        IdentityLinks::link(new Identity('gen', self::ISSUER, 'sub-0001'), self::ACCOUNT);
    }

    protected function tearDown(): void
    {
        putenv('EDUKSX_FEDERATION_GEN_SECRET');
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, string> Abfrage der Weiterleitung zum Anbieter */
    private function go(string $path): array
    {
        $response = $this->get($path);
        $response->assertRedirect();
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->issuedNonce = $query['nonce'] ?? null;

        /** @var array<string, string> $query */
        return $query;
    }

    /** @return list<array{action: string, actor_id: string|null, details: array<string, mixed>}> */
    private function events(): array
    {
        return DB::table('security_events')->orderBy('id')->get()->map(fn ($row): array => [
            'action' => (string) $row->action,
            'actor_id' => $row->actor_id,
            'details' => (array) json_decode((string) $row->details, true),
        ])->all();
    }

    private function sessionRequest(): Request
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);

        return $request;
    }

    private function signedIn(string $provider = 'gen'): void
    {
        $this->actingAs(new GenericUser(['id' => self::ACCOUNT, 'remember_token' => null]));
        session([Federation::SESSION_PROVIDER => $provider]);
    }

    /** @return array<string, array{0: string, 1: list<string>|string|null, 2: bool}> */
    public static function passkeyBelege(): array
    {
        return [
            'Ident: Passkey' => ['ident', ['user', 'mfa'], true],
            'Ident: Reihenfolge egal' => ['ident', ['mfa', 'user'], true],
            'Ident: Passwort' => ['ident', ['pwd'], false],
            'Ident: Passwort und TOTP' => ['ident', ['pwd', 'otp', 'mfa'], false],
            'Ident: Passwort und U2F' => ['ident', ['pwd', 'user', 'mfa'], false],
            'Ident: Code und Passkey' => ['ident', ['user', 'otp', 'mfa'], false],
            'Ident: U2F ohne mfa' => ['ident', ['user'], false],
            'Ident: externer Anbieter' => ['ident', [], false],
            'Ident: kein amr' => ['ident', null, false],
            'Ident: amr als Text' => ['ident', 'user mfa', false],
            'Ident: fido zählt nur bei Entra' => ['ident', ['fido', 'mfa'], false],
            'Entra: Passkey' => ['entra', ['fido', 'mfa'], true],
            'Entra: Windows Hello' => ['entra', ['hwk', 'mfa', 'ngcmfa'], false],
            'Entra: Passwort und MFA' => ['entra', ['pwd', 'mfa'], false],
            'Allgemeines OIDC' => ['generic', ['user', 'mfa'], false],
            'Google' => ['google', ['user', 'mfa'], false],
        ];
    }

    /** @param  list<string>|string|null  $amr */
    #[DataProvider('passkeyBelege')]
    public function test_beleg_fuer_passkey_je_anbieterart(string $kind, array|string|null $amr, bool $expected): void
    {
        $config = ['kind' => $kind, 'client_id' => 'client-1', 'second_factor' => $kind !== 'google'] + match ($kind) {
            'entra' => ['tenant_id' => '11111111-2222-4333-8444-555555555555'],
            'google' => ['domains' => ['schule.example']],
            default => ['issuer' => self::ISSUER],
        };
        $claims = $amr === null ? [] : ['amr' => $amr];

        $this->assertSame($expected, ProviderFactor::passkey(Provider::fromArray('test', $config), $claims));
        $this->assertFalse(ProviderFactor::passkey(Provider::fromArray('test', ['second_factor' => false] + $config), $claims), 'ab Werk aus (FA2)');
    }

    public function test_anmeldung_mit_beleg_merkt_nur_das_ergebnis(): void
    {
        $this->claims = ['amr' => ['pwd', 'mfa'], 'acr' => 'urn:geheim-acr'];
        $query = $this->go('/anmelden/extern/gen');
        $this->assertArrayNotHasKey('login_hint', $query, 'R6');
        $this->assertArrayNotHasKey('max_age', $query);

        $this->get('/anmelden/extern/gen/rueck?code=c&state='.$query['state'])->assertRedirect('/start/'.self::ACCOUNT);

        $this->assertSame(self::ACCOUNT, session(Federation::SESSION_FACTOR));
        $this->assertFalse(StepUp::isFresh($this->sessionRequest()), 'Anmeldung allein ist keine frische Bestätigung');
        // gebunden an das Konto: eine andere Anmeldung in derselben Sitzung erbt das Ergebnis nicht
        $this->actingAs(new GenericUser(['id' => self::ACCOUNT, 'remember_token' => null]));
        $this->assertTrue(Federation::providerFactor($this->sessionRequest()));
        $this->actingAs(new GenericUser(['id' => '0f1e2d3c-0000-4000-8000-000000000099', 'remember_token' => null]));
        $this->assertFalse(Federation::providerFactor($this->sessionRequest()));
        $session = (string) json_encode(session()->all());
        foreach (['urn:geheim-acr', 'pwd', '"mfa"'] as $raw) {
            $this->assertStringNotContainsString($raw, $session, 'R6: nur das Ergebnis in der Sitzung');
        }
        $events = $this->events();
        $this->assertSame('login.succeeded', $events[0]['action']);
        $this->assertSame(['method' => 'oidc', 'provider' => 'gen', 'factor' => 'provider'], $events[0]['details']);
    }

    public function test_ohne_beleg_verlangt_das_modul_den_eigenen_faktor(): void
    {
        session([Federation::SESSION_FACTOR => self::ACCOUNT]);   // Rest einer früheren Anmeldung
        $this->claims = ['amr' => ['pwd'], 'acr' => 'mfa'];
        $query = $this->go('/anmelden/extern/gen');

        $this->get('/anmelden/extern/gen/rueck?code=c&state='.$query['state'])->assertRedirect('/start/'.self::ACCOUNT);

        $this->assertNull(session(Federation::SESSION_FACTOR));
        $this->assertSame(['method' => 'oidc', 'provider' => 'gen'], $this->events()[0]['details']);
    }

    public function test_bestaetigung_nur_angemeldet_ueber_denselben_anbieter_mit_freigabe(): void
    {
        $this->get('/anmelden/extern/gen/bestaetigen')->assertForbidden();

        $this->signedIn('ohne');
        $this->get('/anmelden/extern/ohne/bestaetigen')->assertForbidden();   // ohne second_factor
        $this->get('/anmelden/extern/gen/bestaetigen')->assertForbidden();    // Sitzung über anderen Anbieter

        $this->signedIn();
        $query = $this->go('/anmelden/extern/gen/bestaetigen');
        $this->assertSame('login', $query['prompt']);
        $this->assertSame('0', $query['max_age']);
        $this->assertArrayNotHasKey('login_hint', $query);
    }

    public function test_frische_bestaetigung_ueber_den_anbieter(): void
    {
        $this->signedIn();
        $query = $this->go('/anmelden/extern/gen/bestaetigen');
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(20));
        $this->claims = ['amr' => ['pwd', 'mfa'], 'auth_time' => CarbonImmutable::now()->getTimestamp() - 5];
        $before = session()->getId();

        $this->get('/anmelden/extern/gen/rueck?code=c&state='.$query['state'])->assertRedirect('/')->assertSessionHas('status', __('eduksx::auth.step_up_confirmed'));

        $this->assertNotSame($before, session()->getId(), 'neue Sitzungs-ID');
        $this->assertTrue(StepUp::isFresh($this->sessionRequest()));
        $this->assertAuthenticated();
        $events = $this->events();
        $this->assertSame(['step_up.succeeded'], array_column($events, 'action'));
        $this->assertSame(self::ACCOUNT, $events[0]['actor_id']);
        $this->assertSame(['method' => 'oidc', 'provider' => 'gen', 'factor' => 'provider'], $events[0]['details']);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function gescheitert(): array
    {
        return [
            'ohne mfa' => [['amr' => ['pwd'], 'auth_time' => 1797562800], 'step_up_failed'],
            'ohne auth_time' => [['amr' => ['mfa']], 'step_up_failed'],
            'alte Anmeldung beim Anbieter' => [['amr' => ['mfa'], 'auth_time' => 1797562800 - 3600], 'step_up_failed'],
            'andere Person beim Anbieter' => [['amr' => ['mfa'], 'auth_time' => 1797562800, 'sub' => 'sub-0002'], 'subject_mismatch'],
        ];
    }

    /** @param  array<string, mixed>  $claims */
    #[DataProvider('gescheitert')]
    public function test_gescheiterte_bestaetigung_laesst_angemeldet_und_verlangt_den_eigenen_faktor(array $claims, string $reason): void
    {
        $this->assertSame(1797562800, CarbonImmutable::now()->getTimestamp());
        $this->signedIn();
        $query = $this->go('/anmelden/extern/gen/bestaetigen');
        $this->claims = $claims;

        $response = $this->get('/anmelden/extern/gen/rueck?code=c&state='.$query['state']);

        $this->assertStringNotContainsString('/anmelden', (string) $response->headers->get('Location'));
        $response->assertSessionHas('status', __('eduksx::auth.federation_step_up_failed'));
        $this->assertFalse(StepUp::isFresh($this->sessionRequest()));
        $this->assertAuthenticated();
        $events = $this->events();
        $this->assertSame(['step_up.failed'], array_column($events, 'action'));
        $this->assertSame(['method' => 'oidc', 'provider' => 'gen', 'reason' => $reason], $events[0]['details']);
        $this->assertStringNotContainsString('sub-0002', (string) json_encode(DB::table('security_events')->get()));
    }

    public function test_bestaetigung_nach_abmelden_zaehlt_nicht(): void
    {
        $this->signedIn();
        $query = $this->go('/anmelden/extern/gen/bestaetigen');
        auth()->logout();
        $this->claims = ['amr' => ['mfa'], 'auth_time' => CarbonImmutable::now()->getTimestamp()];

        $this->get('/anmelden/extern/gen/rueck?code=c&state='.$query['state']);

        $this->assertFalse(StepUp::isFresh($this->sessionRequest()));
        $this->assertSame(['step_up.failed'], array_column($this->events(), 'action'));
    }

    public function test_abmelden_wird_protokolliert(): void
    {
        $this->signedIn();

        $this->post('/anmelden/extern/abmelden')->assertRedirect('/');

        $events = $this->events();
        $this->assertSame(['logout.succeeded'], array_column($events, 'action'));
        $this->assertSame(self::ACCOUNT, $events[0]['actor_id']);
        $this->assertSame(['method' => 'oidc', 'provider' => 'gen'], $events[0]['details']);
        $this->assertNull(session(Federation::SESSION_FACTOR));
    }

    /** Ausser bei Ident gilt der Vermerk zur neuen Anmeldung nur einmal: Ohne Beleg käme die Person sonst nie mehr hinein (#518). */
    public function test_neue_anmeldung_bei_anderen_anbietern_nur_einmal(): void
    {
        $this->withSession([Federation::SESSION_REAUTHENTICATE => 'gen']);
        $this->assertStringContainsString('prompt=login', (string) $this->get('/anmelden/extern/gen')->headers->get('Location'));
        $this->assertStringNotContainsString('prompt=login', (string) $this->get('/anmelden/extern/gen')->headers->get('Location'));
    }
}
