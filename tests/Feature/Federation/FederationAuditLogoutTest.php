<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationAudit;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Tests\TestCase;
use Firebase\JWT\JWT;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Abmelden, Sicherheitsprotokoll und Probeanmeldung (docs/PLAN-OIDC-CLIENT-2026-12.md §3 Regel 10, Auflagen P4 und P8;
 * #220). Alle Werte erfunden (Auflage P9).
 */
final class FederationAuditLogoutTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://id.example.test';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        // Einstellungen angelegt: sonst bricht die fehlende Tabelle auf PostgreSQL die Testtransaktion ab
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/settings');
    }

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
        Http::preventStrayRequests();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T03:00:00Z'));
        Federation::accountsUsing(new TestAccounts([
            ['id' => '0f1e2d3c-0000-4000-8000-000000000017', 'login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'],
        ]));
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        putenv('EDUKSX_FEDERATION_GEN_SECRET');
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function fakeProvider(bool $endSession = true): void
    {
        Http::fake([
            self::ISSUER.'/.well-known/openid-configuration' => Http::response([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => self::ISSUER.'/authorize',
                'token_endpoint' => self::ISSUER.'/token',
                'jwks_uri' => self::ISSUER.'/keys',
            ] + ($endSession ? ['end_session_endpoint' => self::ISSUER.'/logout'] : [])),
            self::ISSUER.'/keys' => Http::response(['keys' => [$this->jwk()]]),
        ]);
    }

    /** @return array<string, string> öffentlicher Schlüssel, je Lauf erzeugt */
    private function jwk(): array
    {
        $details = openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]));

        return ['kty' => 'RSA', 'kid' => 'rsa-1', 'use' => 'sig', 'n' => JWT::urlsafeB64Encode($details['rsa']['n']), 'e' => JWT::urlsafeB64Encode($details['rsa']['e'])];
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

    private function request(): Request
    {
        $request = Request::create('/anmelden/extern/gen/rueck');
        $request->setLaravelSession($this->app['session.store']);

        return $request;
    }

    public function test_protokoll_mit_fester_feldliste_ohne_subjekt_und_tokens(): void
    {
        $identity = new Identity('gen', self::ISSUER, 'sub-geheim-0001', acr: 'mfa', amr: ['otp'], sid: 'sid-geheim-0001');
        FederatedLogin::complete($this->request(), $identity, Federation::accounts());
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'falsch']);
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'])->assertRedirect('/start/0f1e2d3c-0000-4000-8000-000000000017');
        $this->get('/anmelden/extern/gen/rueck?code=c&state=falsch')->assertRedirect('/anmelden');

        $events = $this->events();
        $this->assertSame(['identity.link_refused', 'identity.linked', 'login.succeeded', 'login.failed'], array_column($events, 'action'));
        $this->assertSame(['method' => 'oidc', 'provider' => 'gen', 'reason' => 'link_refused'], $events[0]['details']);
        $this->assertNull($events[0]['actor_id']);
        $this->assertSame('0f1e2d3c-0000-4000-8000-000000000017', $events[1]['actor_id']);
        $this->assertSame(['method' => 'oidc', 'provider' => 'gen'], $events[2]['details']);
        $this->assertSame('state', $events[3]['details']['reason']);
        $all = (string) json_encode(DB::table('security_events')->get());
        foreach (['sub-geheim-0001', 'sid-geheim-0001', 'lehrperson@example.test', 'Passwort'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
        $this->assertSame('gen', session(Federation::SESSION_PROVIDER));
    }

    public function test_unbekannte_ereignisse_und_codes_werden_nicht_geschrieben(): void
    {
        FederationAudit::record('login.custom', 'gen');
        FederationAudit::record('login.failed', 'gen', null, 'freitext mit sub-0001');

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('malformed', $events[0]['details']['reason']);
    }

    public function test_verweis_ohne_konto_wird_als_geloest_protokolliert(): void
    {
        IdentityLinks::link(new Identity('gen', self::ISSUER, 'sub-0002'), '0f1e2d3c-0000-4000-8000-000000000099');

        try {
            FederatedLogin::complete($this->request(), new Identity('gen', self::ISSUER, 'sub-0002'), Federation::accounts());
        } catch (FederationFailed) {
        }

        $this->assertSame(['identity.unlinked'], array_column($this->events(), 'action'));
    }

    public function test_abmelden_beendet_zuerst_die_sitzung_dann_beim_anbieter(): void
    {
        $this->fakeProvider();
        $this->actingAs(new GenericUser(['id' => '0f1e2d3c-0000-4000-8000-000000000017', 'remember_token' => null]));
        session([Federation::SESSION_PROVIDER => 'gen', 'modul' => 'daten']);

        $response = $this->post('/anmelden/extern/abmelden');

        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith(self::ISSUER.'/logout?', $location);
        $this->assertStringContainsString('client_id=client-1', $location);
        $this->assertStringContainsString('post_logout_redirect_uri='.rawurlencode('http://localhost'), $location);
        $this->assertStringNotContainsString('id_token_hint', $location);
        $this->assertFalse(Auth::check());
        $this->assertNull(session('modul'));
    }

    public function test_abmelden_auch_wenn_der_anbieter_nicht_antwortet(): void
    {
        Http::fake([self::ISSUER.'/*' => Http::response('', 503)]);
        $this->actingAs(new GenericUser(['id' => '0f1e2d3c-0000-4000-8000-000000000017', 'remember_token' => null]));
        session([Federation::SESSION_PROVIDER => 'gen', 'modul' => 'daten']);

        $this->post('/anmelden/extern/abmelden')->assertRedirect('/');

        $this->assertFalse(Auth::check());
        $this->assertNull(session('modul'));
    }

    public function test_abmelden_ohne_fremde_zieladresse_und_mit_eigenem_guard(): void
    {
        config(['eduksx.federation.after_logout' => 'https://evil.example.test/', 'eduksx.federation.guard' => 'web']);
        $this->actingAs(new GenericUser(['id' => '0f1e2d3c-0000-4000-8000-000000000017', 'remember_token' => null]), 'web');
        Http::fake([self::ISSUER.'/*' => fn () => throw new \RuntimeException('Anbieter wirft')]);
        session([Federation::SESSION_PROVIDER => 'gen']);

        $this->post('/anmelden/extern/abmelden')->assertRedirect('/');
        $this->assertFalse(Auth::guard('web')->check());

        config(['eduksx.federation.after_logout' => '//evil.example.test']);
        $this->post('/anmelden/extern/abmelden')->assertRedirect('/');
    }

    public function test_probeanmeldung_meldet_erfolg(): void
    {
        $this->fakeProvider(false);
        putenv('EDUKSX_FEDERATION_GEN_SECRET=geheim-0001');

        $this->artisan('eduksx:anmeldung-pruefen', ['anbieter' => 'gen'])
            ->expectsOutputToContain('Discovery: in Ordnung.')
            ->expectsOutputToContain('Schlüssel: 1 brauchbar.')
            ->expectsOutputToContain('Client-Geheimnis: gesetzt.')
            ->expectsOutputToContain('Abmeldeadresse')
            ->doesntExpectOutputToContain('geheim-0001')
            ->assertSuccessful();
    }

    public function test_probeanmeldung_meldet_verstaendliche_fehler(): void
    {
        $this->artisan('eduksx:anmeldung-pruefen', ['anbieter' => 'google'])->expectsOutputToContain('nicht eingerichtet')->assertFailed();

        $this->fakeProvider();
        $this->artisan('eduksx:anmeldung-pruefen', ['anbieter' => 'gen'])->expectsOutputToContain('Client-Geheimnis fehlt')->assertFailed();

        config(['eduksx.federation.providers.down' => ['kind' => 'generic', 'issuer' => 'https://down.example.test', 'client_id' => 'c']]);
        Http::fake(['https://down.example.test/*' => Http::response('', 503)]);
        $this->artisan('eduksx:anmeldung-pruefen', ['anbieter' => 'down'])->expectsOutputToContain('(discovery_failed)')->assertFailed();
    }
}
