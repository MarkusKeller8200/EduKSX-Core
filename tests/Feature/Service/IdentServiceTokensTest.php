<?php

namespace EduKSX\Core\Tests\Feature\Service;

use Carbon\CarbonImmutable;
use EduKSX\Core\Service\ServiceAccountAudit;
use EduKSX\Core\Service\ServiceAccounts;
use EduKSX\Core\Service\ServiceCaller;
use EduKSX\Core\Testing\FakeIdent;
use EduKSX\Core\Tests\Fixtures\Account;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/** Zugriffstoken von Ident für Dienste (Client Credentials, #417). Anbieter ist {@see FakeIdent}; alle Werte erfunden. */
final class IdentServiceTokensTest extends TestCase
{
    use RefreshDatabase;

    private const AUDIENCE = 'fake-api-0001';

    private FakeIdent $ident;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/service-accounts');
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T15:00:00Z'));
        $this->ident = FakeIdent::install(module: 'demo');
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'eduksx.federation.ident_provider' => 'ident',
            'eduksx.service_accounts.ident' => ['enabled' => true, 'audience' => self::AUDIENCE, 'per_minute' => 5],
            'eduksx.service_accounts.scopes' => ['demo:terms.read' => 'Lesen', 'demo:terms.write' => 'Bearbeiten'],
            'eduksx.service_accounts.legacy_scopes' => ['read-org' => ['demo:terms.read']],
        ]);
        $answer = function (Request $request) {
            $caller = $request->attributes->get(ServiceCaller::ATTRIBUTE);

            return ['kind' => $caller->kind, 'id' => $caller->id, 'scopes' => $caller->scopes, 'organization' => $caller->organizationId, 'account' => $request->attributes->has('service_token')];
        };
        Route::middleware('eduksx.service-token:demo:terms.read')->get('/api/v1/lesen', $answer);
        Route::middleware('eduksx.service-token')->get('/api/v1/offen', $answer);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        putenv('EDUKSX_FEDERATION_IDENT_SECRET');
        parent::tearDown();
    }

    private function request(string $token, string $path = '/api/v1/lesen'): TestResponse
    {
        return $this->getJson($path, ['Authorization' => 'Bearer '.$token]);
    }

    public function test_dienst_mit_passendem_scope_kommt_durch(): void
    {
        $token = $this->ident->serviceToken(self::AUDIENCE, ['openid', 'demo:terms.read', 'read-org', 'glossary:terms.read']);

        $this->request($token)->assertOk()->assertExactJson(['kind' => 'ident', 'id' => 'fake-service-0001', 'scopes' => ['demo:terms.read'], 'organization' => $this->ident->organization, 'account' => false]);
        $this->request($this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read'], type: 'at+jwt'))->assertOk();

        $rows = ServiceAccountAudit::query()->get();
        $this->assertCount(1, $rows, 'je Dienst und Stunde ein Eintrag');
        $this->assertSame('ident_token.used', $rows[0]->action);
        $this->assertStringNotContainsString($token, (string) json_encode($rows));
    }

    public function test_fehlender_scope_ergibt_403(): void
    {
        $this->request($this->ident->serviceToken(self::AUDIENCE, ['demo:terms.write']))->assertForbidden();
        $this->request($this->ident->serviceToken(self::AUDIENCE, ['read-org']))->assertForbidden();   // alte Namen gelten hier nie
        $this->request($this->ident->serviceToken(self::AUDIENCE, [], ['scope' => null]))->assertForbidden();
        // auch ohne verlangten Scope genügt kein beliebiges Token
        $this->request($this->ident->serviceToken(self::AUDIENCE, ['openid']), '/api/v1/offen')->assertForbidden();
        $this->request($this->ident->serviceToken(self::AUDIENCE, ['demo:terms.write']), '/api/v1/offen')->assertOk();
    }

    /** @return array<string, array{array<string, mixed>, 1?: string}> */
    public static function ungueltig(): array
    {
        return [
            'fremder Aussteller' => [['iss' => 'https://anderer.example.test']],
            'fremde Zielgruppe' => [['aud' => 'andere-api']],
            'abgelaufen' => [['iat' => 1, 'exp' => 200]],
            'zu lange gültig' => [['exp' => 1797606000 + 311]],
            'ohne exp' => [['exp' => null]],
            'ohne iat' => [['iat' => null]],
            'ohne jti' => [['jti' => null]],
            'ohne client_id' => [['client_id' => null]],
            'ohne sub' => [['sub' => null]],
            'mit nonce' => [['nonce' => 'n-1']],
            'mit auth_time' => [['auth_time' => 1797606000]],
            'mit sid' => [['sid' => 'fake-sid-0001']],
            'mit amr' => [['amr' => ['pwd']]],
            'mit azp' => [['azp' => 'fake-client-1']],
            'im Auftrag einer anderen Stelle' => [['act' => ['sub' => 'x']]],
            'Rollen einer Person' => [['eduksx_roles' => ['actor' => 'person', 'modules' => []]]],
            'Plattformrollen einer Person' => [['eduksx_platform' => ['actor' => 'person', 'modules' => []]]],
            'ohne Beleg «Dienst» (Person bei ausgefallener Brücke)' => [['eduksx_roles' => null, 'eduksx_orgs' => null]],
            'Dienst und Person zugleich' => [['eduksx_platform' => ['actor' => 'person', 'modules' => []], 'eduksx_roles' => ['actor' => 'service', 'modules' => []]]],
            'Organisation ungültig' => [['eduksx_roles' => ['actor' => 'service', 'organization_id' => 'x', 'modules' => []]]],
            'Logout-Token' => [[], 'logout+jwt'],
        ];
    }

    /** @param  array<string, mixed>  $claims */
    #[DataProvider('ungueltig')]
    public function test_ungueltige_tokens_ergeben_401(array $claims, string $type = 'JWT'): void
    {
        $this->request($this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read'], $claims, $type))
            ->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_id_token_einer_person_wird_nie_angenommen(): void
    {
        $claims = ['aud' => ['fake-client-1', self::AUDIENCE], 'client_id' => 'fake-client-1', 'jti' => 'j-1', 'scope' => 'demo:terms.read'] + $this->ident->claims();
        $this->request(FakeIdent::sign($claims))->assertUnauthorized();
    }

    public function test_abruflimit_je_dienst(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->request($this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read']))->assertOk();
        }
        $this->request($this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read']))->assertStatus(429)->assertHeader('Retry-After');
        $this->request($this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read'], ['sub' => 'fake-service-0002']))->assertOk();
    }

    public function test_anbieter_nicht_erreichbar_ergibt_503(): void
    {
        $token = $this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read']);
        Cache::flush();
        Http::swap(new Factory);
        Http::fake(fn () => throw new ConnectionException('nicht erreichbar'));

        $this->request($token)->assertStatus(503)->assertHeader('Retry-After');
    }

    public function test_ausgeschaltet_oder_ohne_zielgruppe_gilt_kein_token(): void
    {
        $token = $this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read']);
        config(['eduksx.service_accounts.ident.audience' => '']);
        $this->request($token)->assertUnauthorized();
        config(['eduksx.service_accounts.ident.audience' => self::AUDIENCE, 'eduksx.service_accounts.ident.enabled' => false]);
        $this->request($token)->assertUnauthorized();
    }

    public function test_servicekonten_gelten_weiter_und_nennen_den_aufrufer(): void
    {
        $accounts = app(ServiceAccounts::class);
        config(['eduksx.service_accounts.scope_abilities' => ['demo:terms.read' => 'terms.read']]);
        Gate::define('terms.read', fn (): bool => true);
        $person = new Account;
        $person->id = '0193a1b2-0000-7000-8000-00000000a001';
        $account = $accounts->create($person, 'Beispiel', 'Test', ['demo:terms.read'], '0193a1b2-0000-7000-8000-00000000b001');
        ['plain' => $plain] = $accounts->createToken($person, $account, 'a', 30);

        $this->request($plain)->assertOk()->assertExactJson(['kind' => 'account', 'id' => (string) $account->getKey(), 'scopes' => ['demo:terms.read'], 'organization' => '0193a1b2-0000-7000-8000-00000000b001', 'account' => true]);
    }
}
