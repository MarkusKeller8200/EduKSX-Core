<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Federation\EndsFederatedSessions;
use EduKSX\Core\Federation\FederatedSessions;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\LogoutToken;
use EduKSX\Core\Testing\FakeIdent;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** Abmeldung vom Anbieter (OIDC Back-Channel Logout 1.0, #415). Anbieter ist {@see FakeIdent}; alle Werte erfunden. */
final class BackChannelLogoutTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/anmelden/extern/ident/abmeldung';

    private FakeIdent $ident;

    private BackChannelAccounts $accounts;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.federation.routes', true);
        $app['config']->set('eduksx.federation.backchannel_logout', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T15:00:00Z'));
        $this->ident = FakeIdent::install(module: 'registry');
        $this->accounts = new BackChannelAccounts([
            ['id' => '17', 'login' => 'lehrperson@example.test', 'remember_token' => null],
            ['id' => '18', 'login' => 'andere@example.test', 'remember_token' => null],
        ]);
        Federation::accountsUsing($this->accounts);
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject), '17');
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, 'fake-sub-0002'), '18');
        Route::middleware('web')->get('/seite', fn () => 'ok');
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        putenv('EDUKSX_FEDERATION_IDENT_SECRET');
        parent::tearDown();
    }

    private function login(): void
    {
        $location = (string) $this->get('/anmelden/extern/ident')->headers->get('Location');
        $this->get($this->ident->authorize($location))->assertRedirect('/start');
        $this->get('/seite')->assertOk();
    }

    /** Eingang der Meldung: ohne Sitzung der Person. */
    private function logout(string $token): TestResponse
    {
        return $this->post(self::URL, ['logout_token' => $token]);
    }

    private function later(int $seconds = 5): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds($seconds));
    }

    public function test_meldung_beendet_die_sitzung_bei_der_naechsten_anfrage(): void
    {
        $this->login();
        $handle = session(IdentClaims::SESSION);
        $this->assertNotNull($handle);
        $this->later();

        $this->logout($this->ident->logoutToken())->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $this->get('/seite')->assertRedirect('/anmelden');
        $this->assertNull(Auth::user());
        $this->assertNull(session(IdentClaims::SESSION));
        $this->assertNull(session(FederatedSessions::SESSION));
        $this->assertSame(['17'], $this->accounts->endedOne);
        $this->assertSame([], $this->accounts->endedAll);
        $this->assertCount(1, $this->ident->revoked, 'Refresh-Token der Sitzung widerrufen');
        $this->get('/seite')->assertOk();   // danach eine gewöhnliche Sitzung ohne Anmeldung
    }

    public function test_antwort_fuer_json_ist_401(): void
    {
        $this->login();
        $this->logout($this->ident->logoutToken())->assertOk();

        $this->getJson('/seite')->assertUnauthorized();
    }

    public function test_meldung_mit_sid_beendet_nur_diese_sitzung(): void
    {
        $this->login();
        $this->later();
        $this->logout($this->ident->logoutToken(['sid' => 'fake-sid-anderes-geraet']))->assertOk();

        $this->get('/seite')->assertOk();
        $this->assertNotNull(session(FederatedSessions::SESSION));
    }

    public function test_meldung_nur_mit_sid_genuegt(): void
    {
        $this->login();
        $this->logout($this->ident->logoutToken(['sub' => null]))->assertOk();

        $this->get('/seite')->assertRedirect('/anmelden');
    }

    public function test_meldung_ohne_sid_beendet_alle_frueheren_sitzungen(): void
    {
        $this->login();
        $this->later();
        $this->logout($this->ident->logoutToken(['sid' => null]))->assertOk();
        $this->assertSame(['17'], $this->accounts->endedAll);

        $this->get('/seite')->assertRedirect('/anmelden');

        $this->later();
        $this->login();   // neue Anmeldung gilt wieder
        $this->get('/seite')->assertOk();
    }

    public function test_sitzung_ohne_bekannte_sid_endet_mit(): void
    {
        $this->ident->sid = null;
        $this->login();
        $this->later();
        $this->logout($this->ident->logoutToken(['sid' => 'fake-sid-0009']))->assertOk();

        $this->get('/seite')->assertRedirect('/anmelden');
    }

    public function test_abmeldung_einer_anderen_person_wirkt_nicht(): void
    {
        $this->login();
        $this->later();
        $this->logout($this->ident->logoutToken(['sub' => 'fake-sub-0002', 'sid' => null]))->assertOk();

        $this->get('/seite')->assertOk();
    }

    public function test_abmeldung_wirkt_auch_ohne_verknuepfung_und_nach_einer_pause(): void
    {
        $this->login();
        IdentityLinks::forgetAccount('17');
        $this->logout($this->ident->logoutToken())->assertOk();
        $this->assertSame([], $this->accounts->endedAll);
        $this->later(3600);
        FederatedSessions::prune();

        $this->get('/seite')->assertRedirect('/anmelden');
    }

    public function test_neue_anmeldung_mit_derselben_sid_gilt(): void
    {
        $this->login();
        $this->logout($this->ident->logoutToken())->assertOk();
        $this->get('/seite')->assertRedirect('/anmelden');

        $this->later();
        $this->login();
        $this->get('/seite')->assertOk();
    }

    public function test_abmeldung_waehrend_der_bestaetigung_beendet_sie(): void
    {
        foreach ([[], ['sid' => null], ['sub' => null]] as $claims) {
            $this->ident->subject = 'fake-sub-neu';
            $this->ident->sid = 'fake-sid-'.count($claims).implode(',', array_keys($claims));
            $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/anmelden/extern/verknuepfen');
            $this->get('/anmelden/extern/verknuepfen')->assertOk();
            $this->logout($this->ident->logoutToken($claims))->assertOk();

            $this->get('/anmelden/extern/verknuepfen')->assertRedirect('/anmelden');
            $this->later(5);
        }
    }

    public function test_abmeldung_ueberholt_eine_laufende_anmeldung(): void
    {
        $location = (string) $this->get('/anmelden/extern/ident')->headers->get('Location');
        $callback = $this->ident->authorize($location);
        $token = $this->ident->logoutToken(['sid' => null]);
        $this->accounts->beforeLogin = function () use ($token): void {
            $this->later(3);   // Anmeldung im Modul endet erst nach der Meldung
            FederatedSessions::receive(Federation::provider('ident'), LogoutToken::verify(Federation::provider('ident'), $token));
        };
        $this->get($callback)->assertRedirect('/start');

        $this->get('/seite')->assertRedirect('/anmelden');
    }

    public function test_sitzung_ohne_kennzeichen_gilt_als_beendet(): void
    {
        $this->login();
        session()->forget(FederatedSessions::SESSION);
        session()->save();

        $this->get('/seite')->assertRedirect('/anmelden');
    }

    public function test_dasselbe_token_wirkt_nur_einmal(): void
    {
        $token = $this->ident->logoutToken();
        $this->logout($token)->assertOk();
        $this->logout($token)->assertStatus(400)->assertExactJson(['error' => 'invalid_request']);
    }

    /** @return array<string, array{array<string, mixed>, 1?: string}> */
    public static function ungueltig(): array
    {
        return [
            'fremder Aussteller' => [['iss' => 'https://anderer.example.test']],
            'fremder Empfänger' => [['aud' => 'anderer-client']],
            'ohne Ereignis' => [['events' => null]],
            'anderes Ereignis' => [['events' => ['http://example.test/anderes' => []]]],
            'mit nonce' => [['nonce' => 'n-1']],
            'ohne jti' => [['jti' => null]],
            'ohne iat' => [['iat' => null]],
            'ohne exp' => [['exp' => null]],
            'ohne sub und sid' => [['sub' => null, 'sid' => null]],
            'sid ungültig' => [['sid' => 17]],
            'abgelaufen' => [['exp' => 1]],
            'in der Zukunft' => [['iat' => 4102444800]],
            'zu lange gültig' => [['exp' => 1797606000 + 7201]],
            'falsche Art' => [[], 'at+jwt'],
        ];
    }

    /** @param  array<string, mixed>  $claims */
    #[DataProvider('ungueltig')]
    public function test_ungueltige_tokens_werden_abgewiesen(array $claims, string $type = 'logout+jwt'): void
    {
        $this->login();
        $this->logout($this->ident->logoutToken($claims, $type))->assertStatus(400)->assertHeader('Cache-Control', 'no-store, private');

        $this->get('/seite')->assertOk();
        $this->assertSame(0, DB::table(FederatedSessions::TABLE)->count());
    }

    public function test_id_token_und_verfaelschtes_token_werden_abgewiesen(): void
    {
        $this->logout(FakeIdent::sign($this->ident->claims('n-1')))->assertStatus(400);
        $this->logout(FakeIdent::sign($this->ident->claims()))->assertStatus(400);
        $parts = explode('.', $this->ident->logoutToken());
        $parts[2] = strrev($parts[2]);
        $this->logout(implode('.', $parts))->assertStatus(400);
        $this->logout('')->assertStatus(400);
        $this->post(self::URL)->assertStatus(400);
        $this->post('/anmelden/extern/unbekannt/abmeldung')->assertNotFound();
        $this->assertSame(0, DB::table(FederatedSessions::TABLE)->count());
    }

    public function test_gescheiterte_abmeldung_laesst_sich_wiederholen(): void
    {
        $this->accounts->fail = true;
        $token = $this->ident->logoutToken(['sid' => null]);
        $this->logout($token)->assertStatus(400);
        $this->assertSame(0, DB::table(FederatedSessions::TABLE)->count());

        $this->accounts->fail = false;
        $this->logout($token)->assertOk();
    }

    public function test_nur_fehlversuche_werden_gebremst(): void
    {
        for ($i = 0; $i < 40; $i++) {
            $this->logout($this->ident->logoutToken())->assertOk();
        }
        for ($i = 0; $i < 30; $i++) {
            $this->logout('kein-token')->assertStatus(400);
        }
        $this->logout('kein-token')->assertStatus(429)->assertHeader('Retry-After');
        $this->logout($this->ident->logoutToken())->assertOk();   // eine echte Abmeldung kommt trotzdem an
    }

    public function test_tabelle_und_sitzung_ohne_werte_des_anbieters(): void
    {
        $this->login();
        $session = (string) json_encode(session()->all());
        $this->logout($this->ident->logoutToken(['jti' => 'fake-jti-klar']))->assertOk();
        $table = (string) json_encode(DB::table(FederatedSessions::TABLE)->get());
        foreach ([$this->ident->subject, 'fake-sid-0001', 'fake-jti-klar'] as $value) {
            $this->assertStringNotContainsString($value, $session);
            $this->assertStringNotContainsString($value, $table);
        }
        $columns = Schema::getColumnListing(FederatedSessions::TABLE);
        sort($columns);
        $this->assertSame(['expires_at', 'id', 'key_hash', 'kind', 'logged_out_at'], $columns);
        $this->assertEqualsCanonicalizing($columns, array_keys(DataClasses::CORE[FederatedSessions::TABLE]));
    }

    public function test_abgelaufene_marken_verschwinden_und_die_sitzung_ueberlebt_ihre_marke_nicht(): void
    {
        $this->login();
        $this->logout($this->ident->logoutToken(['sub' => 'fake-sub-0002', 'sid' => null]))->assertOk();
        $this->assertSame(2, DB::table(FederatedSessions::TABLE)->count());

        $this->later(FederatedSessions::MAX_SESSION_SECONDS + 1);
        $this->get('/seite')->assertRedirect('/anmelden');
        $this->logout($this->ident->logoutToken(['sub' => 'fake-sub-unbekannt']))->assertOk();
        $this->assertSame(3, DB::table(FederatedSessions::TABLE)->count());
    }

    public function test_bestaetigung_beim_anbieter_ergaenzt_die_neue_sid(): void
    {
        $this->login();
        $request = Request::create('/');
        $request->setLaravelSession(session()->driver());
        FederatedSessions::extend($request, new Identity('ident', FakeIdent::ISSUER, $this->ident->subject, sid: 'fake-sid-neu'));
        $this->logout($this->ident->logoutToken(['sid' => 'fake-sid-neu', 'sub' => null]))->assertOk();

        $this->assertTrue(FederatedSessions::ended($request));
    }

    public function test_sitzung_ohne_anbieter_ist_nicht_betroffen(): void
    {
        $this->actingAs(new GenericUser(['id' => '17', 'remember_token' => null]));
        $this->logout($this->ident->logoutToken(['sid' => null]))->assertOk();

        $this->get('/seite')->assertOk();
    }

    public function test_ausgeschaltet_gibt_es_weder_kennzeichen_noch_pruefung(): void
    {
        config(['eduksx.federation.backchannel_logout' => false]);
        $this->login();

        $this->assertNull(session(FederatedSessions::SESSION));
        $this->get('/seite')->assertOk();
    }
}

/** Konten im Speicher mit eigenen Spuren ausserhalb der Sitzung. */
final class BackChannelAccounts extends TestAccounts implements EndsFederatedSessions
{
    /** @var list<string> */
    public array $endedOne = [];

    /** @var list<string> */
    public array $endedAll = [];

    public bool $fail = false;

    public ?\Closure $beforeLogin = null;

    public function endingSession(Request $request, Authenticatable $account): void
    {
        $this->endedOne[] = (string) $account->getAuthIdentifier();
    }

    public function endingAllSessions(string $accountId): void
    {
        if ($this->fail) {
            throw new RuntimeException('Speicher nicht da');
        }
        $this->endedAll[] = $accountId;
    }

    public function login(Request $request, Authenticatable $account, Identity $identity): Response
    {
        if ($this->beforeLogin !== null) {
            ($this->beforeLogin)();
        }
        Auth::setUser($account);

        return redirect('/start');
    }
}
