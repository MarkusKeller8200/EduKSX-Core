<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\PlatformClaim;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Events\PlatformEventReceived;
use EduKSX\Core\Spec\InvalidSchemaData;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Testing\ReleasedState;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Plattformkontext: eigener Claim und eigener Sperrstand je Modul (docs/KONZEPT-ROLLEN.md «Plattformkontext», R45,
 * E61, E62; #148). Jeder Test nennt die Regel, die er belegt (R35).
 */
final class PlatformAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const SUB = '312845729384756201';

    private const TOKEN = 'test-token-nur-fuer-tests';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state', ['enabled' => true, 'local' => false, 'ident_url' => 'https://ident.example/', 'token' => self::TOKEN]);
        $app['config']->set('eduksx.access', self::manifest());
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17T22:31:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function ability(string $label, array $override = []): array
    {
        return [...[
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'class'],
            'label' => $label, 'context' => 'organization',
        ], ...$override];
    }

    /**
     * Passend zum Beispiel «plattformrolle» des Claims: Plattformrolle `editor`.
     *
     * @return array<string, mixed>
     */
    private static function manifest(): array
    {
        return [
            'schema' => 2,
            'mode' => 'hybrid',
            'abilities' => [
                'pupils.read' => self::ability('Lernende lesen'),
                'tenants.manage' => self::ability('Mandanten verwalten', [
                    'inheritable' => false, 'delegable' => false, 'category' => 'technical', 'expiry_required' => true,
                    'protection' => 'privileged', 'step_up' => true, 'scope_types' => [], 'context' => 'platform',
                ]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'editor' => ['tenants.manage']],
            'function_roles' => ['pedagogy.teacher' => ['reader']],
        ];
    }

    private static function claim(bool $secondFactor = true): PlatformClaim
    {
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/plattformrolle.json'), true, flags: JSON_THROW_ON_ERROR);
        $claims['iat'] = CarbonImmutable::now()->getTimestamp() - 10;
        $claims['exp'] = $claims['iat'] + 300;
        if ($secondFactor) {
            $claims['amr'] = ['mfa'];
            $claims['auth_time'] = $claims['iat'] - 60;
        }

        return PlatformClaim::read($claims, 'registry', 'registry', CarbonImmutable::now());
    }

    /**
     * Antwort des Abgleichs für die Plattform.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: int}>  $entries  [Art, Wirkung, ID, Version]
     * @return array<string, mixed>
     */
    private static function state(int $version, array $entries = [], string $configuration = '7'): array
    {
        return [
            'context' => 'platform',
            'module' => 'registry',
            'security_version' => $version,
            'configuration_version' => $configuration,
            'generated_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'complete' => true, 'released' => ReleasedState::of(),
            'entries' => array_map(fn (array $e): array => ['kind' => $e[0], 'effect' => $e[1], 'id' => $e[2], 'security_version' => $e[3], 'effective_at' => '2026-12-17T22:30:00Z'], $entries),
        ];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $changes  [Art, Wirkung, ID]
     * @return array<string, mixed>
     */
    private static function event(int $version, array $changes): array
    {
        return [
            'context' => 'platform',
            'module' => 'registry',
            'security_version' => $version,
            'changes' => array_map(fn (array $c): array => ['kind' => $c[0], 'effect' => $c[1], 'id' => $c[2]], $changes),
        ];
    }

    public function test_manifest_is_valid(): void
    {
        $this->assertSame([], AccessManifest::problems(self::manifest()));
        $this->assertTrue(AccessState::platformNeeded());
    }

    /** R45, E61, E62: Mit aktuellem Sperrstand der Plattform erlaubt die Plattformrolle das Recht der Plattform. */
    public function test_platform_role_is_allowed_with_current_state(): void
    {
        $this->assertTrue(AccessState::applyState(self::state(3)));

        $decision = AccessCheck::decidePlatform(self::claim(), 'tenants.manage');
        $this->assertTrue($decision->allowed);
        $this->assertSame(['p-4'], $decision->forLog()['assignments']);
    }

    /** E65, R7: Ohne frischen zweiten Faktor erhält eine Person kein Recht der Plattform. */
    public function test_person_needs_fresh_second_factor(): void
    {
        AccessState::applyState(self::state(3));

        $this->assertSame(AccessDecision::STEP_UP, AccessCheck::decidePlatform(self::claim(secondFactor: false), 'tenants.manage')->reason);
    }

    /** R45: Die Plattformrolle gilt nie für ein Recht einer Organisation. */
    public function test_platform_role_never_allows_organization_ability(): void
    {
        AccessState::applyState(self::state(3));

        $this->assertSame(AccessDecision::ORGANIZATION, AccessCheck::decidePlatform(self::claim(), 'pupils.read')->reason);
    }

    /** E62: Ohne Abgleich oder mit veraltetem Stand der Plattform werden alle Plattformrechte verweigert. */
    public function test_stale_platform_state_denies_everything(): void
    {
        $this->assertSame(AccessDecision::STALE, AccessCheck::decidePlatform(self::claim(), 'tenants.manage')->reason);

        AccessState::applyState(self::state(3));
        $this->assertTrue(AccessCheck::decidePlatform(self::claim(), 'tenants.manage')->allowed);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(AccessState::STALE_AFTER + 1));
        $this->assertSame(AccessDecision::STALE, AccessCheck::decidePlatform(self::claim(), 'tenants.manage')->reason);
    }

    /** E62: Der Stand der Organisation macht den Stand der Plattform nicht aktuell. */
    public function test_organization_state_does_not_refresh_platform_state(): void
    {
        AccessState::applyState(['organization_id' => self::ORG] + array_diff_key(self::state(3, configuration: '42'), ['context' => true]));

        $this->assertFalse(AccessState::isStale(self::ORG));
        $this->assertTrue(AccessState::isStale(AccessState::PLATFORM));
        $this->assertSame(AccessDecision::STALE, AccessCheck::decidePlatform(self::claim(), 'tenants.manage')->reason);
    }

    /** E62: Sperren der Plattform (Konto, Zuweisung, Modulrolle, Modul) wirken sofort auf die Plattformrechte. */
    public function test_platform_blocks_take_effect(): void
    {
        foreach ([['account', self::SUB], ['assignment', 'p-4'], ['role', 'editor'], ['module', 'registry']] as $index => [$kind, $id]) {
            AccessState::applyState(self::state(3 + 2 * $index));   // vollständiger Stand ohne die Sperre der vorigen Runde
            $this->assertTrue(AccessCheck::decidePlatform(self::claim(), 'tenants.manage')->allowed, $kind);

            $this->assertSame(AccessState::APPLIED, AccessState::applyEvent(self::event(4 + 2 * $index, [[$kind, 'locked', $id]])));
            $this->assertSame(AccessDecision::NO_PATH, AccessCheck::decidePlatform(self::claim(), 'tenants.manage')->reason, $kind);
            $this->assertTrue(AccessState::isBlocked(AccessState::PLATFORM, $kind, $id));
        }
    }

    /** E62: Die Sperre eines Kontos in einer Organisation sperrt seine Plattformrollen nicht, und umgekehrt. */
    public function test_blocks_stay_in_their_context(): void
    {
        AccessState::applyState(self::state(3));
        AccessState::applyEvent(['organization_id' => self::ORG, 'module' => 'registry', 'security_version' => 1, 'changes' => [['kind' => 'account', 'effect' => 'locked', 'id' => self::SUB]]]);

        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertTrue(AccessCheck::decidePlatform(self::claim(), 'tenants.manage')->allowed);

        AccessState::applyEvent(self::event(4, [['assignment', 'revoked', 'p-4']]));
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ASSIGNMENT, 'p-4'));
    }

    /** E56, E62: Weicht die Version im Claim von der Konfigurationsversion der Plattform ab, gilt das Token nicht. */
    public function test_configuration_version_of_platform_must_match(): void
    {
        AccessState::applyState(self::state(3, configuration: '8'));

        $this->assertSame([], AccessState::allowedPlatform(self::claim()));
        $this->assertSame(AccessDecision::NO_PATH, AccessCheck::decidePlatform(self::claim(), 'tenants.manage')->reason);
    }

    /** R34, E62: Meldung und Antwort, bei denen Kontext und Organisation nicht zusammenpassen, geben nichts frei. */
    public function test_context_and_organization_must_fit(): void
    {
        $this->assertSame(AccessState::INVALID, AccessState::applyEvent(['organization_id' => self::ORG] + self::event(1, [['account', 'locked', self::SUB]])));
        $this->assertSame(AccessState::INVALID, AccessState::applyEvent(['organization_id' => AccessState::PLATFORM, 'module' => 'registry', 'security_version' => 1, 'changes' => [['kind' => 'module', 'effect' => 'unlocked', 'id' => 'registry']]]));
        $this->assertNull(AccessState::securityVersion(AccessState::PLATFORM));
        $this->assertSame([], AccessState::organizations());

        try {
            AccessState::applyState(['organization_id' => AccessState::PLATFORM] + array_diff_key(self::state(3), ['context' => true]));
            $this->fail('Die Null-UUID wird als Organisation nie angenommen.');
        } catch (InvalidArgumentException|InvalidSchemaData) {
            $this->assertNull(AccessState::securityVersion(AccessState::PLATFORM));
        }
    }

    /** E62: Der Stand der Plattform zählt nicht als Organisation und fällt beim Löschen einer Organisation nicht weg. */
    public function test_platform_state_is_no_organization(): void
    {
        AccessState::applyState(self::state(3, [['assignment', 'locked', 'p-9', 3]]));
        AccessState::forgetOrganization(AccessState::PLATFORM);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(AccessState::PURGE_AFTER + 1));

        $this->assertSame(0, AccessState::purge());
        $this->assertSame([], AccessState::organizations());
        $this->assertSame(3, AccessState::securityVersion(AccessState::PLATFORM));
    }

    /** E52, E62: Core übernimmt die Meldung `ident.access.changed` mit `context: platform` über S4. */
    public function test_listens_to_platform_context_event(): void
    {
        AccessState::applyState(self::state(5));
        $event = new PlatformEventReceived('0193a1b2-1111-7000-8000-0000000000e1', AccessState::EVENT, 'https://ident.example', '2026-12-17T22:30:00Z', null, self::event(6, [['assignment', 'locked', 'p-4']]));
        Event::dispatch($event->eventName(), $event);

        $this->assertTrue(AccessState::isBlocked(AccessState::PLATFORM, AccessState::ASSIGNMENT, 'p-4'));
    }

    /** E62, S2: Der Abgleich holt den Stand der Plattform mit `context=platform`, ohne Organisation. */
    public function test_sync_fetches_platform_state(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::state(9, [['assignment', 'locked', 'p-4', 9]]))]);

        $this->assertTrue(AccessState::sync(AccessState::PLATFORM));
        $this->assertSame(9, AccessState::securityVersion(AccessState::PLATFORM));
        $this->assertFalse(AccessState::isStale(AccessState::PLATFORM));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://ident.example/api/v1/access/state?context=platform&released=1'
            && $request->hasHeader('Authorization', 'Bearer '.self::TOKEN));
    }

    /** R34, E62: Eine Antwort für eine Organisation gilt nie als Stand der Plattform. */
    public function test_sync_rejects_answer_of_an_organization(): void
    {
        Http::fake(['ident.example/*' => Http::response(['organization_id' => self::ORG] + array_diff_key(self::state(9), ['context' => true]))]);

        $this->assertFalse(AccessState::sync(AccessState::PLATFORM));
        $this->assertTrue(AccessState::isStale(AccessState::PLATFORM));
    }

    /** E62: Kennt das Manifest Rechte der Plattform, gleicht der Befehl auch den Stand der Plattform ab. */
    public function test_command_syncs_platform_state(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::state(9))]);

        $this->artisan('eduksx:zugriffsstand')->expectsOutputToContain('1 Stand/Stände abgeglichen, 0 misslungen.')->assertSuccessful();
        $this->assertFalse(AccessState::isStale(AccessState::PLATFORM));
        $this->artisan('eduksx:zugriffsstand', ['--status' => true])->expectsOutputToContain('Plattform: Version 9, aktuell')->assertSuccessful();
    }

    /** R45, F8: Das Gate eines Plattformrechts fragt nur den Claim der Plattform; ohne ihn oder mit Objekt verweigert es. */
    public function test_gate_uses_platform_claim(): void
    {
        AccessState::applyState(self::state(3));
        $user = new GenericUser(['id' => 1]);
        AccessGates::register(fn (mixed $user): null => null, fn (mixed $user): PlatformClaim => self::claim());

        $this->assertTrue(Gate::forUser($user)->allows('tenants.manage'));
        $this->assertFalse(Gate::forUser($user)->allows('tenants.manage', [['class' => ['class-3a']]]));
        $this->assertFalse(Gate::forUser($user)->allows('pupils.read'));
        $this->assertFalse(AccessGates::decide(fn (mixed $user): null => null, $user, 'tenants.manage')->allowed, 'ohne Claim der Plattform');
    }

    /** E105: Nur erlaubte Zugriffe mit fachlichen Rechten der Plattform tragen das Merkmal zum Zusammenfassen. */
    public function test_only_allowed_functional_access_is_marked_for_combining(): void
    {
        AccessState::applyState(self::state(3));
        $entries = [];
        AccessAudit::using(function (array $entry) use (&$entries): void {
            $entries[] = [$entry['reason'], $entry['combine'] ?? null];
        });
        AccessCheck::decidePlatform(self::claim(), 'tenants.manage');   // technisches Recht
        config(['eduksx.access.abilities' => [...self::manifest()['abilities'], 'tenants.manage' => [...self::manifest()['abilities']['tenants.manage'], 'category' => 'functional']]]);
        AccessState::applyState(self::state(4));
        AccessCheck::decidePlatform(self::claim(), 'tenants.manage');
        AccessCheck::decidePlatform(self::claim(secondFactor: false), 'tenants.manage');
        $this->assertSame([['allowed', null], ['allowed', true], ['step_up_required', null]], $entries);
    }

    /** F9: Die Null-UUID wird als Organisation nicht in den Abgleich aufgenommen. */
    public function test_nil_uuid_cannot_be_tracked(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AccessState::track(AccessState::PLATFORM);
    }

    /** E62, Datenminimierung: Ein Modul ohne Rechte der Plattform führt ihren Stand nicht und löscht einen alten. */
    public function test_module_without_platform_abilities_keeps_no_platform_state(): void
    {
        AccessState::applyState(self::state(3, [['account', 'locked', self::SUB, 3]]));
        config(['eduksx.access.mode' => 'organization']);
        $this->assertFalse(AccessState::platformNeeded());

        $this->assertSame(AccessState::IGNORED, AccessState::applyEvent(self::event(4, [['assignment', 'locked', 'p-4']])));
        $this->assertFalse(AccessState::isBlocked(AccessState::PLATFORM, AccessState::ASSIGNMENT, 'p-4'));
        $this->assertFalse(AccessState::sync(AccessState::PLATFORM));
        Http::assertNothingSent();

        $this->assertSame(2, AccessState::purge());
        $this->assertNull(AccessState::securityVersion(AccessState::PLATFORM));

        $this->expectException(InvalidArgumentException::class);
        AccessState::applyState(self::state(5));
    }

    /** E107 (#431), R45: Anzeigeprüfung im Plattformkontext ohne Eintrag; der zweite Faktor gilt als bestätigt, ein veralteter Stand nicht. */
    public function test_display_check_for_platform_rights_leaves_no_entry(): void
    {
        $log = 0;
        AccessAudit::using(function (array $entry) use (&$log): void {
            $log++;
        });
        $claim = self::claim(false);
        $this->actingAs(new GenericUser(['id' => 1]));
        AccessGates::register(fn (): ?RoleClaim => null, fn (): PlatformClaim => $claim);
        $this->assertFalse(AccessGates::shows('tenants.manage'), 'E62: ohne Sperrstand der Plattform');

        AccessState::applyState(self::state(5));
        $this->assertTrue(AccessGates::shows('tenants.manage'));
        $this->assertTrue(AccessGates::shows('tenants.manage', []), 'leere Liste heisst wie im Gate: kein Objekt');
        $this->assertFalse(AccessGates::shows('tenants.manage', ['class' => ['class-3a']]), 'R45: nie mit Geltungsbereichen');
        $this->assertFalse(AccessGates::shows('pupils.read', ['class' => ['class-3a']]), 'R45: der Claim der Plattform gilt nie in einer Organisation');
        config(['eduksx.access_state.enabled' => false]);
        $this->assertFalse(AccessGates::shows('tenants.manage'));
        config(['eduksx.access_state.enabled' => true]);
        $this->assertSame(0, $log);

        $this->assertFalse(Gate::allows('tenants.manage'), 'E65: Die Aktion verlangt den zweiten Faktor');
        $this->assertSame(1, $log);

        AccessGates::register(fn (): ?RoleClaim => null);
        $this->assertFalse(AccessGates::shows('tenants.manage'), 'ohne Quelle für den Claim der Plattform');
    }
}
