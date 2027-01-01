<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Access\LinkManagement;
use EduKSX\Core\Access\ListsModulePeople;
use EduKSX\Core\Access\ModuleRoles;
use EduKSX\Core\Access\RightsOverview;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\ManagesIdentityLinks;
use EduKSX\Core\Federation\OpenLogin;
use EduKSX\Core\Federation\ProviderFactor;
use EduKSX\Core\Http\Middleware\ResolveIdentClaims;
use EduKSX\Core\Http\Middleware\SessionTimeout;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Testing\FakeIdent;
use EduKSX\Core\Testing\ReleasedState;
use EduKSX\Core\Tests\Feature\Access\OverviewTexts;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * Token von Ident an die Zugriffsprüfung (#221; KONZEPT-ROLLEN «Claim und Entzug», R7, R18, R38, E56; Auflagen
 * P221-1 bis P221-14). Der Anbieter ist {@see FakeIdent}; alle Werte sind erfunden.
 */
final class IdentClaimsTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const SITE = [['site' => ['site-nord'], 'level' => ['cycle-3']]];

    private FakeIdent $ident;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.ident_url', 'https://ident.example');
        $app['config']->set('eduksx.federation.routes', true);
        $app['config']->set('eduksx.access', self::manifest());
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T15:00:00Z'));
        AccessAudit::using(function (array $entry): void {});
        $this->ident = FakeIdent::install(module: 'registry');
        $this->ident->subject = '312845729384756201';
        $this->ident->organization = self::ORG;
        $this->ident->version = '42';
        $this->ident->roles = ['registry' => [
            ['role' => 'reader', 'scopes' => ['site' => 'site-nord', 'level' => 'cycle-3'], 'inherited' => true, 'assignment' => 'a-23', 'source_role' => 'pedagogy.teacher'],
            ['role' => 'editor', 'scopes' => ['site' => 'site-nord', 'level' => 'cycle-3'], 'inherited' => false, 'assignment' => 'a-23', 'source_role' => 'pedagogy.teacher'],
        ]];
        Federation::accountsUsing(new IdentTestAccounts);
        AccessGates::registerFromRequest();
        self::state('42');
        Route::middleware(['web', ResolveIdentClaims::class])->get('/probe/{ability}', function (Request $request, string $ability) {
            $decision = AccessGates::decide(fn ($u) => $request->attributes->get(AccessGates::ROLE_CLAIM), Auth::user(), $ability, self::SITE[0]);

            return response()->json([
                'allowed' => Gate::allows($ability, self::SITE),
                'reason' => $decision->reason,
                'failure' => $request->attributes->get(IdentClaims::FAILURE),
            ]);
        });
        Route::middleware(['web', ResolveIdentClaims::class])->get('/merge', function (Request $request) {
            $decision = AccessGates::decide(fn ($u) => $request->attributes->get(AccessGates::ROLE_CLAIM), Auth::user(), 'pupils.merge', self::SITE[0]);

            return $decision->reason === AccessDecision::STEP_UP ? ResolveIdentClaims::stepUp($request) : response()->json(['allowed' => $decision->allowed]);
        });
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        putenv('EDUKSX_FEDERATION_IDENT_SECRET');
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        $ability = fn (string $label, array $override = []): array => [...[
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'level', 'class'], 'label' => $label,
        ], ...$override];

        return [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'pupils.read' => $ability('Lernende lesen'),
                'pupils.merge' => $ability('Lernende zusammenführen', ['inheritable' => false, 'protection' => 'privileged', 'step_up' => true]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'editor' => ['pupils.merge']],
            'function_roles' => ['pedagogy.teacher' => ['reader', 'editor']],
        ];
    }

    /** @param  list<array<string, mixed>>  $entries */
    private static function state(string $configuration, int $version = 1, array $entries = []): void
    {
        AccessState::applyState([
            'organization_id' => self::ORG,
            'module' => 'registry',
            'security_version' => $version,
            'configuration_version' => $configuration,
            'generated_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'complete' => true, 'released' => ReleasedState::of(),
            'entries' => $entries,
        ]);
    }

    private function login(): void
    {
        $location = (string) $this->get('/anmelden/extern/ident')->headers->get('Location');
        $this->get($this->ident->authorize($location))->assertRedirect('/start/17');
        $this->actingAs(new GenericUser(['id' => '17', 'remember_token' => null]));
    }

    /** @return array{allowed: bool, reason: string, failure: ?string} */
    private function probe(string $ability = 'pupils.read'): array
    {
        return $this->getJson('/probe/'.$ability)->assertOk()->json();
    }

    private static function cacheEntries(): int
    {
        $store = Cache::getStore();
        $storage = (fn () => $this->storage)->call($store);

        return count(array_filter(array_keys($storage), fn (string $k): bool => preg_match('/^eduksx\.ident_claims\.[0-9a-f]{64}$/', $k) === 1));
    }

    public function test_modul_braucht_fuer_die_gates_keinen_eigenen_code(): void
    {
        $this->login();

        $this->assertTrue($this->probe()['allowed']);
        $this->assertContains('offline_access', explode(' ', $this->ident->authorizations[0]['scope']));
    }

    public function test_sitzung_haelt_nur_den_griff_und_der_cache_nur_verschluesseltes(): void
    {
        $this->login();
        $session = json_encode(session()->all());
        $this->assertStringNotContainsString(self::ORG, $session);
        $this->assertStringNotContainsString($this->ident->subject, $session);
        $this->assertStringNotContainsString('fake-refresh-', $session);
        $this->assertSame(43, strlen((string) session(IdentClaims::SESSION)));
        $storage = json_encode((fn () => $this->storage)->call(Cache::getStore()));
        $this->assertStringNotContainsString('fake-refresh-', $storage);
        $this->assertStringNotContainsString(self::ORG, $storage);
        $this->assertStringNotContainsString('Schule Beispiel', $storage);
        $this->assertSame(1, self::cacheEntries());
    }

    /** VM22 k (#509): Erneuern auf Wunsch, obwohl das Token noch gilt; frühestens eine Minute nach der letzten Lieferung. */
    public function test_erneuern_auf_wunsch_hoechstens_einmal_je_minute(): void
    {
        $this->login();
        $results = [];
        Route::middleware(['web', ResolveIdentClaims::class])->get('/erneuern', function (Request $request) use (&$results) {
            $results[] = IdentClaims::refresh($request);

            return response()->json(['claim' => $request->attributes->get(AccessGates::ROLE_CLAIM) !== null]);
        });
        $this->get('/erneuern')->assertJson(['claim' => true]);
        $this->travel(61)->seconds();
        self::state('42');
        $this->get('/erneuern')->assertJson(['claim' => true]);
        $this->get('/erneuern')->assertJson(['claim' => true]);

        $this->assertSame([false, true, false], $results);
        $this->assertSame(1, $this->ident->refreshes);
    }

    /** VM22 k: Antwortet Ident mit 403, erneuert die Seite «Rollen vergeben» einmal und fragt genau einmal nochmals. */
    public function test_rollen_vergeben_fragt_nach_der_erneuerung_nochmals(): void
    {
        config(['eduksx.access_state.token' => 'dienst-token', 'eduksx.access.roles.lead' => ['pupils.read'], 'eduksx.access.assignable_roles' => ['lead'], 'eduksx.federation.ident_provider' => 'ident']);
        self::state('42', 2);
        $asked = 0;
        $allowedFrom = 2;
        Http::fake(['https://ident.example/*' => function () use (&$asked, &$allowedFrom) {
            return ++$asked < $allowedFrom ? Http::response('{}', 403) : Http::response(['organization' => self::ORG, 'people' => [], 'assignable_roles' => [], 'review_pending' => false,
                'limits' => ['earliest_end' => '2026-12-18', 'assign_until' => '2027-12-18', 'suspend_alone_until' => '2027-01-17', 'suspend_until' => '2027-03-18']]);
        }]);
        ModuleRoles::using(new class implements ListsModulePeople
        {
            public function people(string $organizationId, ?string $search, int $page): array
            {
                return ['people' => [], 'more' => false];
            }

            public function includes(string $organizationId, string $account): bool
            {
                return false;
            }
        });
        RightsOverview::using(new OverviewTexts);
        $this->beforeApplicationDestroyed(function (): void {
            ModuleRoles::using(null);
            RightsOverview::using(null);
        });
        Route::middleware(['web', ResolveIdentClaims::class])->get('/vergeben', fn (Request $request) => response()->json(ModuleRoles::people($request)));
        $this->login();

        $this->get('/vergeben')->assertJson(['problem' => 'not_possible']);   // eben erst geliefert: nicht erneuern
        $this->assertSame([1, 0], [$asked, $this->ident->refreshes]);
        [$asked, $allowedFrom] = [0, 2];
        $this->travel(61)->seconds();
        self::state('42', 2);
        $this->get('/vergeben')->assertJson(['problem' => null]);
        $this->assertSame([2, 1], [$asked, $this->ident->refreshes]);
        [$asked, $allowedFrom] = [0, 9];
        $this->travel(61)->seconds();
        self::state('42', 2);
        $this->get('/vergeben')->assertJson(['problem' => 'not_possible']);
        $this->assertSame([2, 2], [$asked, $this->ident->refreshes]);
    }

    /** VM21: Steht eine Rolle als Eintrag und als ausgesetzt im Token, gilt der Eintrag; gemeldet wird ohne Person und Rolle. */
    public function test_widerspruch_bei_ausgesetzten_rollen_wird_gemeldet(): void
    {
        Log::spy();
        $this->ident->suspended = [['role' => 'reader', 'since' => '2026-12-18', 'until' => '2027-01-15']];
        $this->login();

        $this->assertTrue($this->probe()['allowed']);
        Log::shouldHaveReceived('warning')->once()->with('eduksx.ident_claims.suspended_contradiction', ['module' => 'registry']);
    }

    public function test_abgelaufenes_token_wird_ohne_neue_anmeldung_erneuert(): void
    {
        $this->login();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(280));   // weniger als 30 s Restlaufzeit
        self::state('42');   // Abgleich aktuell

        $this->assertTrue($this->probe()['allowed']);
        $this->assertSame(1, $this->ident->refreshes);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(10));
        $this->assertTrue($this->probe()['allowed']);
        $this->assertSame(1, $this->ident->refreshes, 'das neue Token gilt wieder 5 Minuten');
    }

    public function test_gescheiterte_erneuerung_verweigert_und_loescht_den_zustand(): void
    {
        $this->login();
        $this->ident->revokeAll();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(301));
        self::state('42');

        $result = $this->probe();
        $this->assertFalse($result['allowed']);
        $this->assertSame('refresh_failed', $result['failure']);
        $this->assertNull(session(IdentClaims::SESSION));
        $this->assertSame(0, self::cacheEntries());
    }

    public function test_abweichende_konfigurationsversion_holt_ein_neues_token(): void
    {
        $this->login();
        self::state('43', 2);
        $this->ident->version = '43';

        $this->assertTrue($this->probe()['allowed']);
        $this->assertSame(1, $this->ident->refreshes);
    }

    public function test_bei_veraltetem_sperrstand_wird_nicht_erneuert(): void
    {
        $this->login();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(290));   // Stand älter als 2 Minuten

        $result = $this->probe();
        $this->assertSame(0, $this->ident->refreshes);
        $this->assertSame('state_stale', $result['failure']);
        $this->assertTrue($result['allowed'], 'übrige Rechte bis zum Ablauf des Tokens (R38)');

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(20));
        $this->assertFalse($this->probe()['allowed']);
    }

    public function test_token_fuer_ein_anderes_modul_gibt_keine_rechte(): void
    {
        $this->ident->roles['glossary'] = [['role' => 'reader', 'scopes' => ['site' => 'site-nord'], 'inherited' => true, 'assignment' => 'a-99', 'source_role' => 'pedagogy.teacher']];
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/anmelden');

        $this->assertNull(session(IdentClaims::SESSION));
    }

    public function test_token_ohne_rolle_meldet_nicht_an(): void
    {
        $roles = $this->ident->roles;
        $platform = ['version' => 'v1', 'actor' => 'person', 'modules' => ['registry' => []]];
        foreach ([[['registry' => []], null], [null, null], [[], $platform], [null, $platform]] as [$this->ident->roles, $this->ident->platform]) {
            $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))
                ->assertRedirect('/anmelden')->assertSessionHas(Federation::FAILURE, __('eduksx::auth.federation_organization_refused'));
        }
        $this->assertGuest();
        $this->assertCount(4, $this->ident->revoked);

        [$this->ident->roles, $this->ident->platform] = [$roles, null];
        config(['eduksx.access_state.ident_url' => null]);   // ohne Adresse von Ident gilt keine Rolle aus Ident (MX21)
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/anmelden');
    }

    /** Ident stellt ohne Rolle kein Token aus: Nochmals versuchen hilft nicht, die Meldung ist dieselbe wie ohne Rolle im Token (OA8, #504). */
    public function test_von_ident_abgelehnt_hat_eine_eigene_meldung(): void
    {
        foreach (['refused' => ['token_refused', 'federation_organization_refused'], 'down' => ['token_failed', 'federation_outage'], 'invalid_client' => ['token_failed', 'federation_failed']] as $mode => [$reason, $text]) {
            $this->ident->mode = $mode;
            $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))
                ->assertRedirect('/anmelden')->assertSessionHas(Federation::FAILURE, __('eduksx::auth.'.$text));
            $entry = DB::table(SecurityLog::table())->where('action', 'login.failed')->orderByDesc('id')->first();
            $this->assertNotNull($entry);
            $this->assertStringContainsString('"'.$reason.'"', (string) $entry->details);
        }
        $this->assertGuest();
    }

    /** AU3, #627: Fällt Ident aus, sagt die Anmeldeseite das und nennt die Stelle der Schule; kein Fehlversuch, kein Umweg. */
    public function test_ausfall_von_ident(): void
    {
        config(['eduksx.federation.support' => ' Informatik der Schule Beispiel ']);
        $text = __('eduksx::auth.federation_outage_contact', ['contact' => 'Informatik der Schule Beispiel']);
        $back = (string) $this->get('/anmelden/extern/ident')->headers->get('Location');
        parse_str((string) parse_url($back, PHP_URL_QUERY), $query);
        foreach (['temporarily_unavailable' => $text, 'server_error' => $text, 'access_denied' => __('eduksx::auth.federation_failed')] as $error => $expected) {
            $this->get('/anmelden/extern/ident');
            parse_str((string) parse_url((string) $this->get('/anmelden/extern/ident')->headers->get('Location'), PHP_URL_QUERY), $query);
            $this->get('/anmelden/extern/ident/rueck?'.http_build_query(['error' => $error, 'state' => $query['state']]))->assertRedirect('/anmelden')->assertSessionHas(Federation::FAILURE, $expected);
        }
        Cache::flush();
        Http::swap(new Factory);
        Http::fake(['*' => Http::failedConnection()]);
        $this->get('/anmelden/extern/ident')->assertRedirect('/anmelden')->assertSessionHas(Federation::FAILURE, $text)->assertSessionMissing(Federation::OTHER_ACCOUNT);
        $this->get('/anmelden/extern/ident')->assertRedirect('/anmelden')->assertSessionHas(Federation::FAILURE, $text);
        $this->assertGuest();
        $this->assertSame([], DB::table(SecurityLog::table())->whereIn('action', ['login.locked', 'login.password_failed'])->pluck('action')->all());
        foreach (['de', 'en', 'fr', 'it'] as $locale) {
            $this->assertStringContainsString('X', trans('eduksx::auth.federation_outage_contact', ['contact' => 'X'], $locale));
            $this->assertNotSame('eduksx::auth.federation_outage', trans('eduksx::auth.federation_outage', [], $locale));
        }
    }

    /** Nach einer Abweisung des Kontos führt ein Link zur Kontoauswahl; bei Ausfall und Einrichtungsfehler nicht (#508). */
    public function test_anderes_konto_nach_der_abweisung(): void
    {
        $login = fn (string $path = '/anmelden/extern/ident') => $this->get($this->ident->authorize((string) $this->get($path)->headers->get('Location')));
        $prompt = fn (): ?string => $this->ident->authorizations[array_key_last($this->ident->authorizations)]['prompt'] ?? null;
        foreach (['down', 'invalid_client'] as $mode) {
            $this->ident->mode = $mode;
            $login()->assertRedirect('/anmelden')->assertSessionMissing(Federation::OTHER_ACCOUNT);
        }
        $this->ident->mode = 'refused';
        $response = $login()->assertRedirect('/anmelden')->assertSessionHas(Federation::OTHER_ACCOUNT);
        $link = (string) session(Federation::OTHER_ACCOUNT);
        $this->assertStringEndsWith('/anmelden/extern/ident?konto=waehlen', $link);   // weder Konto noch Grund
        $this->assertNull($prompt());
        $response->assertRedirect('/anmelden');

        // ohne den Link bleibt die gewöhnliche Anmeldung ohne Rückfrage
        $login();
        $this->assertNull($prompt());
        $this->ident->mode = 'ok';
        $login($link);
        $this->assertSame('select_account', $prompt());
        $this->assertArrayNotHasKey('max_age', $this->ident->authorizations[array_key_last($this->ident->authorizations)]);
        $this->assertAuthenticated();
        // nur der eine Wert zählt
        $location = (string) $this->get('/anmelden/extern/ident?konto=anderes')->headers->get('Location');
        $this->assertStringNotContainsString('prompt=', $location);

        // eine angemeldete Person (z. B. beim Verknüpfen) erhält den Link nicht
        $this->ident->mode = 'refused';
        $login()->assertSessionHas(Federation::FAILURE)->assertSessionMissing(Federation::OTHER_ACCOUNT);
        // eine verlangte neue Anmeldung geht vor (#396)
        $this->withSession([Federation::SESSION_REAUTHENTICATE => 'ident']);
        $this->assertStringContainsString('prompt=login', (string) $this->get($link)->headers->get('Location'));
    }

    /** Dieselbe Hilfe in allen Fällen mit derselben Meldung (OA8), sonst verriete der Link den Grund. */
    public function test_anderes_konto_verraet_den_grund_nicht(): void
    {
        foreach (FederationFailed::REASONS as $reason) {
            $failed = FederationFailed::because($reason);
            $this->assertSame($failed->message() === __('eduksx::auth.federation_organization_refused'), $failed->refusesAccount(), $reason);
        }
    }

    public function test_widerspruechliche_organisation_wird_abgewiesen(): void
    {
        $other = ['id' => '0193a1b2-0000-7000-8000-00000000a002', 'name' => 'Zweite Schule'];
        foreach ([[$other], [], [['id' => self::ORG, 'name' => 'Schule Beispiel'], $other], 'x'] as $organizations) {
            $this->ident->extraClaims = ['eduksx_orgs' => $organizations];
            $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/anmelden');
        }
        $this->assertGuest();
    }

    public function test_nur_anmeldung_nimmt_das_token_ohne_rollen_und_uebernimmt_nie_rollen(): void
    {
        config(['eduksx.federation.login_only' => true, 'eduksx.access_state.ident_url' => null]);
        $roles = $this->ident->roles;
        // nie ein neues Konto, auch nicht mit einer Rolle im Token (OA4 c)
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/anmelden/extern/verknuepfen');
        $this->assertSame(0, DB::table('identity_links')->count());
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject), '17');
        foreach ([null, $roles] as $given) {
            $this->ident->roles = $given;
            $this->login();
            $this->assertNull(IdentClaims::organization(app('request'), 'ident'));
            $this->assertNull(IdentClaims::sessionOrganization(app('request')));
            $result = $this->probe();
            $this->assertFalse($result['allowed']);
            $this->assertNull($result['failure']);
        }

        // Rollen im erneuerten Token ändern nichts, die Sitzung läuft weiter
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(301));
        self::state('42');
        $this->ident->organization = '0193a1b2-0000-7000-8000-00000000a002';
        $this->assertNull($this->probe()['failure']);
        $this->assertSame(1, $this->ident->refreshes);
        $this->assertStringNotContainsString(self::ORG, DB::table(SecurityLog::table())->where('action', '<>', 'access.released_rights.applied')->get()->toJson(), 'die Sitzung ist an keine Organisation gebunden');
    }

    /** Form von Ident für eine Anwendung ohne Eintrag: leere Organisationen und ein leeres Objekt statt keiner Rollen. */
    public function test_leere_rollen_ohne_organisation_nur_bei_nur_anmeldung(): void
    {
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject), '17');
        $this->ident->extraClaims = ['eduksx_orgs' => [], 'eduksx_roles' => (object) []];
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/anmelden');
        config(['eduksx.federation.login_only' => true, 'eduksx.access_state.ident_url' => null]);
        $this->login();
        $this->assertFalse($this->probe()['allowed']);
    }

    public function test_gast_mit_verknuepftem_konto_meldet_sich_an(): void
    {
        $this->ident->actor = 'guest';
        $this->ident->extraClaims = ['sid' => 'sitzung-gast'];
        // ohne Verknüpfung nie ein neues Konto, auch nicht über provision() (GR5)
        $this->get($this->ident->authorize((string) $this->get('/anmelden/extern/ident')->headers->get('Location')))->assertRedirect('/anmelden/extern/verknuepfen');
        $this->assertSame(0, DB::table('identity_links')->count());
        IdentityLinks::link(new Identity('ident', FakeIdent::ISSUER, $this->ident->subject), '17');
        $this->login();
        $this->assertSame(self::ORG, IdentClaims::organization(app('request'), 'ident'));
    }

    /** KONZEPT-ANMELDUNG §4b OA9, #464. */
    public function test_organisation_der_sitzung_fuer_die_anzeige(): void
    {
        $this->assertNull(IdentClaims::sessionOrganization(Request::create('/')), 'ohne Sitzung');
        $this->login();
        $request = app('request');
        $this->assertSame(self::ORG, IdentClaims::sessionOrganization($request));
        $this->assertStringNotContainsString('Schule Beispiel', (string) json_encode(session()->all()), 'nie ein Name in der Sitzung');

        $person = Auth::user();
        Auth::setUser(new GenericUser(['id' => '99']));
        $this->assertNull(IdentClaims::sessionOrganization($request), 'andere Person');
        $this->assertNotNull($person);
        Auth::setUser($person);
        $this->assertSame(self::ORG, IdentClaims::sessionOrganization($request));
        IdentClaims::forget($request);
        $this->assertNull(IdentClaims::sessionOrganization($request), 'lokale Sitzung oder abgelaufener Zustand');
    }

    /** OA6, OA9, #524: Die Anzeige bleibt bis zur Erneuerung stehen; Rechte prüft weiterhin der Core. */
    public function test_organisation_fuer_die_anzeige_bleibt_bis_zur_erneuerung(): void
    {
        $this->login();
        $request = app('request');
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addHour());

        $this->assertSame(self::ORG, IdentClaims::sessionOrganization($request));
    }

    public function test_keine_organisation_nur_mit_plattformrollen(): void
    {
        $this->ident->roles = null;
        $this->ident->platform = ['version' => 'v1', 'actor' => 'person', 'modules' => ['registry' => [['role' => 'support', 'assignment' => 'p-1', 'valid_until' => '2027-01-31T00:00:00Z']]]];
        $this->login();

        $this->assertTrue(session()->has(IdentClaims::SESSION));
        $this->assertNull(IdentClaims::sessionOrganization(app('request')));
    }

    /** AB1, #524: Den Namen der Organisation kann nur das verschlüsselt aufbewahrte ID-Token enthalten, nie die Claims im Zustand. */
    public function test_name_der_organisation_steht_nicht_in_den_claims(): void
    {
        $this->login();
        $state = IdentClaims::take(app('request'));

        $this->assertNotNull($state);
        $this->assertArrayNotHasKey('eduksx_orgs', $state['claims']);
        unset($state['id_token']);
        $this->assertStringNotContainsString('Schule Beispiel', (string) json_encode($state));
    }

    public function test_erneuerung_mit_anderer_organisation_beendet_die_sitzung(): void
    {
        $this->login();
        $this->ident->organization = '0193a1b2-0000-7000-8000-00000000a002';
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(280));
        self::state('42');

        $response = $this->get('/probe/pupils.read')->assertRedirect('/anmelden')->assertSessionHas(Federation::FAILURE, __('eduksx::auth.federation_organization_changed'));
        $this->assertStringNotContainsString('0193a1b2', (string) json_encode(session()->all()).$response->getContent());
        $this->assertGuest();
        $this->assertSame(0, self::cacheEntries());
        $entry = DB::table(SecurityLog::table())->where('action', 'claims.discarded')->sole();
        $this->assertStringContainsString('organization_mismatch', (string) $entry->details);
        $this->assertNull($entry->organization_id);
        $this->assertStringNotContainsString('00000000a002', (string) json_encode($entry));
    }

    /** #573: Eine Einstiegsseite für Zugangslinks erscheint direkt, die Sitzung endet trotzdem. */
    public function test_einstiegsseite_wird_nach_dem_ende_der_sitzung_ohne_umleitung_ausgeliefert(): void
    {
        config(['eduksx.auth.entry_paths' => ['zugang']]);
        Route::middleware(['web', ResolveIdentClaims::class])->get('/zugang', fn () => auth()->guest() ? 'ohne Anmeldung' : 'angemeldet');
        $this->login();
        $this->ident->organization = '0193a1b2-0000-7000-8000-00000000a002';
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(280));
        self::state('42');

        $this->get('/zugang')->assertOk()->assertSee('ohne Anmeldung');
        $this->assertGuest();
        $this->assertSame(0, self::cacheEntries());
    }

    public function test_ende_der_sitzung_als_problem_json(): void
    {
        $this->login();
        $this->ident->organization = '0193a1b2-0000-7000-8000-00000000a002';
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(280));
        self::state('42');

        $this->getJson('/probe/pupils.read')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated')->assertJsonPath('detail', __('eduksx::auth.federation_organization_changed'));
    }

    public function test_recht_mit_step_up_verlangt_die_frische_bestaetigung(): void
    {
        $this->login();
        $this->assertSame(AccessDecision::STEP_UP, $this->probe('pupils.merge')['reason'], json_encode($this->probe('pupils.merge')));

        $this->get('/merge')->assertRedirect(route('eduksx.federation.step-up', ['provider' => 'ident']));
        $location = (string) $this->get('/anmelden/extern/ident/bestaetigen')->headers->get('Location');
        $query = $this->ident->authorizations;
        $this->ident->mfa = true;
        $callback = $this->ident->authorize($location);
        $this->assertSame(['login', '0'], [$this->ident->authorizations[1]['prompt'], $this->ident->authorizations[1]['max_age']]);
        $this->assertArrayNotHasKey('acr_values', $this->ident->authorizations[1]);
        $this->assertCount(1, $query);

        $this->get($callback)->assertRedirect('/merge');
        $this->assertTrue($this->probe('pupils.merge')['allowed']);
        $this->assertSame(1, self::cacheEntries(), 'neuer Griff, alter Eintrag gelöscht');
    }

    public function test_step_up_ohne_zweiten_faktor_bleibt_verweigert(): void
    {
        $this->login();
        $location = (string) $this->get('/anmelden/extern/ident/bestaetigen')->headers->get('Location');
        $this->get($this->ident->authorize($location))->assertRedirect(url('/'));   // angemeldet bleiben, zurück zur Bestätigung des Moduls (#353)

        $this->assertSame(AccessDecision::STEP_UP, $this->probe('pupils.merge')['reason']);
    }

    public function test_step_up_mit_fremdem_subjekt_beendet_die_sitzung(): void
    {
        $this->login();
        $location = (string) $this->get('/anmelden/extern/ident/bestaetigen')->headers->get('Location');
        $this->ident->mfa = true;
        $this->ident->subject = '999999999999999999';
        $this->get($this->ident->authorize($location))->assertRedirect('/anmelden');

        $this->assertNull(session(IdentClaims::SESSION));
        $this->assertSame(0, self::cacheEntries());
    }

    public function test_step_up_nur_mit_laufendem_zustand(): void
    {
        $this->actingAs(new GenericUser(['id' => '17', 'remember_token' => null]));
        $this->get('/anmelden/extern/ident/bestaetigen')->assertForbidden();
    }

    public function test_abmelden_loescht_den_zustand_und_widerruft_beim_anbieter(): void
    {
        $this->login();
        $this->post('/anmelden/extern/abmelden');

        $this->assertSame(0, self::cacheEntries());
        $this->assertCount(1, $this->ident->revoked);
        $this->assertStringStartsWith('fake-refresh-', $this->ident->revoked[0]);
    }

    /** #456, KONZEPT-ANMELDUNG §4c: Das Token geht nie über den Browser. */
    public function test_abmelden_beendet_die_sitzung_bei_ident_ohne_rueckfrage(): void
    {
        $this->login();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(20));   // Token längst abgelaufen
        $response = $this->post('/anmelden/extern/abmelden');

        $response->assertRedirect('/')->assertSessionHas('status', __('eduksx::auth.federation_logout_done'));
        $this->assertCount(1, $this->ident->endedSessions);
        $form = $this->ident->endedSessions[0];
        $this->assertStringStartsWith('eyJ', $form['id_token_hint']);
        $this->assertSame(['id_token_hint', 'client_id', 'post_logout_redirect_uri'], array_keys($form));
        $this->assertSame(0, self::cacheEntries());
        $this->assertStringNotContainsString($form['id_token_hint'], urldecode($response->headers.$response->getContent()));
    }

    public function test_abmelden_zeigt_den_weg_zu_ident_wenn_der_hinweis_nicht_gilt(): void
    {
        $this->login();
        $this->ident->acceptLogoutHint = false;
        $response = $this->post('/anmelden/extern/abmelden');

        $response->assertOk()->assertSee(__('eduksx::auth.federation_logout_hint'))->assertSee(FakeIdent::ISSUER.'/oidc/v1/end_session?client_id=', false)
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringNotContainsString('id_token_hint', (string) $response->getContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(0, self::cacheEntries());
    }

    public function test_abmelden_zeigt_den_weg_zu_ident_auch_wenn_ident_nicht_antwortet(): void
    {
        $this->login();
        Cache::flush();   // Zustand und Discovery weg
        $this->ident->mode = 'down';
        $this->post('/anmelden/extern/abmelden')->assertOk()->assertSee(FakeIdent::ISSUER.'/oidc/v1/end_session?client_id=', false);
    }

    /** #518: Nimmt Ident die Abmeldung nicht an, gelangt im selben Browser niemand ohne neue Anmeldung hinein. */
    public function test_nach_unvollstaendiger_abmeldung_neue_anmeldung(): void
    {
        $location = fn (): string => (string) $this->get('/anmelden/extern/ident')->headers->get('Location');
        $this->login();
        $this->post('/anmelden/extern/abmelden')->assertRedirect('/');
        $this->assertStringNotContainsString('prompt=login', $location(), 'bestätigt abgemeldet');

        $this->login();
        $this->ident->acceptLogoutHint = false;
        $this->post('/anmelden/extern/abmelden')->assertOk();
        $this->assertStringContainsString('prompt=login', $location());
        $this->assertStringContainsString('prompt=login', $location(), 'eine abgebrochene Anmeldung zählt nicht');
        // Ident nimmt trotzdem die offene Sitzung: abgewiesen, und die Vorgabe bleibt
        $this->ident->freshLogin = false;
        $this->ident->authTime = CarbonImmutable::now()->subHour()->getTimestamp();
        $this->get($this->ident->authorize($location()))->assertRedirect('/anmelden');
        $this->assertGuest();
        $this->assertStringContainsString('prompt=login', $location());
        $this->ident->freshLogin = true;
        $this->get($this->ident->authorize($location()));
        $this->assertAuthenticated();
        $this->assertStringNotContainsString('prompt=login', $location(), 'danach wie gewohnt');
    }

    /** #538: Endet die Sitzung ohne bestätigte Abmeldung, gelangt im selben Browser niemand ohne neue Anmeldung hinein. */
    public function test_nach_dem_ende_der_sitzung_neue_anmeldung(): void
    {
        $location = fn (): string => (string) $this->get('/anmelden/extern/ident')->headers->get('Location');
        $response = $this->get($this->ident->authorize($location()));
        $cookie = $response->getCookie(OpenLogin::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertSame('ident', $cookie->getValue());
        $this->assertTrue($cookie->isHttpOnly());
        $this->withCookie(OpenLogin::COOKIE, 'ident');
        $this->assertStringNotContainsString('prompt=login', $location(), 'die Sitzung läuft noch');

        $this->flushSession();   // weggeräumt, z. B. nach einer Pause über Nacht
        Auth::forgetGuards();
        $this->assertGuest();
        $this->assertStringContainsString('prompt=login', $location());
        $this->assertStringContainsString('prompt=login', $location(), 'eine abgebrochene Anmeldung zählt nicht');
        $this->get($this->ident->authorize($location()));
        $this->assertAuthenticated();
        $this->post('/anmelden/extern/abmelden')->assertRedirect('/')->assertCookieExpired(OpenLogin::COOKIE);
    }

    public function test_ablauf_der_sitzung_behaelt_den_vermerk_im_browser(): void
    {
        Route::middleware(['web', SessionTimeout::class])->get('/timeout', fn () => response('ok'));
        $this->login();
        $this->withCookie(OpenLogin::COOKIE, 'ident');
        $old = now()->subHours(9)->getTimestamp();
        Cookie::flushQueuedCookies();
        $this->withSession([SessionTimeout::STARTED => $old, SessionTimeout::SEEN => $old])->get('/timeout')->assertRedirect('/anmelden')->assertCookieMissing(OpenLogin::COOKIE);
        $this->assertGuest();
        $this->assertStringContainsString('prompt=login', (string) $this->get('/anmelden/extern/ident')->headers->get('Location'));
    }

    /** Bestätigt Ident die Abmeldung nicht, bleibt das Cookie. */
    public function test_unvollstaendige_abmeldung_behaelt_den_vermerk_im_browser(): void
    {
        $this->login();
        $this->ident->acceptLogoutHint = false;
        Cookie::flushQueuedCookies();
        $this->post('/anmelden/extern/abmelden')->assertOk()->assertCookieMissing(OpenLogin::COOKIE);
    }

    /** #538: Meldet sich danach jemand anderes lokal an, ist die Sitzung bei Ident trotzdem die der früheren Person. */
    public function test_vermerk_gilt_auch_in_einer_lokalen_sitzung(): void
    {
        $this->actingAs(new GenericUser(['id' => 18, 'remember_token' => '']))->withCookie(OpenLogin::COOKIE, 'ident');
        $this->assertStringContainsString('prompt=login', (string) $this->get('/anmelden/extern/ident')->headers->get('Location'));
    }

    /** #538: Nur Ident belegt eine neue Anmeldung sicher; andere und unbekannte Anbieter erhalten keinen Vermerk. */
    public function test_vermerk_im_browser_nur_fuer_ident(): void
    {
        config(['eduksx.federation.providers.gen' => ['kind' => 'generic', 'issuer' => 'https://gen.example', 'client_id' => 'client-1']]);
        $this->assertNotNull(Federation::provider('gen'));
        foreach (['gen', 'entfernt'] as $provider) {
            OpenLogin::remember($provider);
            $this->assertFalse(Cookie::hasQueued(OpenLogin::COOKIE));
            $this->assertFalse(OpenLogin::left(Request::create('/', cookies: [OpenLogin::COOKIE => $provider]), $provider));
        }
        $this->assertTrue(OpenLogin::left(Request::create('/', cookies: [OpenLogin::COOKIE => 'ident']), 'ident'));
        $this->assertFalse(OpenLogin::left(Request::create('/', cookies: [OpenLogin::COOKIE => 'gen']), 'ident'));
    }

    /** Auch wenn dazwischen jemand anderes angemeldet war und dessen Sitzung endet (#518). */
    public function test_vermerk_ueberdauert_eine_andere_sitzung(): void
    {
        $session = app('session.store');
        $session->put([Federation::SESSION_REAUTHENTICATE => 'ident', 'anderes' => 'weg']);
        Federation::invalidate($session);
        $this->assertSame('ident', $session->get(Federation::SESSION_REAUTHENTICATE));
        $this->assertNull($session->get('anderes'));
    }

    /** AB4: abgelaufene Zustände bleiben im Cache-Treiber `database` nicht liegen. */
    public function test_abgelaufene_zustaende_werden_geloescht(): void
    {
        Schema::create('cache', function (Blueprint $t): void {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->bigInteger('expiration');
        });
        Schema::create('cache_locks', function (Blueprint $t): void {
            $t->string('key')->primary();
            $t->string('owner');
            $t->bigInteger('expiration');
        });
        config()->set('cache.default', 'database');
        config()->set('cache.stores.database', ['driver' => 'database', 'table' => 'cache', 'connection' => null]);
        config()->set('session.lifetime', 720);
        Cache::put('modul', 'bleibt', 60);
        $this->login();
        $states = fn (): int => DB::table('cache')->where('key', 'like', '%eduksx.ident_claims.%')->count();
        $before = $states();
        $this->assertGreaterThan(0, $before);
        $this->assertSame(0, IdentClaims::prune());

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(IdentClaims::MAX_TTL + 1));
        $this->assertSame($before, IdentClaims::prune());
        $this->assertSame(0, $states());
        $this->assertSame(1, DB::table('cache')->where('key', 'like', '%modul')->count());
        Schema::drop('cache');
        Schema::drop('cache_locks');
    }

    public function test_ohne_kennung_der_sitzung_wird_kein_id_token_aufbewahrt(): void
    {
        $this->ident->sid = null;
        $this->login();
        $this->post('/anmelden/extern/abmelden')->assertOk()->assertSee(__('eduksx::auth.federation_logout_hint'));
        $this->assertSame([], $this->ident->endedSessions);
    }

    public function test_erneuerung_ersetzt_das_aufbewahrte_id_token(): void
    {
        $this->login();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(280));
        self::state('42');
        $this->probe();
        $this->assertSame(1, $this->ident->refreshes);
        $this->post('/anmelden/extern/abmelden');

        $claims = json_decode((string) base64_decode(strtr(explode('.', $this->ident->endedSessions[0]['id_token_hint'])[1], '-_', '+/')), true);
        $this->assertSame(CarbonImmutable::now()->getTimestamp(), $claims['iat']);
    }

    /** #453: Lösen beendet auch das Token beim Anbieter. */
    public function test_loesen_der_verknuepfung_widerruft_beim_anbieter(): void
    {
        $this->login();
        Federation::accountsUsing(new UnlinkingIdentAccounts);
        $request = Request::create('/');
        $request->setLaravelSession(app('session.store'));
        StepUp::confirmed($request);
        LinkManagement::unlinkOwn($request, 'ident');

        $this->assertSame(0, DB::table('identity_links')->count());
        $this->assertSame(0, self::cacheEntries());
        $this->assertCount(1, $this->ident->revoked);
        $this->assertStringStartsWith('fake-refresh-', $this->ident->revoked[0]);
    }

    public function test_andere_person_in_der_sitzung_erhaelt_die_claims_nicht(): void
    {
        $this->login();
        $this->actingAs(new GenericUser(['id' => '18', 'remember_token' => null]));

        $this->assertFalse($this->probe()['allowed']);
        $this->assertSame(0, self::cacheEntries());
    }

    public function test_loeschung_des_kontos_in_ident_loescht_den_zustand(): void
    {
        $this->login();
        IdentClaims::forgetSubject(FakeIdent::ISSUER, $this->ident->subject);

        $this->assertSame(0, self::cacheEntries());
        $this->assertFalse($this->probe()['allowed']);
    }

    public function test_gesperrtes_konto_im_sperrstand_loescht_den_zustand(): void
    {
        $this->login();
        self::state('42', 2, [['kind' => AccessState::ACCOUNT, 'effect' => 'locked', 'id' => $this->ident->subject, 'security_version' => 2, 'effective_at' => '2026-12-18T15:00:00Z']]);

        $result = $this->probe();
        $this->assertFalse($result['allowed']);
        $this->assertSame('account_locked', $result['failure']);
        $this->assertSame(0, self::cacheEntries());
    }

    public function test_amr_zaehlt_nur_mit_freigegebenem_zweiten_faktor(): void
    {
        config(['eduksx.federation.providers.ident.second_factor' => false]);
        $this->ident->mfa = true;
        $this->login();

        $claim = null;
        Route::middleware(['web', ResolveIdentClaims::class])->get('/claim', function (Request $request) use (&$claim) {
            $claim = $request->attributes->get(AccessGates::ROLE_CLAIM);

            return response('ok');
        });
        $this->get('/claim')->assertOk();
        $this->assertInstanceOf(RoleClaim::class, $claim);
        $this->assertFalse($claim->secondFactor);
    }

    /** @param  list<string>  $amr */
    #[DataProvider('anmeldungen')]
    public function test_step_up_nach_art_der_anmeldung(array $amr, bool $allowed): void
    {
        $this->login();
        $location = (string) $this->get('/anmelden/extern/ident/bestaetigen')->headers->get('Location');
        $this->ident->amr = $amr;
        $this->get($this->ident->authorize($location));

        $this->assertSame($allowed, $this->probe('pupils.merge')['allowed']);
    }

    /** @return array<string, array{0: list<string>, 1: bool}> */
    public static function anmeldungen(): array
    {
        return [
            'nur Passwort' => [['pwd'], false],
            'Passwort und TOTP' => [['pwd', 'otp', 'mfa'], true],
            'Passkey' => [['user', 'mfa'], true],
            'externer Anbieter allein' => [[], false],
        ];
    }

    public function test_nur_acr_belegt_keinen_zweiten_faktor(): void
    {
        $provider = Federation::provider('ident');
        $this->assertNotNull($provider);

        $this->assertFalse(ProviderFactor::proven($provider, ['acr' => 'mfa', 'amr' => ['pwd']]));
        $this->assertFalse(ProviderFactor::proven($provider, ['acr' => 'mfa']));
        $this->assertTrue(ProviderFactor::proven($provider, ['amr' => ['user', 'mfa']]));
    }

    public function test_zweiter_faktor_ueberlebt_die_erneuerung_ohne_rohwerte(): void
    {
        $this->ident->mfa = true;
        $this->login();
        $claim = null;
        Route::middleware(['web', ResolveIdentClaims::class])->get('/claim', function (Request $request) use (&$claim) {
            $claim = $request->attributes->get(AccessGates::ROLE_CLAIM);

            return response('ok');
        });
        $this->get('/claim')->assertOk();
        $this->assertTrue($claim?->secondFactor);
        $handle = (string) session(IdentClaims::SESSION);
        $state = (fn () => self::load($handle))->bindTo(null, IdentClaims::class)();
        $this->assertSame(['mfa'], $state['claims']['amr'] ?? null, 'nur das Ergebnis, nie `pwd` oder `otp` (FA3)');

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(280));
        self::state('42');
        $this->get('/claim')->assertOk();
        $this->assertSame(1, $this->ident->refreshes);
        $this->assertTrue($claim?->secondFactor);

        $this->ident->mfa = false;   // Erneuerung ohne Beleg: der Faktor gilt nicht weiter
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(280));
        self::state('42');
        $this->get('/claim')->assertOk();
        $this->assertFalse($claim?->secondFactor);
    }

    public function test_erneuerung_ohne_neues_refresh_token_behaelt_das_bisherige(): void
    {
        $this->login();
        $this->ident->rotate = false;
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(280));
        self::state('42');
        $this->assertTrue($this->probe()['allowed']);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(280));
        self::state('42');
        $this->assertTrue($this->probe()['allowed']);
        $this->assertSame(2, $this->ident->refreshes);
    }

    public function test_abweichende_version_erneuert_hoechstens_einmal_je_minute(): void
    {
        $this->login();
        self::state('43', 2);   // Ident liefert noch die alte Version 42

        $this->probe();
        $this->probe();
        $this->assertSame(1, $this->ident->refreshes);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(61));
        self::state('43', 2);
        $this->probe();
        $this->assertSame(2, $this->ident->refreshes);
    }

    public function test_step_up_widerruft_das_alte_refresh_token(): void
    {
        $this->login();
        $location = (string) $this->get('/anmelden/extern/ident/bestaetigen')->headers->get('Location');
        $this->ident->mfa = true;
        $this->get($this->ident->authorize($location))->assertRedirect();

        $this->assertCount(1, $this->ident->revoked);
        $this->assertSame(1, self::cacheEntries());
    }

    /** Refresh-Token im Zustand der laufenden Sitzung. */
    private static function heldRefresh(): ?string
    {
        $handle = (string) session(IdentClaims::SESSION);

        return (fn () => self::load($handle))->bindTo(null, IdentClaims::class)()['refresh'] ?? null;
    }

    /** #405: ohne zweiten Faktor wird nur das neue Token widerrufen, die Sitzung bleibt mit ihrem eigenen bestehen. */
    public function test_gescheiterte_bestaetigung_widerruft_nur_das_neue_refresh_token(): void
    {
        $this->login();
        $held = self::heldRefresh();
        $this->assertNotNull($held);
        $location = (string) $this->get('/anmelden/extern/ident/bestaetigen')->headers->get('Location');
        $this->get($this->ident->authorize($location))->assertRedirect(url('/'));

        $this->assertCount(1, $this->ident->revoked);
        $this->assertStringStartsWith('fake-refresh-', $this->ident->revoked[0]);
        $this->assertNotSame($held, $this->ident->revoked[0]);
        $this->assertSame($held, self::heldRefresh());

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(280));
        self::state('42');
        $this->assertTrue($this->probe()['allowed'], 'die laufende Sitzung lässt sich weiter erneuern');
        $this->assertSame(1, $this->ident->refreshes);
    }

    public function test_bestaetigung_mit_fremdem_subjekt_widerruft_beide_refresh_tokens(): void
    {
        $this->login();
        $held = self::heldRefresh();
        $location = (string) $this->get('/anmelden/extern/ident/bestaetigen')->headers->get('Location');
        $this->ident->mfa = true;
        $this->ident->subject = '999999999999999999';
        $this->get($this->ident->authorize($location));

        $this->assertCount(2, array_unique($this->ident->revoked));
        $this->assertContains($held, $this->ident->revoked);
    }

    public function test_abgewiesenes_id_token_widerruft_das_neue_refresh_token(): void
    {
        $this->login();
        $held = self::heldRefresh();
        $location = (string) $this->get('/anmelden/extern/ident/bestaetigen')->headers->get('Location');
        $this->ident->lifetime = -3600;
        $this->get($this->ident->authorize($location))->assertRedirect(url('/'));

        $this->assertCount(1, $this->ident->revoked);
        $this->assertSame($held, self::heldRefresh());
    }

    public function test_abgewiesene_anmeldung_widerruft_das_refresh_token(): void
    {
        Federation::accountsUsing(new IdentTestAccounts(locked: true));
        $location = (string) $this->get('/anmelden/extern/ident')->headers->get('Location');
        $this->get($this->ident->authorize($location));

        $this->assertNull(session(IdentClaims::SESSION));
        $this->assertCount(1, $this->ident->revoked);
    }

    public function test_erneuerung_mit_fremder_organisation_widerruft_auch_das_rotierte_token(): void
    {
        $this->login();
        $held = self::heldRefresh();
        $this->ident->organization = '0193a1b2-0000-7000-8000-00000000a002';
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(280));
        self::state('42');
        $this->getJson('/probe/pupils.read')->assertUnauthorized();

        $this->assertCount(2, array_unique($this->ident->revoked));
        $this->assertContains($held, $this->ident->revoked);
    }

    /** Führt den Schritt aus, sobald der Anbieter auf die Erneuerung geantwortet hat (gleichzeitige zweite Anfrage). */
    private function duringRenewal(\Closure $step): void
    {
        $done = false;
        Event::listen(ResponseReceived::class, function (ResponseReceived $event) use ($step, &$done): void {
            if (! $done && str_contains($event->request->body(), 'grant_type=refresh_token')) {
                $done = true;
                $step();
            }
        });
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(280));
        self::state('42');
    }

    /** Zweite Anfrage derselben Sitzung (gleicher Griff). */
    private static function parallelRequest(): Request
    {
        $session = new Store('parallel', new ArraySessionHandler(10));
        $session->put(IdentClaims::SESSION, session(IdentClaims::SESSION));
        $request = Request::create('/parallel');
        $request->setLaravelSession($session);

        return $request;
    }

    /** #409: Der gelöschte Zustand entsteht nicht neu, das eben ausgestellte Token wird widerrufen. */
    public function test_abmelden_waehrend_der_erneuerung_legt_den_zustand_nicht_neu_an(): void
    {
        $this->login();
        $held = self::heldRefresh();
        $parallel = self::parallelRequest();
        $this->duringRenewal(fn () => IdentClaims::forget($parallel));

        $this->assertFalse($this->probe()['allowed']);
        $this->assertSame(1, $this->ident->refreshes);
        $this->assertSame(0, self::cacheEntries());
        $this->assertNull(session(IdentClaims::SESSION));
        $this->assertCount(2, array_unique($this->ident->revoked));
        $this->assertContains($held, $this->ident->revoked);
    }

    /** #409: Das Abmelden fällt genau zwischen Prüfung und Speichern; die Löschmarke räumt auf. */
    public function test_abmelden_unmittelbar_vor_dem_speichern_der_erneuerung(): void
    {
        $this->login();
        $parallel = self::parallelRequest();
        $key = (fn (string $handle): string => self::key($handle))->bindTo(null, IdentClaims::class)((string) session(IdentClaims::SESSION));
        $renewed = false;
        $this->duringRenewal(function () use (&$renewed): void {
            $renewed = true;
        });
        Event::listen(WritingKey::class, function (WritingKey $event) use ($key, $parallel, &$renewed): void {
            if ($renewed && $event->key === $key) {
                $renewed = false;
                IdentClaims::forget($parallel);
            }
        });

        $this->assertFalse($this->probe()['allowed']);
        $this->assertFalse($renewed, 'das Abmelden lief vor dem Speichern');
        $this->assertSame(0, self::cacheEntries());
        $this->assertCount(2, array_unique($this->ident->revoked));
    }

    public function test_loeschung_des_kontos_waehrend_der_erneuerung_widerruft_das_neue_token(): void
    {
        $this->login();
        $this->duringRenewal(fn () => IdentClaims::forgetSubject(FakeIdent::ISSUER, $this->ident->subject));

        $this->assertFalse($this->probe()['allowed']);
        $this->assertSame(0, self::cacheEntries());
        $this->assertCount(1, $this->ident->revoked, 'das bisherige Token ist ohne Griff nicht lesbar; Ident macht es ungültig');
    }

    public function test_anmeldung_ohne_id_token_widerruft_das_refresh_token(): void
    {
        $this->ident->mode = 'no_id_token';
        $location = (string) $this->get('/anmelden/extern/ident')->headers->get('Location');
        $this->get($this->ident->authorize($location));

        $this->assertNull(session(IdentClaims::SESSION));
        $this->assertCount(1, $this->ident->revoked);
    }

    public function test_bestaetigung_ohne_id_token_behaelt_das_token_der_sitzung(): void
    {
        $this->login();
        $held = self::heldRefresh();
        $location = (string) $this->get('/anmelden/extern/ident/bestaetigen')->headers->get('Location');
        $this->ident->mode = 'no_id_token';
        $this->get($this->ident->authorize($location))->assertRedirect(url('/'));

        $this->assertCount(1, $this->ident->revoked);
        $this->assertNotSame($held, $this->ident->revoked[0]);
        $this->assertSame($held, self::heldRefresh());
    }

    public function test_erneuerung_ohne_id_token_widerruft_beide_refresh_tokens(): void
    {
        $this->login();
        $held = self::heldRefresh();
        $this->ident->mode = 'no_id_token';
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(280));
        self::state('42');

        $this->assertFalse($this->probe()['allowed']);
        $this->assertCount(2, array_unique($this->ident->revoked));
        $this->assertContains($held, $this->ident->revoked);
    }

    public function test_unerwarteter_fehler_in_der_bestaetigung_widerruft_das_neue_token(): void
    {
        $this->login();
        $held = self::heldRefresh();
        $location = (string) $this->get('/anmelden/extern/ident/bestaetigen')->headers->get('Location');
        $this->ident->mfa = true;
        $callback = $this->ident->authorize($location);
        Event::listen(WritingKey::class, function (WritingKey $event): void {
            if (preg_match('/ident_claims\.[0-9a-f]{64}$/', $event->key) === 1) {
                throw new \RuntimeException('Cache nicht erreichbar');
            }
        });
        $this->get($callback)->assertStatus(500);

        $this->assertCount(2, array_unique($this->ident->revoked), 'das neue Token und das der bisherigen Sitzung');
        $this->assertContains($held, $this->ident->revoked);
        $this->assertSame(0, self::cacheEntries());
    }

    public function test_fehler_beim_speichern_der_erneuerung_widerruft_das_neue_token(): void
    {
        $this->login();
        $held = self::heldRefresh();
        $this->duringRenewal(function (): void {
            Event::listen(WritingKey::class, function (WritingKey $event): void {
                if (preg_match('/ident_claims\.[0-9a-f]{64}$/', $event->key) === 1) {
                    throw new \RuntimeException('Cache nicht erreichbar');
                }
            });
        });
        $this->getJson('/probe/pupils.read')->assertStatus(500);

        $this->assertCount(1, $this->ident->revoked);
        $this->assertNotSame($held, $this->ident->revoked[0]);
    }

    public function test_erfolgreiche_anmeldung_widerruft_nichts(): void
    {
        $this->login();

        $this->assertSame([], $this->ident->revoked);
    }

    public function test_loeschung_der_organisation_in_ident_loescht_den_zustand(): void
    {
        $this->login();
        IdentClaims::forgetOrganization(self::ORG);

        $this->assertSame(0, self::cacheEntries());
        $this->assertFalse($this->probe()['allowed']);
    }

    public function test_ablauf_der_sitzung_loescht_den_zustand(): void
    {
        Route::middleware(['web', SessionTimeout::class])->get('/timeout', fn () => response('ok'));
        $this->login();
        $old = CarbonImmutable::now()->subHours(9)->getTimestamp();   // Leerlauf über 8 Stunden
        $this->withSession([SessionTimeout::STARTED => $old, SessionTimeout::SEEN => $old])->get('/timeout');

        $this->assertSame(0, self::cacheEntries());
        $this->assertCount(1, $this->ident->revoked);
    }

    public function test_protokoll_und_sitzung_ohne_token_und_subjekt(): void
    {
        Log::spy();
        $this->login();
        $this->ident->revokeAll();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(301));
        self::state('42');
        $this->probe();

        Log::shouldNotHaveReceived('error');
        $session = json_encode(session()->all());
        $this->assertStringNotContainsString('fake-refresh-', $session);
        $this->assertStringNotContainsString($this->ident->subject, $session);
    }

    public function test_hoechstens_ein_anbieter_der_art_ident(): void
    {
        config(['eduksx.federation.providers.zweit' => ['kind' => 'ident', 'issuer' => 'https://ident2.eduksx.invalid', 'client_id' => 'c2']]);

        $this->expectException(\InvalidArgumentException::class);
        Federation::provider('ident');
    }

    public function test_ident_provider_muss_auf_den_anbieter_der_art_ident_zeigen(): void
    {
        config(['eduksx.federation.ident_provider' => 'anderer']);

        $this->expectException(\InvalidArgumentException::class);
        Federation::providers();
    }

    public function test_test_anbieter_in_produktion_abgewiesen(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        try {
            $this->expectException(\InvalidArgumentException::class);
            Federation::provider('ident');
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }
}

/** Kontomodell für die Tests: meldet über den Guard an. */
class IdentTestAccounts implements AccountResolver
{
    public function __construct(private readonly bool $locked = false) {}

    public function find(string $accountId): ?Authenticatable
    {
        return new GenericUser(['id' => $accountId, 'remember_token' => null]);
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        return null;
    }

    public function isLocked(Authenticatable $account): bool
    {
        return $this->locked;
    }

    public function isPrivileged(Authenticatable $account): bool
    {
        return false;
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
        return new GenericUser(['id' => '17', 'remember_token' => null]);
    }

    public function login(Request $request, Authenticatable $account, Identity $identity): Response
    {
        Auth::guard()->setUser($account);

        return redirect('/start/'.$account->getAuthIdentifier());
    }
}

final class UnlinkingIdentAccounts extends IdentTestAccounts implements ManagesIdentityLinks
{
    public function hasOtherLogin(Authenticatable $account, string $provider): bool
    {
        return true;
    }

    public function mayManageLinks(Authenticatable $manager, Authenticatable $account): bool
    {
        return false;
    }

    public function endingLink(string $accountId, string $provider): void {}

    public function linkChanged(Authenticatable $account, string $provider, string $change): void {}
}
