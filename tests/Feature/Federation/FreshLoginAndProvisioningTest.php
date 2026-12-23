<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\ModuleAssignment;
use EduKSX\Core\Federation\ProvisionsWithProfile;
use EduKSX\Core\Testing\FakeIdent;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Neue Anmeldung beim Anbieter vor dem Verknüpfen (#419) und Konto anlegen mit Profilangaben, nur mit Zuweisung (#414).
 * Anbieter ist {@see FakeIdent}; alle Werte erfunden.
 */
final class FreshLoginAndProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private FakeIdent $ident;

    private ProvisioningAccounts $accounts;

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
        $app['config']->set('eduksx.federation.profile_claims', ['email', 'given_name']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T15:00:00Z'));
        $this->ident = FakeIdent::install(module: 'registry');
        config(['eduksx.federation.providers.ident.scopes' => ['openid', 'email', 'profile', 'offline_access']]);
        $this->ident->extraClaims = ['email' => 'neu@example.test', 'email_verified' => true, 'given_name' => 'Beispiel'];
        $this->accounts = new ProvisioningAccounts([
            ['id' => '17', 'login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'],
            ['id' => '18', 'login' => 'andere@example.test', 'password' => 'Passwort-0002'],
        ]);
        Federation::accountsUsing($this->accounts);
        config(['eduksx.federation.login_only' => true]);   // Token ohne Rolle, solange assigned() nichts zuweist
        Route::middleware('web')->get('/neu-anmelden', fn (Request $request) => Federation::start($request, 'ident', freshLogin: true));
        Route::middleware('web')->get('/konto/verknuepfen', fn (Request $request) => Federation::startLink($request, 'ident'));
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        putenv('EDUKSX_FEDERATION_IDENT_SECRET');
        parent::tearDown();
    }

    private function assigned(): void
    {
        config(['eduksx.federation.login_only' => false]);
        $this->ident->roles = ['registry' => [['role' => 'reader', 'scopes' => ['site' => 'site-nord'], 'inherited' => false, 'assignment' => 'a-1', 'source_role' => 'pedagogy.teacher']]];
    }

    private function callbackFrom(string $path): string
    {
        return $this->ident->authorize((string) $this->get($path)->assertRedirect()->headers->get('Location'));
    }

    public function test_neue_anmeldung_wird_verlangt_und_belegt(): void
    {
        $this->get($this->callbackFrom('/neu-anmelden'))->assertRedirect('/anmelden/extern/verknuepfen');

        $this->assertSame('login', $this->ident->authorizations[0]['prompt']);
        $this->assertSame('0', $this->ident->authorizations[0]['max_age']);
    }

    public function test_verknuepfen_aus_einer_angemeldeten_sitzung_legt_nie_ein_konto_an(): void
    {
        $this->assigned();
        $this->actingAs(new GenericUser(['id' => '17', 'remember_token' => null]));
        $this->get($this->callbackFrom('/konto/verknuepfen'))->assertRedirect('/anmelden/extern/verknuepfen');
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'])->assertRedirect('/start/17');

        $this->assertSame('17', IdentityLinks::accountForSubject(FakeIdent::ISSUER, $this->ident->subject));
        $this->assertSame([], $this->accounts->calls);
    }

    public function test_verknuepfen_bestaetigt_nur_das_angemeldete_konto(): void
    {
        $this->actingAs(new GenericUser(['id' => '18', 'remember_token' => null]));
        $this->get($this->callbackFrom('/konto/verknuepfen'))->assertRedirect('/anmelden/extern/verknuepfen');
        $this->post('/anmelden/extern/verknuepfen', ['login' => 'lehrperson@example.test', 'password' => 'Passwort-0001'])->assertRedirect('/anmelden/extern/verknuepfen');

        $this->assertSame(0, DB::table(Federation::TABLE)->count());
    }

    public function test_verknuepfen_wechselt_nie_zu_einem_anderen_konto(): void
    {
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject), '18');
        $this->actingAs(new GenericUser(['id' => '17', 'remember_token' => null]));
        $this->get($this->callbackFrom('/konto/verknuepfen'))->assertRedirect('/anmelden');

        $this->assertNull(session(Federation::SESSION_PROVIDER));
        $this->assertNull(session('eduksx.federation.link'));
    }

    public function test_verknuepfen_endet_nach_einem_personenwechsel(): void
    {
        $this->actingAs(new GenericUser(['id' => '17', 'remember_token' => null]));
        $callback = $this->callbackFrom('/konto/verknuepfen');
        $this->actingAs(new GenericUser(['id' => '18', 'remember_token' => null]));
        $this->get($callback)->assertRedirect('/anmelden');

        $this->assertNull(session('eduksx.federation.link'));
    }

    public function test_gescheiterte_verknuepfung_laesst_kein_konto_zurueck(): void
    {
        $this->assigned();
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, 'fake-sub-0009'), 'x');
        $this->accounts->beforeReturn = fn () => IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject), 'schneller');
        $this->get($this->callbackFrom('/anmelden/extern/ident'))->assertRedirect('/anmelden');

        $this->assertSame(['x'], DB::table(Federation::TABLE)->pluck('account_id')->all(), 'alles zurückgerollt');
    }

    public function test_offene_sitzung_beim_anbieter_genuegt_nicht(): void
    {
        $this->ident->freshLogin = false;
        $this->ident->authTime = CarbonImmutable::now()->subHour()->getTimestamp();

        $this->get($this->callbackFrom('/neu-anmelden'))->assertRedirect('/anmelden');

        $this->assertNull(session('eduksx.federation.link'));
        $this->assertSame(0, DB::table(Federation::TABLE)->count());
        $this->assertCount(1, $this->ident->revoked);
    }

    public function test_gewoehnliche_anmeldung_bleibt_unveraendert(): void
    {
        $this->ident->authTime = CarbonImmutable::now()->subHour()->getTimestamp();
        $this->get($this->callbackFrom('/anmelden/extern/ident?freshLogin=1&prompt=login'))->assertRedirect('/anmelden/extern/verknuepfen');

        $this->assertArrayNotHasKey('prompt', $this->ident->authorizations[0]);
    }

    public function test_verknuepfen_braucht_eine_anmeldung(): void
    {
        $request = Request::create('/');
        $request->setLaravelSession(session()->driver());
        try {
            Federation::startLink($request, 'ident');
            $this->fail('subject_mismatch erwartet');
        } catch (FederationFailed $e) {
            $this->assertSame('subject_mismatch', $e->reason);
        }
    }

    public function test_offene_bestaetigung_endet_mit_der_naechsten_anmeldung(): void
    {
        $this->get($this->callbackFrom('/anmelden/extern/ident'))->assertRedirect('/anmelden/extern/verknuepfen');
        $this->ident->subject = 'fake-sub-0002';
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, 'fake-sub-0002'), '17');
        $this->get($this->callbackFrom('/anmelden/extern/ident'))->assertRedirect('/start/17');

        $this->get('/anmelden/extern/verknuepfen')->assertRedirect('/anmelden');
    }

    public function test_start_mit_unbekanntem_anbieter_scheitert(): void
    {
        $this->expectException(FederationFailed::class);
        Federation::start(Request::create('/'), 'unbekannt');
    }

    public function test_konto_mit_zuweisung_erhaelt_die_freigegebenen_angaben(): void
    {
        $this->assigned();
        $this->get($this->callbackFrom('/anmelden/extern/ident'))->assertRedirect('/start/neu-1');

        [$profile, $assignment] = $this->accounts->calls[0];
        $this->assertSame(['email' => 'neu@example.test', 'given_name' => 'Beispiel'], $profile);
        $this->assertSame(['reader'], $assignment->roles);
        $this->assertSame($this->ident->organization, $assignment->organizationId);
        $this->assertSame('neu-1', IdentityLinks::accountForSubject(FakeIdent::ISSUER, $this->ident->subject));
        $this->assertStringNotContainsString('neu@example.test', (string) json_encode(session()->all()));
    }

    /** Ein eigener Abschluss reicht Angaben und Zuweisung weiter; die Regeln von FederatedLogin gelten unverändert (#414). */
    public function test_eigener_abschluss_reicht_angaben_und_zuweisung_weiter(): void
    {
        $this->ident->extraClaims = ['email' => 'neu@example.test', 'email_verified' => true, 'given_name' => 'Beispiel', 'family_name' => 'nicht freigegeben'];
        Federation::completeUsing(fn (Request $request, Identity $identity, array $profile, ?ModuleAssignment $assignment) => FederatedLogin::complete($request, $identity, $this->accounts, $profile, $assignment));
        $this->beforeApplicationDestroyed(fn () => Federation::completeUsing(null));

        $this->get($this->callbackFrom('/anmelden/extern/ident'));
        $this->assertSame([], $this->accounts->calls);   // ohne Zuweisung weiterhin kein Datensatz

        $this->assigned();
        $this->get($this->callbackFrom('/anmelden/extern/ident'));
        $this->assertCount(1, $this->accounts->calls);
        $this->assertEquals(['email' => 'neu@example.test', 'given_name' => 'Beispiel'], $this->accounts->calls[0][0]);
        $this->assertSame(1, DB::table(Federation::TABLE)->where('account_id', 'neu-1')->count());
    }

    public function test_ohne_zuweisung_entsteht_kein_datensatz(): void
    {
        foreach ([[], null, ['glossary' => [['role' => 'reader', 'scopes' => ['site' => 'site-nord'], 'inherited' => false, 'assignment' => 'a-1', 'source_role' => 'pedagogy.teacher']]]] as $roles) {
            $this->ident->roles = $roles;
            $this->get($this->callbackFrom('/anmelden/extern/ident'))->assertRedirect('/anmelden/extern/verknuepfen');
        }

        $this->assertSame([], $this->accounts->calls);
        $this->assertSame(0, DB::table(Federation::TABLE)->count());
    }

    /** VM11, VM21 (#509): Sind alle Rollen ausgesetzt, bleibt die Anmeldung möglich; ein neues Konto entsteht damit nicht. */
    public function test_nur_ausgesetzte_rollen_melden_an_und_legen_nichts_an(): void
    {
        config(['eduksx.federation.login_only' => false]);
        $this->ident->roles = [];
        $this->ident->suspended = [['role' => 'reader', 'since' => '2026-12-18', 'until' => '2027-01-15']];
        $this->get($this->callbackFrom('/anmelden/extern/ident'));
        $this->assertSame([], $this->accounts->calls);
        $this->assertSame(0, DB::table(Federation::TABLE)->count());

        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject), '17');
        $this->get($this->callbackFrom('/anmelden/extern/ident'))->assertRedirect('/start/17');
        $this->assertSame([], $this->accounts->calls);
    }

    public function test_plattformrolle_allein_genuegt_als_zuweisung(): void
    {
        config(['eduksx.federation.login_only' => false]);
        $this->ident->platform = ['version' => 'v1', 'actor' => 'person', 'modules' => ['registry' => [['role' => 'support', 'assignment' => 'p-1', 'valid_until' => '2027-01-31T00:00:00Z']]]];
        foreach ([[], null] as $roles) {
            $this->ident->roles = $roles;
            $this->accounts->create = false;
            $this->get($this->callbackFrom('/anmelden/extern/ident'));
        }

        $this->assertCount(2, $this->accounts->calls);
        foreach ($this->accounts->calls as [, $assignment]) {
            $this->assertNull($assignment->organizationId);
            $this->assertSame([[], ['support']], [$assignment->roles, $assignment->platformRoles]);
        }
    }

    public function test_gaeste_und_dienste_erhalten_kein_konto(): void
    {
        $this->assigned();
        foreach (['guest', 'service'] as $actor) {
            $this->ident->actor = $actor;
            $this->get($this->callbackFrom('/anmelden/extern/ident'));
        }

        $this->assertSame([], $this->accounts->calls);
    }

    public function test_unbestaetigte_adresse_fehlt(): void
    {
        $this->assigned();
        $this->accounts->create = false;
        foreach ([['email_verified' => false], []] as $verified) {
            $this->ident->extraClaims = ['email' => 'neu@example.test', 'given_name' => 'Beispiel'] + $verified;
            $this->get($this->callbackFrom('/anmelden/extern/ident'))->assertRedirect('/anmelden/extern/verknuepfen');
        }

        $this->assertCount(2, $this->accounts->calls);
        foreach ($this->accounts->calls as [$profile]) {
            $this->assertSame(['given_name' => 'Beispiel'], $profile);
        }
    }
}

final class ProvisioningAccounts extends TestAccounts implements ProvisionsWithProfile
{
    /** @var list<array{array<string, ?string>, ModuleAssignment}> */
    public array $calls = [];

    public bool $create = true;

    public ?\Closure $beforeReturn = null;

    public function provisionWithProfile(Identity $identity, #[\SensitiveParameter] array $profile, ModuleAssignment $assignment): ?Authenticatable
    {
        $this->calls[] = [$profile, $assignment];
        if ($this->beforeReturn !== null) {
            ($this->beforeReturn)();
        }

        return $this->create ? new GenericUser(['id' => 'neu-1']) : null;
    }
}
