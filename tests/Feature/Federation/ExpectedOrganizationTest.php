<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Testing\FakeIdent;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/** Erwartete Organisation bei der Anmeldung über Ident (#439). Alle Werte erfunden. */
final class ExpectedOrganizationTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const OTHER_ORG = '0193a1b2-0000-7000-8000-00000000a002';

    private const ACCOUNT = '0f1e2d3c-0000-4000-8000-000000000017';

    private FakeIdent $ident;

    private TestAccounts $accounts;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/settings');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.ident_url', 'https://ident.example');
        $app['config']->set('eduksx.federation.routes', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-22T15:00:00Z'));
        AccessAudit::using(function (array $entry): void {});
        $this->ident = FakeIdent::install(module: 'registry');
        $this->ident->mfa = true;
        $this->ident->memberships = [self::ORG, self::OTHER_ORG];
        self::states();
        $this->accounts = new class([['id' => self::ACCOUNT, 'login' => 'lehrperson@example.test', 'password' => 'Passwort-0001', 'remember_token' => null]]) extends TestAccounts
        {
            public function login(Request $request, Authenticatable $account, Identity $identity): Response
            {
                Auth::login($account);

                return parent::login($request, $account, $identity);
            }
        };
        Federation::accountsUsing($this->accounts);
        Route::middleware('web')->post('/wahl', fn (Request $request) => Federation::start($request, 'ident', organizationId: (string) $request->input('organization')));
        Route::middleware('web')->get('/verbinden', fn (Request $request) => Federation::startLink($request, 'ident'));
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        Federation::accountsUsing(null);
        Federation::organizationUsing(null);
        CarbonImmutable::setTestNow();
        putenv('EDUKSX_FEDERATION_IDENT_SECRET');
        parent::tearDown();
    }

    private static function states(): void
    {
        foreach ([self::ORG, self::OTHER_ORG] as $organization) {
            AccessState::applyState([
                'organization_id' => $organization, 'module' => 'registry', 'security_version' => 1, 'configuration_version' => 'v1',
                'generated_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'), 'complete' => true, 'entries' => [],
            ]);
        }
    }

    private function link(): void
    {
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject), self::ACCOUNT);
    }

    /** @return TestResponse<Response> */
    private function login(string $path = '/anmelden/extern/ident'): TestResponse
    {
        return $this->get($this->ident->authorize((string) $this->get($path)->headers->get('Location')));
    }

    private function assertRefused(string $reason = 'organization_mismatch'): void
    {
        $this->assertGuest();
        $row = DB::table('security_events')->where('action', 'login.failed')->orderByDesc('id')->first();
        $this->assertSame($reason, json_decode((string) $row?->details, true)['reason'] ?? null);
        // abgewiesene Anmeldung: nie eine Organisation, auch nicht die abweichende (AI2, OA8)
        $this->assertNull($row?->organization_id);
    }

    private static function organization(): ?string
    {
        $request = Request::create('/');
        $request->setLaravelSession(app('session.store'));

        return IdentClaims::organization($request, 'ident');
    }

    public function test_gewaehlte_organisation_gilt_auch_nach_bestaetigung_und_erneuerung(): void
    {
        $this->link();
        $location = (string) $this->post('/wahl', ['organization' => strtoupper(self::OTHER_ORG)])->headers->get('Location');
        $this->assertStringNotContainsStringIgnoringCase(self::OTHER_ORG, (string) json_encode(session()->all()), 'nie als UUID in der Sitzung (Q7)');
        $this->get($this->ident->authorize($location))->assertRedirect('/start/'.self::ACCOUNT);
        $this->assertStringEndsWith(' urn:eduksx:org:'.self::OTHER_ORG, $this->ident->authorizations[0]['scope']);
        $this->assertSame(self::OTHER_ORG, self::organization());

        $this->login('/anmelden/extern/ident/bestaetigen');
        $this->assertStringEndsWith(' urn:eduksx:org:'.self::OTHER_ORG, $this->ident->authorizations[1]['scope']);
        $this->assertSame(self::OTHER_ORG, self::organization());
        $this->assertSame(1, DB::table('security_events')->where('action', 'step_up.succeeded')->count());

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(280));   // Token fast abgelaufen
        self::states();   // Abgleich aktuell, sonst wird nicht erneuert
        IdentClaims::resolve(tap(Request::create('/'), fn (Request $r) => $r->setLaravelSession(app('session.store'))));
        $this->assertSame(1, $this->ident->refreshes);
        $this->assertSame(self::OTHER_ORG, self::organization());
    }

    /** #459: genau ein Eintrag, mit Grund und Organisation; die Sitzung bleibt. */
    public function test_gescheiterte_bestaetigung_steht_einmal_im_protokoll(): void
    {
        $this->link();
        $location = (string) $this->post('/wahl', ['organization' => self::OTHER_ORG])->headers->get('Location');
        $this->get($this->ident->authorize($location))->assertRedirect('/start/'.self::ACCOUNT);
        $this->ident->mfa = false;
        $this->login('/anmelden/extern/ident/bestaetigen');

        $failed = DB::table('security_events')->where('action', 'step_up.failed')->get();
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('step_up_failed', (string) json_encode($failed[0]));
        $this->assertSame(self::OTHER_ORG, $failed[0]->organization_id);
        $this->assertSame(self::ACCOUNT, $failed[0]->actor_id);
        $this->assertSame(self::OTHER_ORG, self::organization());
    }

    public function test_fremde_oder_ungueltige_wahl_scheitert(): void
    {
        $this->link();
        $this->get($this->ident->authorize((string) $this->post('/wahl', ['organization' => '0193a1b2-0000-7000-8000-00000000a009'])->headers->get('Location')));
        $this->assertRefused();
        $this->assertCount(1, $this->ident->revoked, 'nicht gebrauchtes Token widerrufen');

        $this->expectException(FederationFailed::class);
        $this->withoutExceptionHandling()->post('/wahl', ['organization' => 'keine-uuid']);
    }

    public function test_feste_organisation_gilt_fuer_jede_anmeldung(): void
    {
        $this->link();
        Federation::organizationUsing(fn (): string => self::ORG);

        $this->login()->assertRedirect('/start/'.self::ACCOUNT);
        $this->assertSame(self::ORG, self::organization());

        $this->expectException(FederationFailed::class);   // eine Wahl kann die feste Organisation nicht umgehen
        $this->withoutExceptionHandling()->post('/wahl', ['organization' => self::OTHER_ORG]);
    }

    public function test_andere_organisation_legt_kein_konto_an_und_verknuepft_nicht(): void
    {
        Federation::organizationUsing(fn (): string => self::ORG);
        $this->ident->memberships = [self::OTHER_ORG];
        $this->login();
        $this->assertRefused();
        $this->get('/anmelden/extern/verknuepfen')->assertRedirect('/anmelden');

        // auch wenn der Anbieter die Anforderung übergeht
        $this->ident->memberships = null;
        $this->ident->organization = self::OTHER_ORG;
        $this->login();
        $this->assertRefused();
        $this->assertSame(0, DB::table('identity_links')->count());

        // bestehendes Konto ohne Organisation im Token
        $this->link();
        $this->ident->roles = null;
        $this->login();
        $this->assertRefused();
    }

    public function test_vorgabe_gilt_auch_fuer_eine_schon_begonnene_anmeldung(): void
    {
        $this->link();
        $this->ident->memberships = [self::OTHER_ORG];
        foreach (['organization_mismatch' => self::ORG, 'not_configured' => null] as $reason => $value) {
            Federation::organizationUsing(null);
            $url = $this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location'));
            Federation::organizationUsing(fn (): ?string => $value);
            $this->get($url);
            $this->assertRefused($reason);
        }
    }

    public function test_verknuepfen_aus_dem_konto_prueft_die_organisation(): void
    {
        Federation::organizationUsing(fn (): string => self::ORG);
        $this->ident->memberships = [self::OTHER_ORG];
        Auth::login($this->accounts->find(self::ACCOUNT) ?? $this->fail('Konto fehlt'));

        $this->login('/verbinden');
        $this->get('/anmelden/extern/verknuepfen')->assertRedirect('/anmelden');
        $this->assertSame(0, DB::table('identity_links')->count());
    }

    public function test_ohne_gueltige_vorgabe_ist_keine_anmeldung_moeglich(): void
    {
        $this->link();
        foreach ([null, '', 'schule-nord'] as $value) {
            Federation::organizationUsing(fn (): ?string => $value);
            $this->get('/anmelden/extern/ident')->assertRedirect('/anmelden');
            $this->assertRefused('not_configured');
        }
        $this->artisan('eduksx:anmeldung-pruefen', ['anbieter' => 'ident'])->expectsOutputToContain('organizationUsing()')->assertFailed();
    }
}
