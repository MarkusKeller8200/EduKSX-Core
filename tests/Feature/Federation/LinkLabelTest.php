<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Testing\FakeIdent;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/** Bezeichnung des Ident-Kontos vor dem Verknüpfen (#455). Anbieter ist {@see FakeIdent}; alle Werte erfunden. */
final class LinkLabelTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'ident-konto@example.test';

    private FakeIdent $ident;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.federation.routes', true);
        $app['config']->set('eduksx.federation.ident_provider', 'ident');
        $app['config']->set('eduksx.federation.link_label', 'email');
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23T08:00:00Z'));
        $this->ident = FakeIdent::install(module: 'registry');
        $this->ident->sid = 'sitzung-0001';
        $this->ident->extraClaims = ['email' => self::EMAIL, 'email_verified' => true];
        Federation::accountsUsing(new TestAccounts([
            ['id' => '17', 'login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'],
        ]));
        Route::middleware('web')->get('/konto/verknuepfen', fn (Request $request) => Federation::startLink($request, 'ident'));
        Route::middleware('web')->get('/neu-anmelden', fn (Request $request) => Federation::start($request, 'ident', freshLogin: true));
        Route::middleware('web')->get('/neu-verknuepfen', fn (Request $request) => Federation::start($request, 'ident', freshLogin: true, linkLabel: true));
        Route::middleware('web')->get('/bezeichnung', fn (Request $request) => FederatedLogin::pendingLabel($request) ?? 'keine');
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        Federation::completeUsing(null);
        CarbonImmutable::setTestNow();
        putenv('EDUKSX_FEDERATION_IDENT_SECRET');
        parent::tearDown();
    }

    private function link(string $path = '/konto/verknuepfen'): void
    {
        if ($path === '/konto/verknuepfen') {
            $this->actingAs(new GenericUser(['id' => '17', 'remember_token' => null]));
        }
        $this->get($this->ident->authorize((string) $this->get($path)->assertRedirect()->headers->get('Location')))->assertRedirect('/anmelden/extern/verknuepfen');
    }

    private function scopes(): string
    {
        $last = end($this->ident->authorizations);

        return $last === false ? '' : ($last['scope'] ?? '');
    }

    public function test_seite_zeigt_das_konto_beim_anbieter(): void
    {
        $this->link();

        $this->assertStringContainsString(' email', $this->scopes());
        $this->get('/anmelden/extern/verknuepfen')->assertOk()->assertSee(self::EMAIL)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString(self::EMAIL, (string) json_encode(session()->all()));
    }

    public function test_ohne_einstellung_aendert_sich_nichts(): void
    {
        config(['eduksx.federation.link_label' => null]);
        $this->link();

        $this->assertStringNotContainsString('email', $this->scopes());
        $this->get('/bezeichnung')->assertSee('keine');
        $this->get('/anmelden/extern/verknuepfen')->assertOk()->assertDontSee(self::EMAIL);
    }

    public function test_nur_ein_verknuepfen_fordert_die_angabe_an(): void
    {
        $this->link('/neu-anmelden');
        $this->assertStringNotContainsString('email', $this->scopes());
        $this->get('/bezeichnung')->assertSee('keine');   // auch wenn der Anbieter sie ungefragt nennt

        $this->link('/neu-verknuepfen');
        $this->assertStringContainsString(' email', $this->scopes());
        $this->get('/bezeichnung')->assertSee(self::EMAIL);
    }

    public function test_nur_beim_anbieter_fuer_ident(): void
    {
        config(['eduksx.federation.ident_provider' => null]);
        $this->link();

        $this->assertStringNotContainsString('email', $this->scopes());
        $this->get('/bezeichnung')->assertSee('keine');
    }

    /** @param  array<string, mixed>  $claims */
    #[DataProvider('unbrauchbar')]
    public function test_ohne_bestaetigte_angabe_geht_der_ablauf_weiter(array $claims): void
    {
        $this->ident->extraClaims = $claims;
        $this->link();

        $this->get('/bezeichnung')->assertSee('keine');
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'])->assertRedirect();
        $this->assertSame('17', IdentityLinks::accountForSubject(FakeIdent::ISSUER, $this->ident->subject));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unbrauchbar(): array
    {
        return [
            'fehlt' => [[]],
            'nicht bestätigt' => [['email' => self::EMAIL, 'email_verified' => false]],
            'ohne Angabe zur Bestätigung' => [['email' => self::EMAIL]],
            'keine Adresse' => [['email' => 'Beispiel', 'email_verified' => true]],
            'Steuerzeichen' => [['email' => "a\u{202E}b@example.test", 'email_verified' => true]],
            'zu lang' => [['email' => str_repeat('a', 250).'@example.test', 'email_verified' => true]],
        ];
    }

    public function test_angabe_ist_nach_der_bestaetigung_weg(): void
    {
        $this->link();
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'])->assertRedirect();

        $this->assertNull(session(FederatedLogin::SESSION));
    }

    public function test_abbrechen_verknuepft_nichts(): void
    {
        $this->link();
        $this->post('/anmelden/extern/verknuepfen/abbrechen')->assertRedirect('/')->assertSessionHas('status');   // angemeldet: zurück ins Modul

        $this->assertNull(session(FederatedLogin::SESSION));
        $this->assertNull(IdentityLinks::accountForSubject(FakeIdent::ISSUER, $this->ident->subject));
        $this->get('/anmelden/extern/verknuepfen')->assertRedirect('/anmelden');
    }

    public function test_nach_dem_abbrechen_beginnt_die_anmeldung_neu(): void
    {
        $this->link('/neu-verknuepfen');
        $this->post('/anmelden/extern/verknuepfen/abbrechen')->assertRedirect('/anmelden');
        $this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location'));

        $last = end($this->ident->authorizations);
        $this->assertSame('login', $last['prompt'] ?? null);   // sonst gälte beim Anbieter wieder das falsche Konto
        $this->assertStringNotContainsString('email', $this->scopes());
    }

    public function test_bezeichnung_verlangt_immer_eine_neue_anmeldung(): void
    {
        Route::middleware('web')->get('/nur-bezeichnung', fn (Request $request) => Federation::start($request, 'ident', linkLabel: true));
        $this->link('/nur-bezeichnung');

        $this->assertSame('login', $this->ident->authorizations[0]['prompt'] ?? null);
    }

    public function test_andere_person_in_der_sitzung_sieht_die_adresse_nicht(): void
    {
        $this->link();
        $this->actingAs(new GenericUser(['id' => '18', 'remember_token' => null]));

        $this->get('/bezeichnung')->assertSee('keine');
        $this->get('/anmelden/extern/verknuepfen')->assertRedirect()->assertDontSee(self::EMAIL);
        $this->assertNull(session(FederatedLogin::SESSION));
    }

    public function test_bezeichnung_bleibt_nach_falschem_passwort(): void
    {
        $this->link();
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'falsch'])->assertRedirect('/anmelden/extern/verknuepfen');

        $this->get('/anmelden/extern/verknuepfen')->assertOk()->assertSee(self::EMAIL)->assertSee('aria-describedby="link-label login-error"', false);
    }

    public function test_angabe_ist_nach_ablauf_und_abmelden_weg(): void
    {
        $this->link();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(FederatedLogin::TTL + 1));
        $this->get('/bezeichnung')->assertSee('keine');
        $this->assertNull(session(FederatedLogin::SESSION));

        $this->link();
        $this->post('/anmelden/extern/abmelden');
        $this->get('/bezeichnung')->assertSee('keine');
    }

    public function test_id_token_mit_der_adresse_wird_nicht_aufbewahrt(): void
    {
        $this->link();
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'])->assertRedirect();
        $this->app['auth']->forgetGuards();
        $this->loginOverGuard();

        // schon verknüpft: das Token zum Verknüpfen meldet an und nennt die Adresse
        $this->get($this->ident->authorize((string) $this->get('/neu-verknuepfen')->headers->get('Location')))->assertRedirect('/start/17');
        $this->assertNull($this->heldIdToken());
        $this->post('/anmelden/extern/abmelden')->assertOk();   // Seite mit Hinweis
        $this->assertSame([], $this->ident->endedSessions);
    }

    public function test_id_token_mit_angaben_zur_person_wird_nie_aufbewahrt(): void
    {
        $this->loginOverGuard();
        $extra = $this->ident->extraClaims;
        $this->ident->extraClaims = [];
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject), '17');
        config(['eduksx.federation.link_label' => null]);
        $this->get($this->ident->authorize((string) $this->get('/neu-anmelden')->headers->get('Location')))->assertRedirect('/start/17');
        $this->assertNotNull($this->heldIdToken());

        $this->ident->extraClaims = $extra;
        config(['eduksx.federation.link_label' => 'email', 'eduksx.federation.profile_claims' => ['email'], 'eduksx.federation.providers.ident.scopes' => ['openid', 'email', 'offline_access']]);
        $this->app['auth']->forgetGuards();
        $this->get($this->ident->authorize((string) $this->get('/neu-anmelden')->headers->get('Location')))->assertRedirect('/start/17');
        $this->assertNull($this->heldIdToken(), 'FA8: auch bei jeder Anmeldung angefordert nie');
    }

    /** Kontomodell, das über den Guard anmeldet; nur dann hält der Core einen Claim-Zustand. */
    private function loginOverGuard(): void
    {
        Federation::accountsUsing(new class([['id' => '17', 'login' => 'lehrperson@example.test', 'remember_token' => null]]) extends TestAccounts
        {
            public function login(Request $request, Authenticatable $account, Identity $identity): Response
            {
                Auth::guard()->setUser($account);

                return parent::login($request, $account, $identity);
            }
        });
    }

    /** Aufbewahrtes ID-Token der Sitzung, entschlüsselt; prüft zugleich, dass der Zustand die Adresse nicht nennt. */
    private function heldIdToken(): ?string
    {
        $state = (new \ReflectionMethod(IdentClaims::class, 'load'))->invoke(null, (string) session(IdentClaims::SESSION));
        $this->assertIsArray($state);
        $this->assertStringNotContainsString(self::EMAIL, (string) json_encode($state));

        return $state['id_token'] ?? null;
    }

    public function test_eigener_abschluss_erhaelt_die_angabe_im_speicher(): void
    {
        $seen = null;
        Federation::completeUsing(function (Request $request) use (&$seen) {
            $seen = $request->attributes->get(Federation::LINK_LABEL);

            return redirect('/fertig');
        });
        $this->get($this->ident->authorize((string) $this->get('/neu-verknuepfen')->headers->get('Location')))->assertRedirect('/fertig');

        $this->assertSame(self::EMAIL, $seen);
        $this->assertStringNotContainsString(self::EMAIL, (string) json_encode(session()->all()));
    }

    public function test_pruefbefehl_meldet_eine_ungueltige_einstellung(): void
    {
        config(['eduksx.federation.link_label' => 'name']);
        $this->link();   // hält das Verknüpfen nicht auf
        $this->get('/bezeichnung')->assertSee('keine');

        $this->artisan('eduksx:anmeldung-pruefen', ['anbieter' => 'ident'])->expectsOutputToContain('link_label')->assertFailed();
    }
}
