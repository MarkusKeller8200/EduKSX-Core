<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\AuthModeRefused;
use EduKSX\Core\Federation\Events\AuthModeChanged;
use EduKSX\Core\Federation\Events\BreakGlassLogin;
use EduKSX\Core\Federation\Events\FederationGraceEnding;
use EduKSX\Core\Federation\Events\UnlinkedAccountsDeactivated;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\PasskeyEnforcementAccounts;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Moduswechsel `auth.mode` (KONZEPT-ANMELDUNG §2; Core #189; Auflagen der Datenschutzprüfung und Entscheide vom
 * 18.12.2026). Alle Werte erfunden (Auflage P9).
 */
final class AuthModeTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://id.example.test';

    private const ADMIN = '0f1e2d3c-0000-4000-8000-000000000001';

    private const TEACHER = '0f1e2d3c-0000-4000-8000-000000000002';

    private const EMERGENCY = '0f1e2d3c-0000-4000-8000-000000000003';

    private const EXTERNAL = '0f1e2d3c-0000-4000-8000-000000000004';

    private const EXTERNAL_ADMIN = '0f1e2d3c-0000-4000-8000-000000000005';

    private ModeTestAccounts $accounts;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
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
        app()->setLocale('de');
        Http::preventStrayRequests();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T03:00:00Z'));
        $this->accounts = new ModeTestAccounts([
            ['id' => self::ADMIN, 'password' => 'Passwort-0001', 'privileged' => true],
            ['id' => self::TEACHER, 'password' => 'Passwort-0002'],
            ['id' => self::EMERGENCY, 'password' => 'Passwort-0003', 'privileged' => true, 'emergency' => true],
            ['id' => self::EXTERNAL, 'password' => 'Passwort-0004', 'external' => true],
            ['id' => self::EXTERNAL_ADMIN, 'password' => 'Passwort-0005', 'external' => true, 'privileged' => true],
        ]);
        Federation::accountsUsing($this->accounts);
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function request(string $userId = self::ADMIN): Request
    {
        $request = Request::create('/verwaltung/anmeldung');
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn (): ?Authenticatable => $this->accounts->find($userId));

        return $request;
    }

    /** Admin meldet sich über den Anbieter an (Probe) und bestätigt den zweiten Faktor. */
    private function probe(string $accountId = self::ADMIN): Request
    {
        $identity = new Identity('gen', self::ISSUER, 'sub-'.substr($accountId, -4));
        if (IdentityLinks::accountFor($identity) === null) {
            IdentityLinks::link($identity, $accountId);
        }
        $request = $this->request($accountId);
        FederatedLogin::complete($request, $identity, $this->accounts);
        StepUp::confirmed($request);

        return $request;
    }

    private function admin(string $id = self::ADMIN): Authenticatable
    {
        return $this->accounts->find($id) ?? throw new \LogicException('Konto fehlt');
    }

    private function refusedWith(string $reason, callable $switch): void
    {
        try {
            $switch();
            $this->fail('Wechsel hätte scheitern müssen: '.$reason);
        } catch (AuthModeRefused $e) {
            $this->assertSame($reason, $e->reason);
        }
        $this->assertSame('local', AuthMode::current());
    }

    /** Mehrere Wechsel zur selben Zeit: Es gilt immer der zuletzt gespeicherte (#641). */
    public function test_last_change_wins_at_the_same_time(): void
    {
        config(['eduksx.federation.mixed_allowed' => true]);
        DB::table(AuthMode::TABLE)->insert(['id' => (string) Str::uuid7(), 'mode' => 'federated', 'provider' => 'gen', 'reason' => 'command', 'changed_at' => CarbonImmutable::now()]);
        foreach (range(1, 10) as $ignored) {
            foreach (['mixed', 'federated'] as $mode) {
                AuthMode::returnTo($mode);
                $this->assertSame($mode, AuthMode::current());
            }
        }
        $this->assertSame(1, DB::table(AuthMode::TABLE)->distinct()->count('changed_at'));
    }

    /** @return list<array<string, mixed>> */
    private function events(): array
    {
        return DB::table('security_events')->orderBy('occurred_at')->get()->map(fn ($row): array => ['action' => $row->action, 'actor_id' => $row->actor_id, 'reason' => $row->reason, 'details' => json_decode((string) $row->details, true)])->all();
    }

    private function switchToFederated(): void
    {
        AuthMode::switchTo($this->probe(), 'federated', $this->admin());
    }

    public function test_notfallkonto_laesst_sich_nie_verknuepfen(): void
    {
        try {
            IdentityLinks::link(new Identity('gen', self::ISSUER, 'sub-notfall'), self::EMERGENCY);
            $this->fail('Notfallkonto verknüpft (AN8, #453)');
        } catch (FederationFailed $e) {
            $this->assertSame('link_refused', $e->reason);
        }
        $this->assertSame(0, DB::table('identity_links')->count());
    }

    public function test_ohne_eintrag_gilt_local(): void
    {
        $this->assertSame('local', AuthMode::current());
        $this->assertNull(AuthMode::since());
        $this->assertTrue(AuthMode::allowsLocal($this->admin(self::TEACHER)));
        $this->assertEqualsCanonicalizing(['id', 'mode', 'provider', 'reason', 'changed_at'], Schema::getColumnListing(AuthMode::TABLE), 'keine Konto-ID (Auflage 8)');
    }

    public function test_umschalten_ohne_probeanmeldung_scheitert(): void
    {
        $request = $this->request();
        StepUp::confirmed($request);
        $this->refusedWith('probe_missing', fn () => AuthMode::switchTo($request, 'federated', $this->admin()));

        $events = $this->events();
        $this->assertSame('auth.mode_refused', $events[0]['action']);
        $this->assertSame('probe_missing', $events[0]['reason']);
        $this->assertSame(self::ADMIN, $events[0]['actor_id']);
    }

    public function test_probe_gilt_nur_fuer_das_eigene_konto_und_hoechstens_zehn_minuten(): void
    {
        $this->accounts->add(['id' => '0f1e2d3c-0000-4000-8000-000000000006', 'password' => 'x', 'privileged' => true]);
        $request = $this->probe('0f1e2d3c-0000-4000-8000-000000000006');
        $request->setUserResolver(fn (): Authenticatable => $this->admin());
        $this->refusedWith('step_up_missing', fn () => AuthMode::switchTo($request, 'federated', $this->admin()));   // auch die Bestätigung gilt nur für das andere Konto (#435)
        StepUp::confirmed($request);
        $this->refusedWith('probe_missing', fn () => AuthMode::switchTo($request, 'federated', $this->admin()));

        $request = $this->probe();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(AuthMode::PROBE_SECONDS + 1));
        StepUp::confirmed($request);
        $this->refusedWith('probe_missing', fn () => AuthMode::switchTo($request, 'federated', $this->admin()));
    }

    public function test_ohne_verwaltungsrecht_ohne_zweiten_faktor_oder_ohne_notfallkonto_scheitert(): void
    {
        $this->accounts->add(['id' => '0f1e2d3c-0000-4000-8000-000000000007', 'password' => 'x']);
        $request = $this->probe('0f1e2d3c-0000-4000-8000-000000000007');
        $this->refusedWith('not_privileged', fn () => AuthMode::switchTo($request, 'federated', $this->admin('0f1e2d3c-0000-4000-8000-000000000007')));
        $this->refusedWith('not_privileged', fn () => AuthMode::switchTo($request, 'federated', $this->admin()));

        $request = $this->probe();
        StepUp::forget($request);
        $this->refusedWith('step_up_missing', fn () => AuthMode::switchTo($request, 'federated', $this->admin()));

        $this->accounts->emergencyReady = false;
        $this->refusedWith('emergency_missing', fn () => AuthMode::switchTo($this->probe(), 'federated', $this->admin()));
        $this->accounts->emergencyReady = true;
        $this->accounts->emergencyCount = 1;   // zwei, nicht eines (NK1, #352)
        $this->refusedWith('emergency_missing', fn () => AuthMode::switchTo($this->probe(), 'federated', $this->admin()));
    }

    public function test_mixed_nur_wenn_das_modul_es_erlaubt(): void
    {
        $this->refusedWith('mixed_not_allowed', fn () => AuthMode::switchTo($this->probe(), 'mixed', $this->admin()));
        $this->refusedWith('unknown_mode', fn () => AuthMode::switchTo($this->probe(), 'offen', $this->admin()));
    }

    public function test_umschalten_mit_probe_sperrt_lokales_login_und_beendet_sitzungen(): void
    {
        Event::fake([AuthModeChanged::class]);
        $request = $this->probe();
        AuthMode::switchTo($request, 'federated', $this->admin());

        $this->assertSame('federated', AuthMode::current());
        $this->assertNull($request->session()->get(AuthMode::SESSION_PROBE), 'Probe nur einmal (Auflage 1)');
        $this->assertSame([self::ADMIN], $this->accounts->revokedExcept, 'Sitzungen sofort beendet (Entscheid 18.12.2026)');
        Event::assertDispatched(AuthModeChanged::class, fn (AuthModeChanged $e): bool => $e->from === 'local' && $e->to === 'federated'
            && $e->graceEndsAt?->equalTo(CarbonImmutable::parse('2027-01-17T03:00:00Z')) === true);
        $row = DB::table(AuthMode::TABLE)->first();
        $this->assertSame(['federated', 'gen', 'probe'], [$row?->mode, $row?->provider, $row?->reason]);

        $this->assertFalse(AuthMode::allowsLocal($this->admin(self::TEACHER)));
        $this->assertFalse(AuthMode::attemptLocal($this->admin(self::TEACHER), 'Passwort-0002'), 'normale Konten gesperrt');
        $this->assertFalse(AuthMode::attemptLocal($this->admin(self::EXTERNAL), 'Passwort-0004'), 'Externe nur in mixed');
        $this->assertFalse(AuthMode::attemptLocal(null, 'Passwort-0002'));
        $this->accounts->deactivated[] = self::EMERGENCY;
        $this->assertFalse(AuthMode::attemptLocal($this->admin(self::EMERGENCY), 'Passwort-0003'), 'gesperrt wie unbekannt');
        $this->accounts->deactivated = [];

        $changed = collect($this->events())->firstWhere('action', 'auth.mode_changed');
        $this->assertSame(['from' => 'local', 'to' => 'federated', 'provider' => 'gen'], $changed['details'] ?? null);
        $all = (string) json_encode(DB::table('security_events')->get());
        foreach (['sub-0001', 'Passwort'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    public function test_notfallkonto_meldet_sich_bei_ausfall_des_anbieters_an(): void
    {
        $this->switchToFederated();
        Event::fake([BreakGlassLogin::class]);
        Http::fake(fn () => throw new \RuntimeException('Anbieter nicht erreichbar'));

        $emergency = $this->admin(self::EMERGENCY);
        $this->assertTrue(AuthMode::attemptLocal($emergency, 'Passwort-0003'));
        $this->assertFalse(AuthMode::attemptLocal($emergency, 'falsch'));
        AuthMode::localLoginSucceeded($emergency);

        Event::assertDispatched(BreakGlassLogin::class, fn (BreakGlassLogin $e): bool => $e->accountId === self::EMERGENCY);
        $login = collect($this->events())->firstWhere('action', 'breakglass.login');
        $this->assertSame(self::EMERGENCY, $login['actor_id'] ?? null);
        AuthMode::localLoginSucceeded($this->admin(self::TEACHER));
        $this->assertCount(1, collect($this->events())->where('action', 'breakglass.login'));
    }

    public function test_zurueckschalten_mit_frischem_zweitem_faktor_ohne_anbieter(): void
    {
        $this->switchToFederated();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addHour());
        $request = $this->request();
        try {
            AuthMode::switchTo($request, 'local', $this->admin());
            $this->fail('ohne frischen zweiten Faktor abgewiesen');
        } catch (AuthModeRefused $e) {
            $this->assertSame('step_up_missing', $e->reason);
        }
        $this->assertSame('federated', AuthMode::current());

        StepUp::confirmed($request);
        AuthMode::switchTo($request, 'local', $this->admin());

        $this->assertSame('local', AuthMode::current());
        $this->assertTrue(AuthMode::allowsLocal($this->admin(self::TEACHER)));
        $this->assertNull(AuthMode::since());
        $this->assertSame('step_up', DB::table(AuthMode::TABLE)->orderByDesc('changed_at')->value('reason'));
    }

    public function test_mixed_laesst_externe_ohne_verwaltungsrecht_lokal_zu(): void
    {
        config()->set('eduksx.federation.mixed_allowed', true);
        AuthMode::switchTo($this->probe(), 'mixed', $this->admin());

        $this->assertTrue(AuthMode::attemptLocal($this->admin(self::EXTERNAL), 'Passwort-0004'));
        $this->assertFalse(AuthMode::attemptLocal($this->admin(self::EXTERNAL_ADMIN), 'Passwort-0005'), 'Auflage 4');
        $this->assertFalse(AuthMode::attemptLocal($this->admin(self::TEACHER), 'Passwort-0002'));
        $this->assertTrue(AuthMode::attemptLocal($this->admin(self::EMERGENCY), 'Passwort-0003'));
    }

    public function test_befehl_schaltet_nur_zurueck_auf_local(): void
    {
        $this->switchToFederated();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());

        $this->artisan('eduksx:anmeldemodus', ['modus' => 'federated', '--konto' => self::ADMIN])->assertFailed();
        $this->artisan('eduksx:anmeldemodus', ['modus' => 'local', '--konto' => self::ADMIN])->assertFailed();
        $this->twoPeople('eduksx:anmeldemodus', ['modus' => 'local', '--konto' => '0f1e2d3c-0000-4000-8000-0000000000ff', '--auftrag' => 'A-1'])->assertFailed()->run();
        $this->assertSame('federated', AuthMode::current());
        $this->twoPeople('eduksx:anmeldemodus', ['modus' => 'local', '--konto' => self::ADMIN, '--auftrag' => 'A-1'])->assertSuccessful()->run();

        $this->assertSame('local', AuthMode::current());
        $this->assertSame('command', DB::table(AuthMode::TABLE)->orderByDesc('changed_at')->value('reason'));
        $changed = collect($this->events())->where('action', 'auth.mode_changed')->last();
        $this->assertSame('console', DB::table('security_events')->where('action', 'auth.mode_changed')->orderByDesc('occurred_at')->value('actor_type'));
        $this->assertSame('command', $changed['reason'] ?? null);
    }

    public function test_uebergangsfrist_probelauf_und_deaktivierung_von_hand(): void
    {
        $this->switchToFederated();
        $this->assertTrue(AuthMode::inGrace());
        $this->assertSame([], AuthMode::deactivateUnlinked(true), 'während der Frist nie');
        $this->artisan('eduksx:anmeldemodus')->expectsOutput('Nicht verknüpfte Konten: 1')->doesntExpectOutput(self::TEACHER)->assertSuccessful();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-10T08:00:00Z'));
        Event::fake([FederationGraceEnding::class, UnlinkedAccountsDeactivated::class]);
        $this->assertTrue(AuthMode::remindIfDue());
        $this->assertFalse(AuthMode::remindIfDue(), 'nur einmal');
        Event::assertDispatched(FederationGraceEnding::class, fn (FederationGraceEnding $e): bool => $e->accountIds === [self::TEACHER]);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-18T08:00:00Z'));
        $this->assertFalse(AuthMode::remindIfDue());
        $this->artisan('eduksx:anmeldemodus', ['--deaktivieren' => true])->expectsOutput('Probelauf, würde deaktivieren: 1')->assertSuccessful();
        $this->assertSame([], $this->accounts->deactivated, 'Probelauf ändert nichts');

        $this->artisan('eduksx:anmeldemodus', ['--deaktivieren' => true, '--bestaetigt' => true])->expectsOutput('Deaktiviert: 1')->assertSuccessful();
        $this->assertSame([self::TEACHER], $this->accounts->deactivated, 'Notfallkonto, Externe und verknüpfte Konten bleiben');
        Event::assertDispatched(UnlinkedAccountsDeactivated::class);
        $this->assertSame(['count' => 1], collect($this->events())->firstWhere('action', 'auth.grace_ended')['details'] ?? null);
    }

    public function test_erinnerung_bei_kurzer_frist_sofort(): void
    {
        Event::fake([FederationGraceEnding::class]);
        $this->switchToFederated();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-09T08:00:00Z'));
        $this->assertFalse(AuthMode::remindIfDue(), 'mehr als 7 Tage vor Fristende');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-12T08:00:00Z'));
        $this->assertTrue(AuthMode::remindIfDue(), 'Zeitplan war ausgefallen: Erinnerung beim nächsten Lauf');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-18T08:00:00Z'));
        $this->assertFalse(AuthMode::remindIfDue(), 'nach Fristende nicht mehr');
        Event::assertDispatchedTimes(FederationGraceEnding::class, 1);
    }

    public function test_bereinigung_behaelt_den_laufenden_modus(): void
    {
        $this->switchToFederated();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(400));

        $this->assertSame(0, AuthMode::prune());
        $this->assertSame('federated', AuthMode::current());
        $this->assertNotNull(AuthMode::since());

        $request = $this->request();
        StepUp::confirmed($request);
        AuthMode::switchTo($request, 'local', $this->admin());
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(400));
        $this->assertSame(1, AuthMode::prune());
        $this->assertSame('local', AuthMode::current());
    }
}

/**
 * Kontomodell für die Tests: AccountResolver mit Moduswechsel.
 */
final class ModeTestAccounts implements AccountResolver, PasskeyEnforcementAccounts
{
    public bool $emergencyReady = true;

    public int $emergencyCount = 2;

    /** @var list<string> */
    public array $revokedExcept = [];

    /** @var list<string> */
    public array $deactivated = [];

    /** @param  list<array<string, mixed>>  $accounts */
    public function __construct(private array $accounts) {}

    /** @param  array<string, mixed>  $account */
    public function add(array $account): void
    {
        $this->accounts[] = $account;
    }

    public function find(string $accountId): ?Authenticatable
    {
        foreach ($this->accounts as $account) {
            if ($account['id'] === $accountId) {
                return new GenericUser($account);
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
        return in_array((string) $account->getAuthIdentifier(), $this->deactivated, true);
    }

    public function isPrivileged(Authenticatable $account): bool
    {
        return (bool) ($account->privileged ?? false);
    }

    public function verifyPassword(Authenticatable $account, string $password): bool
    {
        return isset($account->password) && hash_equals((string) $account->password, $password);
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
        return redirect('/start');
    }

    public function isEmergency(Authenticatable $account): bool
    {
        return (bool) ($account->emergency ?? false);
    }

    public function isExternal(Authenticatable $account): bool
    {
        return (bool) ($account->external ?? false);
    }

    public function emergencyAccountsReady(): bool
    {
        return $this->emergencyReady;
    }

    public function readyEmergencyAccounts(): int
    {
        return $this->emergencyCount;
    }

    public function revokeLocalSessions(Authenticatable $except): void
    {
        $this->revokedExcept[] = (string) $except->getAuthIdentifier();
    }

    public function activeAccountIds(): iterable
    {
        foreach ($this->accounts as $account) {
            yield (string) $account['id'];
        }
    }

    public function deactivate(string $accountId): void
    {
        $this->deactivated[] = $accountId;
    }
}
