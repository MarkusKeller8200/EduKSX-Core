<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Testing\FakeIdent;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/** Eigener zweiter Faktor nach einer Bestätigung bei Ident (#427). Alle Werte erfunden. */
final class OwnFactorTest extends TestCase
{
    use RefreshDatabase;

    private FakeIdent $ident;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.ident_url', 'https://ident.example');
        $app['config']->set('eduksx.federation.routes', true);
        $app['config']->set('eduksx.step_up.routes', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-22T15:00:00Z'));
        AccessAudit::using(function (array $entry): void {});
        $this->ident = FakeIdent::install(module: 'registry');
        AccessState::applyState([
            'organization_id' => $this->ident->organization, 'module' => 'registry', 'security_version' => 1, 'configuration_version' => 'v1',
            'generated_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'), 'complete' => true, 'entries' => [],
        ]);
        Federation::accountsUsing(new class([['id' => '17', 'login' => 'lehrperson@example.test', 'remember_token' => null]]) extends TestAccounts
        {
            public function login(Request $request, Authenticatable $account, Identity $identity): Response
            {
                Auth::login($account);

                return parent::login($request, $account, $identity);
            }
        });
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject), '17');
        StepUp::verifyUsing(fn (Authenticatable $user, string $code): bool => $code === '123456');
        Route::middleware(['web', 'eduksx.step-up'])->get('/heikel', fn () => 'ok');
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        Federation::accountsUsing(null);
        StepUp::verifyUsing(null);
        StepUp::ownFactorUsing(null);
        CarbonImmutable::setTestNow();
        putenv('EDUKSX_FEDERATION_IDENT_SECRET');
        parent::tearDown();
    }

    /** Anmelden und bei Ident bestätigen. */
    private function confirmAtIdent(): void
    {
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/start/17');
        $this->actingAs(new GenericUser(['id' => '17', 'remember_token' => null]));
        $this->get('/heikel')->assertRedirect(route('eduksx.step-up'));
        $this->ident->mfa = true;
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident/bestaetigen')->headers->get('Location')))->assertRedirect('/heikel');
    }

    public function test_ab_werk_genuegt_die_bestaetigung_bei_ident(): void
    {
        StepUp::ownFactorUsing(fn (Authenticatable $user): bool => true);
        $this->confirmAtIdent();

        $this->get('/heikel')->assertOk();
    }

    public function test_mit_der_einstellung_verlangt_das_modul_den_eigenen_faktor(): void
    {
        config(['eduksx.step_up.own_factor' => true]);
        StepUp::ownFactorUsing(fn (Authenticatable $user): bool => true);
        $this->confirmAtIdent();

        $this->get('/heikel')->assertRedirect(route('eduksx.step-up'));
        $this->post(route('eduksx.step-up.verify'), ['code' => '123456'])->assertRedirect('/heikel');
        $this->get('/heikel')->assertOk();
    }

    public function test_ohne_eigenen_faktor_genuegt_ident_auch_mit_der_einstellung(): void
    {
        config(['eduksx.step_up.own_factor' => '1']);
        StepUp::verifyUsing(null);
        $this->confirmAtIdent();

        $this->get('/heikel')->assertOk();
    }

    public function test_eigene_ablage_ohne_erkennung_gibt_nie_still_nach(): void
    {
        config(['eduksx.step_up.own_factor' => true]);
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);

        $this->expectException(LogicException::class);
        StepUp::confirmedByProvider($request, new GenericUser(['id' => '17']));
    }

    public function test_bestaetigung_gilt_nicht_fuer_die_naechste_person(): void
    {
        $this->actingAs(new GenericUser(['id' => '18', 'remember_token' => null]));
        session([StepUp::SESSION => now()->getTimestamp()]);
        $this->get('/heikel')->assertOk();
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/start/17');

        $this->get('/heikel')->assertRedirect(route('eduksx.step-up'));
    }

    public function test_eigener_faktor_wird_am_geheimnis_erkannt(): void
    {
        StepUp::verifyUsing(null);
        $unconfirmed = new class extends User {};
        $unconfirmed->forceFill(['id' => 17, 'two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => null]);
        $this->assertFalse(StepUp::hasOwnFactor($unconfirmed));
        $this->assertTrue(StepUp::hasOwnFactor(new GenericUser(['id' => '17', 'two_factor_secret' => 'JBSWY3DPEHPK3PXP'])));
        $this->assertFalse(StepUp::hasOwnFactor(new GenericUser(['id' => '17', 'two_factor_secret' => null])));
        $this->assertFalse(StepUp::hasOwnFactor(new GenericUser(['id' => '17'])));
    }
}
