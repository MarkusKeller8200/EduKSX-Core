<?php

namespace EduKSX\Core\Tests\Feature\Service;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Service\IdentServiceTokens;
use EduKSX\Core\Service\ServiceAccessLog;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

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
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T15:00:00Z'));
        $this->ident = FakeIdent::install(module: 'demo');
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'eduksx.federation.ident_provider' => 'ident',
            'eduksx.service_accounts.ident' => ['enabled' => true, 'audience' => self::AUDIENCE, 'per_minute' => 5, 'organizations' => strtoupper($this->ident->organization)],
            'eduksx.service_accounts.technical_scopes' => ['demo:terms.read'],
            'eduksx.access_state.enabled' => true,
            'eduksx.access_state.ident_url' => 'https://ident.example',
            'eduksx.access_state.token' => 'beispiel',
            'eduksx.service_accounts.scopes' => ['demo:terms.read' => 'Lesen', 'demo:terms.write' => 'Bearbeiten'],
            'eduksx.service_accounts.legacy_scopes' => ['read-org' => ['demo:terms.read']],
        ]);
        $this->state();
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
        IdentServiceTokens::organizationsUsing(null);
        parent::tearDown();
    }

    /**
     * Sperrstand von Ident zum jetzigen Zeitpunkt.
     *
     * @param  list<array{string, string, string}>  $entries  [Art, Wirkung, ID]
     */
    private function state(int $version = 1, array $entries = [], ?string $organization = null): void
    {
        $at = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z');
        $context = $organization === AccessState::PLATFORM ? ['context' => 'platform'] : ['organization_id' => $organization ?? $this->ident->organization];
        $this->assertTrue(AccessState::applyState($context + [
            'module' => 'demo', 'security_version' => $version, 'configuration_version' => '1',
            'generated_at' => $at, 'complete' => true, 'released' => ['roles' => (object) []],
            'entries' => array_map(fn (array $e): array => ['kind' => $e[0], 'effect' => $e[1], 'id' => $e[2], 'security_version' => $version, 'effective_at' => $at], $entries),
        ]));
    }

    /** @return list<array{string, array<mixed>|null, string}> */
    private static function log(): array
    {
        return array_values(ServiceAccountAudit::query()->orderBy('id')->get()->map(fn (ServiceAccountAudit $row): array => [$row->action, $row->details, $row->result])->all());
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
        $this->assertSame('service.used', $rows[0]->action);
        $this->assertSame(['service' => 'fake-service-0001', 'organization' => $this->ident->organization], $rows[0]->details);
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
            'mit Rollen (DT1)' => [['eduksx_roles' => ['organization_id' => '0193a1b2-0000-7000-8000-00000000b001', 'version' => '1', 'actor' => 'service', 'modules' => ['demo' => [['role' => 'reader']]]]]],
            'ohne modules' => [['eduksx_roles' => ['organization_id' => '0193a1b2-0000-7000-8000-00000000b001', 'version' => '1', 'actor' => 'service']]],
            'zwei Kontexte, beide Dienst (DT1)' => [['eduksx_platform' => ['version' => '1', 'actor' => 'service', 'modules' => []]]],
            'ohne Liste der Organisation' => [['eduksx_orgs' => null]],
            'zwei Organisationen' => [['eduksx_orgs' => [['id' => '0193a1b2-0000-7000-8000-00000000b001'], ['id' => '0193a1b2-0000-7000-8000-00000000b002']]]],
            'andere Organisation in der Liste' => [['eduksx_orgs' => [['id' => '0193a1b2-0000-7000-8000-00000000b002']]]],
            'Plattform mit Organisation' => [['eduksx_roles' => null, 'eduksx_platform' => ['version' => '1', 'actor' => 'service', 'modules' => []]]],
            'mit Name' => [['name' => 'Dienst Beispiel']],
            'mit E-Mail-Adresse' => [['email' => 'dienst@example.test']],
            'mit Sprache' => [['locale' => 'de']],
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

    /** #445: Ein Token gilt nur für eine Organisation dieser Instanz; die Antwort nennt keine Einzelheiten. */
    public function test_nur_organisationen_dieser_instanz(): void
    {
        $token = $this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read']);
        config(['eduksx.service_accounts.ident.organizations' => ['0193a1b2-0000-7000-8000-0000000000ff']]);
        $answer = $this->request($token)->assertUnauthorized();
        $this->assertStringNotContainsString($this->ident->organization, (string) $answer->getContent());
        $this->assertSame([['ident_token.rejected', ['service' => 'fake-service-0001', 'organization' => $this->ident->organization, 'reason' => 'service_organization'], 'denied']], self::log());

        config(['eduksx.service_accounts.ident.organizations' => null]);
        $this->request($token)->assertUnauthorized();
        IdentServiceTokens::organizationsUsing(fn (string $id): bool => $id === $this->ident->organization);
        $this->request($token)->assertOk();
        // das Modul geht der Einstellung vor
        config(['eduksx.service_accounts.ident.organizations' => [$this->ident->organization]]);
        IdentServiceTokens::organizationsUsing(fn (): bool => false);
        $this->request($token)->assertUnauthorized();
    }

    /** #445: Tokens des Plattformkontexts gelten nur mit eigener Einstellung und mit dem Sperrstand der Plattform. */
    public function test_plattformkontext_ist_eigens_einzuschalten(): void
    {
        $token = $this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read'], ['eduksx_roles' => null, 'eduksx_orgs' => null, 'eduksx_platform' => ['version' => '1', 'actor' => 'service', 'modules' => (object) []]]);
        $this->request($token)->assertUnauthorized();
        config(['eduksx.service_accounts.ident.platform' => true]);
        $this->request($token)->assertStatus(503);
        config(['eduksx.access.mode' => 'platform']);
        $this->state(organization: AccessState::PLATFORM);
        $this->request($token)->assertOk()->assertJson(['organization' => null]);
        $this->state(2, [['account', 'locked', 'fake-service-0001']], AccessState::PLATFORM);
        $this->request($token)->assertUnauthorized();
    }

    /** #454: Eine Sperre in Ident gilt sofort, auch für ein noch gültiges Token. */
    public function test_gesperrter_dienst_hat_sofort_keinen_zugang(): void
    {
        $token = $this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read']);
        $this->request($token)->assertOk();
        AccessState::applyEvent(['organization_id' => $this->ident->organization, 'module' => 'demo', 'security_version' => 2, 'changes' => [['kind' => 'account', 'effect' => 'locked', 'id' => 'fake-service-0001']]]);
        $this->request($token)->assertUnauthorized();
        $this->assertSame('service_blocked', self::log()[1][1]['reason'] ?? null);
        AccessState::applyEvent(['organization_id' => $this->ident->organization, 'module' => 'demo', 'security_version' => 3, 'changes' => [['kind' => 'account', 'effect' => 'unlocked', 'id' => 'fake-service-0001']]]);
        $this->request($token)->assertOk();
        // die Sperre des ganzen Moduls ebenso
        $this->state(4, [['module', 'locked', 'demo']]);
        $this->request($token)->assertUnauthorized();
    }

    /** #454: Ohne aktuellen Sperrstand kein Zugang; das Token kann gültig sein, darum 503. */
    public function test_ohne_aktuellen_sperrstand_kein_zugang(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(3));
        $token = $this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read']);
        $this->request($token)->assertStatus(503)->assertHeader('Retry-After', '60');
        $this->assertSame('state_stale', self::log()[0][1]['reason'] ?? null);
        $this->state(2);
        $this->request($token)->assertOk();
        // eine bekannte Sperre bleibt auch bei veraltetem Stand eine Sperre
        $this->state(3, [['account', 'locked', 'fake-service-0001']]);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(3));
        $this->request($this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read']))->assertUnauthorized();
        config(['eduksx.access_state.enabled' => false]);
        $this->request($this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read']))->assertStatus(503);
    }

    /** Eine zulässige, noch unbekannte Organisation kommt mit dem ersten Aufruf in den Abgleich (R38). */
    public function test_unbekannte_organisation_kommt_in_den_abgleich(): void
    {
        $other = '0193a1b2-0000-7000-8000-00000000b0b0';
        IdentServiceTokens::organizationsUsing(fn (string $id): bool => $id === $other);
        $claims = ['eduksx_orgs' => [['id' => $other]], 'eduksx_roles' => ['organization_id' => $other, 'version' => '1', 'actor' => 'service', 'modules' => (object) []]];
        $this->request($this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read'], $claims))->assertStatus(503);
        $this->assertContains($other, AccessState::organizations(AccessState::IDENT));
        $this->state(organization: $other);
        $this->request($this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read'], $claims))->assertOk();
    }

    /** #446: Fachrechte einzeln, technische Rechte zusammengefasst; bei Tokens von Ident und Servicekonten gleich. */
    public function test_zugriffe_mit_fachrecht_stehen_einzeln_im_protokoll(): void
    {
        config(['eduksx.service_accounts.technical_scopes' => ['demo:terms.write']]);
        Route::middleware('eduksx.service-token:demo:terms.write')->get('/api/v1/technisch', fn () => []);
        $token = $this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read', 'demo:terms.write']);
        foreach (['/api/v1/lesen', '/api/v1/lesen', '/api/v1/technisch', '/api/v1/technisch'] as $path) {
            $this->request($token, $path)->assertOk();
        }
        $who = ['service' => 'fake-service-0001', 'organization' => $this->ident->organization];
        $access = ['service.access', $who + ['scopes' => ['demo:terms.read']], 'ok'];
        $this->assertSame([$access, $access, ['service.used', $who, 'ok']], self::log());

        DB::table('service_account_audit')->delete();
        $organization = '0193a1b2-0000-7000-8000-00000000b001';
        $accounts = app(ServiceAccounts::class);
        config(['eduksx.service_accounts.scope_abilities' => ['demo:terms.read' => 'terms.read', 'demo:terms.write' => 'terms.read']]);
        Gate::define('terms.read', fn (): bool => true);
        $person = new Account;
        $person->id = '0193a1b2-0000-7000-8000-00000000a001';
        $account = $accounts->create($person, 'Beispiel', 'Test', ['demo:terms.read', 'demo:terms.write'], $organization);
        ['plain' => $plain] = $accounts->createToken($person, $account, 'a', 30);
        DB::table('service_account_audit')->delete();
        foreach (['/api/v1/lesen', '/api/v1/lesen', '/api/v1/technisch', '/api/v1/technisch', '/api/v1/offen'] as $path) {
            $this->request($plain, $path)->assertOk();
        }
        $access = ['service.access', ['organization' => $organization, 'scopes' => ['demo:terms.read']], 'ok'];
        $this->assertSame([$access, $access, ['service.used', ['organization' => $organization], 'ok'], $access], self::log());
        $this->assertSame((string) $account->getKey(), ServiceAccountAudit::query()->firstOrFail()->service_account_id);
    }

    /** #446: Das Manifest bestimmt, was technisch ist; die Liste des Moduls macht aus einem Fachrecht kein technisches. */
    public function test_technisch_ist_was_das_manifest_so_nennt(): void
    {
        $ability = fn (string $category, array $more = []): array => ['scope_action' => 'read', 'category' => $category] + $more;
        config([
            'eduksx.access.schema' => 2,
            'eduksx.access.abilities' => ['terms.view' => $ability('functional'), 'sync.view' => $ability('technical'), 'keys.view' => $ability('technical', ['audit' => true])],
            'eduksx.service_accounts.technical_scopes' => ['demo:terms.read', 'demo:frei.read'],
        ]);
        $this->assertFalse(ServiceAccessLog::isTechnical('demo:terms.read'));
        $this->assertTrue(ServiceAccessLog::isTechnical('demo:sync.read'));
        $this->assertFalse(ServiceAccessLog::isTechnical('demo:keys.read'));
        $this->assertTrue(ServiceAccessLog::isTechnical('demo:frei.read'));
        $this->assertFalse(ServiceAccessLog::isTechnical('demo:unbekannt.read'));
        config(['eduksx.service_accounts.scope_abilities' => ['demo:sync.read' => ['sync.view', 'terms.view'], 'demo:frei.read' => ['sync.view', 'fehlt.view']]]);
        $this->assertFalse(ServiceAccessLog::isTechnical('demo:sync.read'));
        $this->assertFalse(ServiceAccessLog::isTechnical('demo:frei.read'));
    }

    /** Ein Recht der anlegenden Person (`scope_abilities`) macht aus einem Fachrecht kein technisches. */
    public function test_scope_abilities_verdecken_kein_fachrecht(): void
    {
        config([
            'eduksx.access.schema' => 2,
            'eduksx.access.abilities' => ['terms.view' => ['scope_action' => 'read', 'category' => 'functional'], 'sync.manage' => ['scope_action' => 'admin', 'category' => 'technical']],
            'eduksx.service_accounts.scope_abilities' => ['demo:terms.read' => 'sync.manage'],
        ]);
        $this->assertFalse(ServiceAccessLog::isTechnical('demo:terms.read'));
        $this->assertTrue(ServiceAccessLog::isTechnical('demo:sync.admin'));
    }

    /** Besonders schützenswerte Rechte tragen eine eigene Art, auch ohne Manifest nach Schema 2 (E81). */
    public function test_besonders_schuetzenswerte_zugriffe_sind_gekennzeichnet(): void
    {
        config(['eduksx.service_accounts.technical_scopes' => [], 'eduksx.access.abilities' => ['terms.view' => ['scope_action' => 'read', 'sensitive' => true]]]);
        $this->request($this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read']))->assertStatus(500);   // ohne Angabe der Datensätze keine Daten (#558)
        $this->assertSame(['service.access_sensitive'], array_column(self::log(), 0));
    }

    /** Middleware an Gruppe und Route: derselbe Scope steht je Anfrage nur einmal. */
    public function test_doppelte_middleware_ergibt_einen_eintrag(): void
    {
        config(['eduksx.service_accounts.technical_scopes' => []]);
        Route::middleware(['eduksx.service-token', 'eduksx.service-token:demo:terms.read'])->get('/api/v1/doppelt', fn () => []);
        $this->request($this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read']), '/api/v1/doppelt')->assertOk();
        $this->assertCount(1, self::log());
    }

    /** Lässt sich der Eintrag nicht schreiben, gibt es keinen Zugriff, auch nicht beim nächsten Aufruf. */
    public function test_ohne_protokoll_kein_zugriff(): void
    {
        $gestoert = true;   // ohne Fehler der Datenbank: PostgreSQL bricht sonst die Transaktion des Tests ab
        ServiceAccountAudit::creating(function () use (&$gestoert): void {
            throw_if($gestoert, new RuntimeException('Protokoll nicht erreichbar'));
        });
        $token = $this->ident->serviceToken(self::AUDIENCE, ['demo:terms.read']);
        $this->request($token)->assertStatus(500);
        $this->request($token)->assertStatus(500);
        $gestoert = false;
        $this->request($token)->assertOk();
        $this->assertCount(1, self::log());
    }

    public function test_zugriffe_enden_nach_ihrer_frist(): void
    {
        foreach (['service.access', 'service.used', 'ident_token.rejected', 'service.access_sensitive', 'token.used', 'service.created'] as $action) {
            ServiceAccountAudit::query()->create(['action' => $action, 'result' => 'ok']);
        }
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMonths(12)->subDay());
        $this->assertSame(0, ServiceAccessLog::prune());
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(2));
        $this->assertSame(4, ServiceAccessLog::prune());
        $this->assertSame(['service.access_sensitive', 'service.created'], array_column(self::log(), 0));
        // besonders schützenswert: fünf Jahre (E81), Verwaltung wie Rollenentscheide (DT7, #301)
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addYears(4));
        $this->assertSame(2, ServiceAccessLog::prune());
        $this->assertSame([], self::log());
    }

    /** Hinweise in `eduksx:anmeldung-pruefen` (#445, #454). */
    public function test_einrichtung_meldet_fehlende_angaben(): void
    {
        $this->assertNull(IdentServiceTokens::misconfiguration());
        config(['eduksx.access_state.enabled' => false]);
        $this->assertStringContainsString('Sperrstand', (string) IdentServiceTokens::misconfiguration());
        config(['eduksx.access_state.enabled' => true, 'eduksx.service_accounts.ident.platform' => true]);
        $this->assertStringContainsString('Plattform', (string) IdentServiceTokens::misconfiguration());
        config(['eduksx.service_accounts.ident.platform' => false, 'eduksx.service_accounts.ident.organizations' => 'keine-id']);
        $this->assertStringContainsString('ungültige ID', (string) IdentServiceTokens::misconfiguration());
        config(['eduksx.service_accounts.ident.organizations' => ' , ']);
        $this->assertStringContainsString('Zulässige Organisationen', (string) IdentServiceTokens::misconfiguration());
        IdentServiceTokens::organizationsUsing(fn (): bool => true);
        $this->assertNull(IdentServiceTokens::misconfiguration());
    }
}
