<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\AuthModeRefused;
use EduKSX\Core\Federation\EmergencyAccounts;
use EduKSX\Core\Federation\Events\PasskeyEnforcementChanged;
use EduKSX\Core\Federation\Events\PasskeyEnforcementDisrupted;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\PasskeyEnforcement;
use EduKSX\Core\Federation\PasskeyEnforcementAccounts;
use EduKSX\Core\Federation\PasskeyEnforcementRefused;
use EduKSX\Core\Platform\Manifest;
use EduKSX\Core\Testing\FakeIdent;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passkey-Durchsetzung mit Ident (KONZEPT-ANMELDUNG §3d PM1 bis PM8, PD1 bis PD3, PD10, PD12; #396, #413). Alle Werte
 * erfunden.
 */
final class PasskeyEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '0f1e2d3c-0000-4000-8000-000000000001';

    private const TEACHER = '0f1e2d3c-0000-4000-8000-000000000002';

    private const PASSKEY = ['user', 'mfa'];

    private const SETUP = 'https://ident.example.test/passkeys';

    private FakeIdent $ident;

    private EnforcementTestAccounts $accounts;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/passkeys');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.federation.routes', true);
        $app['config']->set('eduksx.federation.passkey_setup_url', self::SETUP);
        $app['config']->set('eduksx.version', '1.0.0');
        $app['config']->set('eduksx.step_up.routes', true);
        $app['config']->set('eduksx.step_up.home', '/konto');
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-22T20:00:00Z'));
        $this->ident = FakeIdent::install(module: 'registry');
        $this->ident->subject = 'sub-admin';
        $this->ident->roles = null;
        config(['eduksx.federation.login_only' => true]);
        $this->accounts = new EnforcementTestAccounts([
            ['id' => self::ADMIN, 'privileged' => true],
            ['id' => self::TEACHER],
        ]);
        Federation::accountsUsing($this->accounts);
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, 'sub-admin'), self::ADMIN);
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, 'sub-teacher'), self::TEACHER);
        $this->mode('federated');
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        putenv('EDUKSX_FEDERATION_IDENT_SECRET');
        parent::tearDown();
    }

    private function mode(string $mode): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSecond());
        DB::table(AuthMode::TABLE)->insert(['id' => fake()->uuid(), 'mode' => $mode, 'provider' => $mode === 'local' ? null : 'ident', 'reason' => 'probe', 'changed_at' => CarbonImmutable::now()]);
    }

    private function stage(string $stage): void
    {
        DB::table(PasskeyEnforcement::TABLE)->insert(['id' => fake()->uuid(), 'stage' => $stage, 'reason' => 'admin', 'changed_at' => CarbonImmutable::now()]);
    }

    /** @param  list<string>|null  $amr */
    private function login(mixed $required, ?array $amr, string $subject = 'sub-admin'): TestResponse
    {
        $this->ident->passkeyRequired = $required;
        $this->ident->amr = $amr;
        $this->ident->subject = $subject;

        return $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')));
    }

    /** @param  list<string>|null  $amr */
    private function stepUp(mixed $required, ?array $amr): TestResponse
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
        $this->ident->passkeyRequired = $required;
        $this->ident->amr = $amr;

        return $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident/bestaetigen')->headers->get('Location')));
    }

    private function request(string $id = self::ADMIN): Request
    {
        $request = Request::create('/verwaltung/anmeldung');
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn (): ?Authenticatable => $this->accounts->find($id));

        return $request;
    }

    private function admin(string $id = self::ADMIN): Authenticatable
    {
        return $this->accounts->find($id) ?? throw new \LogicException('Konto fehlt');
    }

    private function refused(string $reason, callable $call): void
    {
        try {
            $call();
            $this->fail('Hätte scheitern müssen: '.$reason);
        } catch (PasskeyEnforcementRefused $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringNotContainsString('passkey_enforcement_refused', $e->message());
        }
    }

    /** @return array{action: string, actor: ?string, reason: ?string, details: array<string, mixed>} */
    private function lastEvent(string $action): array
    {
        $row = DB::table('security_events')->where('action', $action)->orderByDesc('occurred_at')->orderByDesc('id')->first();
        $this->assertNotNull($row, $action);

        return ['action' => $row->action, 'actor' => $row->actor_id, 'reason' => $row->reason ?? null, 'details' => (array) json_decode((string) $row->details, true)];
    }

    private function assertRejected(TestResponse $response, string $reason, string $message): void
    {
        $response->assertRedirect((string) config('eduksx.auth.login_path', '/anmelden'))->assertSessionHas(Federation::FAILURE, __('eduksx::auth.'.$message));
        $this->assertGuest();
        $this->assertNull(session(IdentClaims::SESSION));
        $this->assertNull(session(FederatedLogin::SESSION));
        $this->assertSame($reason, $this->lastEvent('login.failed')['details']['reason']);
        $this->assertCount(1, $this->ident->revoked);   // Refresh-Token bleibt nicht zurück
    }

    public function test_off_and_ready_do_not_evaluate_the_claim(): void
    {
        $this->login(true, ['pwd'])->assertRedirect('/start');
        $this->assertAuthenticated();
        Auth::logout();
        $this->stage('ready');
        $this->login(true, ['pwd'])->assertRedirect('/start');
        $this->assertAuthenticated();
    }

    public function test_on_rejects_an_account_under_the_obligation_without_passkey(): void
    {
        $this->stage('on');
        $this->ident->roles = ['registry' => []];   // Token nennt eine Organisation
        $response = $this->login(true, ['pwd', 'otp', 'mfa']);
        $this->assertRejected($response, 'passkey_required', 'federation_passkey_required');
        $response->assertSessionHas(Federation::PASSKEY_SETUP, self::SETUP);
        $event = $this->lastEvent('login.failed');
        $this->assertSame(self::ADMIN, $event['actor']);
        $this->assertSame(['method' => 'oidc', 'provider' => 'ident', 'reason' => 'passkey_required'], $event['details']);
        $this->assertNull(DB::table('security_events')->where('action', 'login.failed')->value('organization_id'));   // nie mit Organisation (AI2)
    }

    public function test_on_accepts_passkey_and_accounts_without_obligation(): void
    {
        $this->stage('on');
        $this->login(true, self::PASSKEY)->assertRedirect('/start');
        $this->assertAuthenticated();
        Auth::logout();
        $this->login(false, ['pwd'])->assertRedirect('/start');
        $this->assertAuthenticated();
        // PM5, PM8: weder Sitzung noch Protokoll zeigen den Wert oder die Art des Belegs
        $this->assertStringNotContainsString('passkey', (string) json_encode(session()->all()));
        $this->assertStringNotContainsString('passkey', (string) json_encode(DB::table('security_events')->where('action', 'login.succeeded')->get()));
    }

    public function test_unlinked_identity_is_rejected_before_the_link_page(): void
    {
        $this->stage('on');
        $this->assertRejected($this->login(true, ['pwd'], 'sub-unknown'), 'passkey_required', 'federation_passkey_required');
        $this->assertNull($this->lastEvent('login.failed')['actor']);
    }

    public function test_next_sign_in_after_rejection_starts_anew_at_the_provider(): void
    {
        $this->stage('on');
        $this->login(true, ['pwd']);
        $this->login(true, self::PASSKEY)->assertRedirect('/start');
        $this->assertSame([false, true], array_map(fn (array $query): bool => ($query['prompt'] ?? null) === 'login', $this->ident->authorizations));
        Auth::logout();
        $this->login(true, self::PASSKEY);
        $this->assertArrayNotHasKey('prompt', $this->ident->authorizations[2]);
    }

    public function test_linking_from_a_running_session_needs_the_passkey_too(): void
    {
        IdentityLinks::forgetAccount(self::TEACHER);
        $this->stage('on');
        $this->actingAs($this->admin(self::TEACHER));
        $this->ident->subject = 'sub-new';
        $this->ident->passkeyRequired = true;
        $this->ident->amr = ['pwd'];
        $request = $this->request(self::TEACHER);
        $url = (string) Federation::startLink($request, 'ident')->headers->get('Location');
        $this->get($this->ident->authorize($url));
        $this->assertSame('passkey_required', $this->lastEvent('login.failed')['details']['reason']);
        $this->assertNull(session(FederatedLogin::SESSION));
        $this->assertFalse(IdentityLinks::isLinked(self::TEACHER));
    }

    public function test_rejection_with_an_unclear_link_stays_a_rejection(): void
    {
        DB::table(IdentityLinks::BLOCKS)->insert(['id' => fake()->uuid(), 'issuer' => FakeIdent::ISSUER, 'account_id' => self::ADMIN, 'blocked_at' => CarbonImmutable::now(), 'unclear_since' => CarbonImmutable::now()]);
        $this->stage('on');
        $this->assertRejected($this->login(true, ['pwd']), 'passkey_required', 'federation_passkey_required');
    }

    /** #479: Ein Modul weist im eigenen Abschluss ohne belegten zweiten Faktor ab, mit eigenem Grund und neuer Anmeldung. */
    public function test_module_rejects_a_sign_in_without_second_factor(): void
    {
        Federation::completeUsing(function (Request $request, Identity $identity): Response {
            return $identity->providerFactor ? redirect('/start') : throw FederationFailed::because('factor_missing');
        });
        try {
            $this->assertRejected($this->login(false, ['pwd']), 'factor_missing', 'federation_factor_missing');
            $this->assertNull($this->lastEvent('login.failed')['actor']);
            $this->login(false, self::PASSKEY)->assertRedirect('/start');
            $this->assertSame([false, true], array_map(fn (array $query): bool => ($query['prompt'] ?? null) === 'login', $this->ident->authorizations));
            foreach (['de', 'en', 'fr', 'it'] as $locale) {
                $this->assertTrue(app('translator')->hasForLocale('eduksx::auth.federation_factor_missing', $locale), $locale);
            }
        } finally {
            Federation::completeUsing(null);
        }
    }

    public function test_disruption_also_starts_anew_at_the_provider(): void
    {
        $this->stage('on');
        $this->login(null, ['pwd']);
        $this->login(null, self::PASSKEY)->assertRedirect('/start');
        $this->assertSame('login', $this->ident->authorizations[1]['prompt'] ?? null);
    }

    public function test_failing_alert_does_not_block_the_sign_in(): void
    {
        config(['eduksx.federation.passkey_alert_after' => 1]);
        Event::listen(PasskeyEnforcementDisrupted::class, fn () => throw new \RuntimeException('Mailversand gestört'));
        $this->stage('on');
        $this->login(null, self::PASSKEY)->assertRedirect('/start');
        $this->assertAuthenticated();
    }

    public function test_local_code_does_not_confirm_a_session_from_ident(): void
    {
        StepUp::verifyUsing(fn (): bool => true);
        try {
            $this->login(false, ['pwd', 'otp', 'mfa']);
            $this->get('/bestaetigen')->assertOk();   // ohne Durchsetzung wie bisher
            $this->stage('on');
            $provider = route('eduksx.federation.step-up', ['provider' => 'ident']);
            $this->get('/bestaetigen')->assertRedirect($provider);
            $this->post('/bestaetigen', ['code' => '123456'])->assertRedirect($provider);
            $this->assertFalse(StepUp::isFresh($this->request()));
            // gescheitert: nicht zurück auf die Seite, die gleich wieder weiterleitet; nur Passwort zeigt den Hinweis (PM8)
            $this->stepUp(true, ['pwd'])->assertRedirect('/konto')->assertSessionHas('status', __('eduksx::auth.federation_passkey_required'));
            $this->stepUp(false, ['pwd'])->assertRedirect('/konto')->assertSessionHas('status', __('eduksx::auth.federation_step_up_repeat'));
            config(['eduksx.federation.providers.ident.second_factor' => false]);
            $this->get($provider)->assertRedirect('/konto')->assertSessionHas('status', __('eduksx::auth.federation_disrupted'));
            // lokal angemeldetes Notfallkonto: eigener Faktor
            session()->forget(Federation::SESSION_PROVIDER);
            $this->post('/bestaetigen', ['code' => '123456'])->assertRedirect('/konto');
            $this->assertTrue(StepUp::isFresh($this->request()));
        } finally {
            StepUp::verifyUsing(null);
        }
    }

    public function test_own_factor_follows_the_confirmation_at_ident_without_a_loop(): void
    {
        config(['eduksx.step_up.own_factor' => true]);
        StepUp::verifyUsing(fn (Authenticatable $user, string $code): bool => $code === '123456');
        StepUp::ownFactorUsing(fn (): bool => true);
        try {
            $this->login(true, self::PASSKEY);
            $this->stage('on');
            $provider = route('eduksx.federation.step-up', ['provider' => 'ident']);
            $this->get('/bestaetigen')->assertRedirect($provider);
            $this->stepUp(true, self::PASSKEY)->assertSessionHas('status', __('eduksx::auth.step_up_required'));
            $this->assertFalse(StepUp::isFresh($this->request()));
            $this->get('/bestaetigen')->assertOk();
            $this->post('/bestaetigen', ['code' => '123456'])->assertRedirect('/konto');
            $this->assertTrue(StepUp::isFreshWithPasskey($this->request()));
            $this->get('/bestaetigen')->assertRedirect($provider);   // jede weitere Bestätigung beginnt wieder bei Ident

            $this->stepUp(true, self::PASSKEY);
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(StepUp::minutes())->addSecond());
            $this->post('/bestaetigen', ['code' => '123456'])->assertRedirect($provider);   // abgelaufen: der Code allein genügt nicht
        } finally {
            StepUp::verifyUsing(null);
            StepUp::ownFactorUsing(null);
        }
    }

    public function test_emergency_off_wins_against_a_simultaneous_enable(): void
    {
        $this->login(false, self::PASSKEY);
        $this->stage('ready');
        $this->stepUp(true, self::PASSKEY);
        // der Befehl läuft, nachdem enable() den Stand gelesen hat (zwischen Prüfung und Wechsel)
        $this->accounts->beforeEmergency = fn () => PasskeyEnforcement::disableByCommand(self::ADMIN);
        $this->refused('wrong_stage', fn () => PasskeyEnforcement::enable($this->request(), $this->admin()));
        $this->assertSame('off', PasskeyEnforcement::stage());
    }

    public function test_change_and_log_entry_belong_together(): void
    {
        Event::fake([PasskeyEnforcementChanged::class]);
        $this->login(false, self::PASSKEY);
        $this->stage('on');
        StepUp::confirmed($this->request(), passkey: true);
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'insert into "security_events"')) {
                throw new \RuntimeException('Protokoll nicht beschreibbar');
            }
        });
        try {
            PasskeyEnforcement::disable($this->request(), $this->admin());
            $this->fail('ohne Protokoll kein Wechsel');
        } catch (\RuntimeException) {
            $this->assertSame('on', PasskeyEnforcement::stage());
        }
        Event::assertNotDispatched(PasskeyEnforcementChanged::class);
        PasskeyEnforcement::disableByCommand(self::ADMIN);   // der Notausgang geht trotzdem
        $this->assertSame('off', PasskeyEnforcement::stage());
        Event::assertDispatchedTimes(PasskeyEnforcementChanged::class, 1);
    }

    public function test_emergency_off_works_with_a_slow_clock_and_a_failing_listener(): void
    {
        Event::listen(PasskeyEnforcementChanged::class, fn () => throw new \RuntimeException('Mailversand gestört'));
        $this->stage('on');
        CarbonImmutable::setTestNow(CarbonImmutable::now()->subMinutes(5));
        $this->twoPeople('eduksx:passkey-durchsetzung', ['stand' => 'off', '--konto' => self::ADMIN, '--auftrag' => 'A-1'])->assertSuccessful()->run();
        $this->assertSame('off', PasskeyEnforcement::recorded());
    }

    public function test_incomplete_provider_does_not_break_the_manifest_of_a_module_without_enforcement(): void
    {
        config(['eduksx.federation.providers.ident.client_id' => '']);
        $this->get('/.well-known/eduksx-module.json')->assertOk()->assertJsonMissingPath('auth');
        $this->stage('on');
        $this->get('/.well-known/eduksx-module.json')->assertStatus(503);   // Ident behält den letzten Stand (PD7)
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSecond());
        AuthMode::switchToLocalByCommand(self::ADMIN, ['reference' => 'A-1', 'finding' => 'B-1', 'since' => null]);   // Notausgang geht trotzdem
        $this->assertSame('off', PasskeyEnforcement::recorded());
    }

    #[DataProvider('missing')]
    public function test_missing_or_invalid_claim_is_a_disruption(mixed $value): void
    {
        $this->stage('on');
        $response = $this->login($value, ['pwd', 'otp', 'mfa']);
        $this->assertRejected($response, 'passkey_claim_missing', 'federation_disrupted');
        $response->assertSessionMissing(Federation::PASSKEY_SETUP);
        $this->assertNull($this->lastEvent('login.failed')['actor']);
    }

    /** @return array<string, array{mixed}> */
    public static function missing(): array
    {
        return ['fehlt' => [null], 'Text' => ['true'], 'Zahl' => [0]];
    }

    public function test_missing_claim_with_passkey_still_signs_in_and_alerts_once_at_the_threshold(): void
    {
        Event::fake([PasskeyEnforcementDisrupted::class]);
        Log::spy();
        config(['eduksx.federation.passkey_alert_after' => 2]);
        $this->stage('on');
        for ($i = 0; $i < 3; $i++) {
            $this->login(null, self::PASSKEY)->assertRedirect('/start');
            Auth::logout();
        }
        Event::assertDispatchedTimes(PasskeyEnforcementDisrupted::class, 1);
        Event::assertDispatched(PasskeyEnforcementDisrupted::class, fn ($e): bool => $e->reason === 'claim_missing' && $e->count === 2 && $e->provider === 'ident');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c): bool => $c === ['provider' => 'ident', 'reason' => 'claim_missing'])->times(3);
    }

    public function test_service_and_guest_tokens_without_claim_are_not_persons(): void
    {
        $provider = PasskeyEnforcement::provider() ?? throw new \LogicException;
        $this->stage('on');
        PasskeyEnforcement::assert($provider, ['eduksx_roles' => ['actor' => 'service'], 'amr' => ['pwd']]);
        PasskeyEnforcement::assert($provider, ['eduksx_roles' => ['actor' => 'guest'], 'amr' => ['pwd']]);
        foreach ([
            ['eduksx_roles' => ['actor' => 'person']],
            ['eduksx_roles' => ['actor' => 'service'], 'eduksx_platform' => ['actor' => 'person']],
            ['eduksx_roles' => ['actor' => 'service'], PasskeyEnforcement::CLAIM => 'true'],
            ['eduksx_roles' => []],
            [],
        ] as $claims) {
            try {
                PasskeyEnforcement::assert($provider, $claims);
                $this->fail((string) json_encode($claims));
            } catch (FederationFailed $e) {
                $this->assertSame('passkey_claim_missing', $e->reason);
            }
        }
    }

    public function test_recognition_switched_off_rejects_instead_of_ending_silently(): void
    {
        $this->stage('on');
        config(['eduksx.federation.providers.ident.second_factor' => false]);
        $this->assertRejected($this->login(true, self::PASSKEY), 'passkey_recognition_off', 'federation_disrupted');
        $this->assertSame('on', PasskeyEnforcement::published());
        $this->artisan('eduksx:passkey-durchsetzung')->expectsOutputToContain('Stand: on')->assertSuccessful();
    }

    public function test_step_up_requires_the_passkey_only_under_the_obligation(): void
    {
        $this->stage('on');
        $this->login(false, ['pwd', 'otp', 'mfa']);
        $handle = session(IdentClaims::SESSION);
        $this->stepUp(true, ['pwd', 'otp', 'mfa'])->assertSessionHas('status', __('eduksx::auth.federation_passkey_required'));
        $this->assertAuthenticated();   // Sitzung bleibt, Aktion nicht (PM8)
        $this->assertSame($handle, session(IdentClaims::SESSION));
        $this->assertFalse(StepUp::isFresh($this->request()));
        $this->assertSame('passkey_required', $this->lastEvent('step_up.failed')['details']['reason']);

        $this->stepUp(false, ['pwd', 'otp', 'mfa']);
        $this->assertTrue(StepUp::isFresh($this->request()));
        $this->assertFalse(StepUp::isFreshWithPasskey($this->request()));
        $this->stepUp(true, self::PASSKEY);
        $this->assertTrue(StepUp::isFreshWithPasskey($this->request()));
    }

    public function test_step_up_of_another_person_does_not_reveal_the_obligation(): void
    {
        $this->stage('on');
        $this->login(false, ['pwd']);
        $this->ident->subject = 'sub-teacher';
        $this->stepUp(true, ['pwd', 'otp', 'mfa']);
        $this->assertSame(0, DB::table('security_events')->where('details', 'like', '%passkey_required%')->count());
    }

    public function test_silent_renewal_does_not_evaluate_the_claim(): void
    {
        $this->stage('on');
        $this->login(false, ['pwd']);
        $this->ident->passkeyRequired = true;
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(6));
        $request = $this->request();
        IdentClaims::resolve($request);
        $this->assertSame(1, $this->ident->refreshes);
        $this->assertNull($request->attributes->get(IdentClaims::FAILURE));
        $this->assertNotNull(session(IdentClaims::SESSION));
    }

    public function test_way_from_off_to_on_and_back(): void
    {
        Event::fake([PasskeyEnforcementChanged::class]);
        $this->login(null, self::PASSKEY);
        $this->assertSame('off', PasskeyEnforcement::published());
        PasskeyEnforcement::prepare($this->request(), $this->admin());
        $this->assertSame('ready', PasskeyEnforcement::published());
        $this->assertSame('2026-12-29', PasskeyEnforcement::readyEndsAt()?->toDateString());

        // Ident hat den Stand noch nicht gelesen: bleibt ready, mit Meldung (PD3)
        $this->stepUp(null, self::PASSKEY);
        $this->refused('claim_missing', fn () => PasskeyEnforcement::enable($this->request(), $this->admin()));
        $this->assertSame('ready', PasskeyEnforcement::stage());
        $this->assertSame('claim_missing', $this->lastEvent('auth.passkey_enforcement_refused')['reason']);

        $this->stepUp(false, self::PASSKEY);
        PasskeyEnforcement::enable($this->request(), $this->admin());
        $this->assertSame('on', PasskeyEnforcement::published());
        $this->assertNull(session(PasskeyEnforcement::SESSION_PROOF));
        $event = $this->lastEvent('auth.passkey_enforcement_changed');
        $this->assertSame([self::ADMIN, 'admin', ['from' => 'ready', 'to' => 'on']], [$event['actor'], $event['reason'], $event['details']]);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(11));
        StepUp::confirmed($this->request());   // Code genügt nicht (PM6)
        $this->refused('passkey_missing', fn () => PasskeyEnforcement::disable($this->request(), $this->admin()));
        $this->assertSame('on', PasskeyEnforcement::stage());
        StepUp::confirmed($this->request(), passkey: true);
        PasskeyEnforcement::disable($this->request(), $this->admin());
        $this->assertSame('off', PasskeyEnforcement::published());
        Event::assertDispatched(PasskeyEnforcementChanged::class, fn ($e): bool => [$e->from, $e->to, $e->reason] === ['on', 'off', 'admin']);
    }

    public function test_enable_checks_every_condition(): void
    {
        $this->login(false, self::PASSKEY);
        $enable = fn () => PasskeyEnforcement::enable($this->request(), $this->admin());
        $this->refused('wrong_stage', $enable);
        $this->stage('ready');
        $this->refused('passkey_missing', $enable);
        StepUp::confirmed($this->request(), passkey: true);   // lokaler Passkey belegt nicht, dass Ident liefert
        $this->refused('passkey_missing', $enable);
        $this->stepUp(false, ['pwd', 'otp', 'mfa']);
        $this->refused('passkey_missing', $enable);
        $this->stepUp(true, self::PASSKEY);
        $this->accounts->emergency = 1;
        $this->refused('emergency_missing', $enable);
        $this->accounts->emergency = 2;
        config(['eduksx.federation.providers.ident.second_factor' => false]);
        $this->refused('recognition_off', $enable);
        config(['eduksx.federation.providers.ident.second_factor' => true]);
        $this->refused('not_privileged', fn () => PasskeyEnforcement::enable($this->request(self::TEACHER), $this->admin(self::TEACHER)));
        $this->refused('not_privileged', fn () => PasskeyEnforcement::enable($this->request(self::TEACHER), $this->admin()));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(11));
        $this->refused('passkey_missing', $enable);
        $this->stepUp(true, self::PASSKEY);
        $this->mode('local');
        $this->refused('not_available', $enable);
        $this->mode('federated');
        $enable();
        $this->assertSame('on', PasskeyEnforcement::stage());
    }

    /** NK1: Führt das Modul seine Notfallkonten über den Core, zählt nicht seine eigene Angabe, sondern die Prüfung des Core. */
    public function test_enable_checks_the_emergency_accounts_of_the_core(): void
    {
        $accounts = new EnforcementEmergencyAccounts([['id' => self::ADMIN, 'privileged' => true]]);
        Federation::accountsUsing($accounts);
        config(['eduksx.federation.emergency_contacts' => 'technik@schule.example']);
        $this->stage('ready');
        $this->login(false, self::PASSKEY);
        $this->stepUp(true, self::PASSKEY);
        $enable = fn () => PasskeyEnforcement::enable($this->request(), $this->admin());
        $this->refused('emergency_missing', $enable);   // nur eine Funktionsadresse
        config(['eduksx.federation.emergency_contacts' => 'technik@schule.example, leitung@schule.example']);
        $accounts->code = false;
        $this->refused('emergency_missing', $enable);   // ohne zweiten Faktor
        $accounts->code = true;
        $enable();
        $this->assertSame('on', PasskeyEnforcement::stage());
    }

    public function test_ready_falls_back_after_seven_days(): void
    {
        Event::fake([PasskeyEnforcementChanged::class]);
        $this->login(false, self::PASSKEY);
        PasskeyEnforcement::prepare($this->request(), $this->admin());
        $this->artisan('eduksx:passkey-durchsetzung', ['--nachfuehren' => true])->assertSuccessful();
        $this->assertSame('ready', PasskeyEnforcement::stage());
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(7));
        $this->assertSame('off', PasskeyEnforcement::published());
        $this->refused('wrong_stage', fn () => PasskeyEnforcement::enable($this->request(), $this->admin()));
        $this->artisan('eduksx:passkey-durchsetzung', ['--nachfuehren' => true])->assertSuccessful();
        $this->artisan('eduksx:passkey-durchsetzung', ['--nachfuehren' => true])->assertSuccessful();
        $event = $this->lastEvent('auth.passkey_enforcement_changed');
        $this->assertSame([null, 'ready_expired', ['from' => 'ready', 'to' => 'off']], [$event['actor'], $event['reason'], $event['details']]);
        Event::assertDispatchedTimes(PasskeyEnforcementChanged::class, 2);
    }

    public function test_switching_to_local_ends_the_enforcement(): void
    {
        AuthMode::switchCheckUsing(null);   // wie ein Modul mit Rückweg, in dem Ident keine Organisation führt
        $this->login(false, self::PASSKEY);
        $this->stage('on');
        StepUp::confirmed($this->request());
        try {
            AuthMode::switchTo($this->request(), 'local', $this->admin());
            $this->fail('ohne Passkey abgewiesen');
        } catch (AuthModeRefused $e) {
            $this->assertSame('passkey_missing', $e->reason);
        }
        StepUp::confirmed($this->request(), passkey: true);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSecond());
        AuthMode::switchTo($this->request(), 'local', $this->admin());
        $this->assertNull(PasskeyEnforcement::published());
        $this->mode('federated');
        $this->assertSame('off', PasskeyEnforcement::published());   // gilt nach der Rückkehr nicht von selbst wieder
        $this->assertSame('mode_local', $this->lastEvent('auth.passkey_enforcement_changed')['reason']);
    }

    public function test_emergency_command_on_the_server(): void
    {
        $this->stage('on');
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSecond());
        $this->artisan('eduksx:passkey-durchsetzung', ['stand' => 'on', '--konto' => self::ADMIN])->assertFailed();
        $this->artisan('eduksx:passkey-durchsetzung', ['stand' => 'off'])->assertFailed();
        $this->artisan('eduksx:passkey-durchsetzung', ['stand' => 'off', '--konto' => self::ADMIN])->assertFailed();
        $this->twoPeople('eduksx:passkey-durchsetzung', ['stand' => 'off', '--konto' => fake()->uuid(), '--auftrag' => 'A-1'])->assertFailed()->run();
        $this->assertSame('on', PasskeyEnforcement::stage());
        $this->twoPeople('eduksx:passkey-durchsetzung', ['stand' => 'off', '--konto' => self::ADMIN, '--auftrag' => 'A-1'])->assertSuccessful()->run();
        $this->assertSame('off', PasskeyEnforcement::stage());
        $this->assertSame('command', $this->lastEvent('auth.passkey_enforcement_changed')['reason']);
    }

    public function test_prune_keeps_the_current_entry(): void
    {
        $this->stage('ready');
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDay());
        $this->stage('on');
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(400));
        $this->assertSame(1, PasskeyEnforcement::prune());
        $this->assertSame('on', PasskeyEnforcement::stage());
    }

    public function test_manifest_names_the_stage_only_with_ident(): void
    {
        foreach (PasskeyEnforcement::STAGES as $stage) {
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addSecond());
            $this->stage($stage);
            $response = $this->get('/.well-known/eduksx-module.json')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
            $this->assertSame(['passkey_enforcement' => $stage], $response->json('auth'));
            $this->assertSame([], Manifest::errors());
        }
        $this->mode('local');
        $this->assertArrayNotHasKey('auth', Manifest::build());
        $this->mode('mixed');
        $this->assertSame(['passkey_enforcement' => 'on'], Manifest::build()['auth']);
        config(['eduksx.federation.providers' => ['gen' => ['kind' => 'generic', 'issuer' => 'https://id.example.test', 'client_id' => 'c']]]);
        $this->assertArrayNotHasKey('auth', Manifest::build());
    }

    public function test_manifest_fails_instead_of_naming_a_wrong_stage(): void
    {
        $this->stage('on');
        DB::listen(function ($query): void {
            if (str_contains($query->sql, PasskeyEnforcement::TABLE) && str_contains($query->sql, 'order by')) {
                throw new QueryException('testing', $query->sql, [], new \RuntimeException('nicht erreichbar'));
            }
        });
        $this->get('/.well-known/eduksx-module.json')->assertStatus(503)->assertHeader('Retry-After', '60');
    }

    public function test_manifest_is_rate_limited(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->get('/.well-known/eduksx-module.json');
        }
        $this->get('/.well-known/eduksx-module.json')->assertStatus(429);
    }

    public function test_without_table_nothing_changes(): void
    {
        Schema::drop(PasskeyEnforcement::TABLE);
        $this->login(true, ['pwd'])->assertRedirect('/start');
        $this->assertNull(PasskeyEnforcement::published());
        $this->artisan('eduksx:passkey-durchsetzung')->expectsOutputToContain('Tabelle fehlt')->assertSuccessful();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSecond());
        AuthMode::switchToLocalByCommand(self::ADMIN, ['reference' => 'A-1', 'finding' => 'B-1', 'since' => null]);
        $this->assertSame('local', AuthMode::current());
    }
}

/** Konten im Speicher, mit zwei bereiten Notfallkonten. */
class EnforcementTestAccounts implements AccountResolver, PasskeyEnforcementAccounts
{
    public int $emergency = 2;

    public ?\Closure $beforeEmergency = null;

    /** @param  list<array<string, mixed>>  $accounts */
    public function __construct(private readonly array $accounts) {}

    public function find(string $accountId): ?Authenticatable
    {
        foreach ($this->accounts as $account) {
            if ($account['id'] === $accountId) {
                return new GenericUser($account + ['remember_token' => null]);
            }
        }

        return null;
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        return null;
    }

    public function isLocked(Authenticatable $account): bool
    {
        return false;
    }

    public function isPrivileged(Authenticatable $account): bool
    {
        return (bool) ($account->privileged ?? false);
    }

    public function verifyPassword(Authenticatable $account, string $password): bool
    {
        return false;
    }

    public function verifySecondFactor(Authenticatable $account, string $code): bool
    {
        return false;
    }

    public function provision(Identity $identity): ?Authenticatable
    {
        return null;
    }

    public function login(Request $request, Authenticatable $account, Identity $identity): Response
    {
        Auth::guard()->setUser($account);

        return redirect('/start');
    }

    public function isEmergency(Authenticatable $account): bool
    {
        return false;
    }

    public function isExternal(Authenticatable $account): bool
    {
        return false;
    }

    public function emergencyAccountsReady(): bool
    {
        return $this->emergency > 0;
    }

    public function readyEmergencyAccounts(): int
    {
        ($this->beforeEmergency ?? static fn () => null)();

        return $this->emergency;
    }

    public function revokeLocalSessions(Authenticatable $except): void {}

    public function activeAccountIds(): iterable
    {
        return array_column($this->accounts, 'id');
    }

    public function deactivate(string $accountId): void {}
}

/** Dieselben Konten in einem Modul, das seine Notfallkonten über den Core führt. */
final class EnforcementEmergencyAccounts extends EnforcementTestAccounts implements EmergencyAccounts
{
    public bool $code = true;

    public function emergencyAccount(int $number): Authenticatable
    {
        return new GenericUser(['id' => 'notfall-'.$number, 'remember_token' => null]);
    }

    public function isEmergency(Authenticatable $account): bool
    {
        return str_starts_with((string) $account->getAuthIdentifier(), 'notfall-');
    }

    public function hasEmergencyCode(Authenticatable $account): bool
    {
        return $this->code;
    }

    public function storeEmergencyAccount(int $number, string $login, string $password, string $totpSecret, int $totpStep): Authenticatable
    {
        return $this->emergencyAccount($number);
    }

    public function lockEmergencyAccount(Authenticatable $account): void {}

    public function removeEmergencyAccount(Authenticatable $account): void {}
}
