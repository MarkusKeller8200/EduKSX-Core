<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessOrigin;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;

/**
 * Herkunft einer Zuweisung mit kurzem Zwischenspeicher (docs/KONZEPT-ROLLEN.md «Abgrenzung Ident und Core», E53;
 * #148, #159). Jeder Test nennt die Regel, die er belegt (R35).
 */
final class AccessOriginTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const TOKEN = 'test-token-nur-fuer-tests';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('eduksx.access_state', ['enabled' => true, 'local' => false, 'ident_url' => 'https://ident.example/', 'token' => self::TOKEN]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17T22:31:00Z'));
        Http::preventStrayRequests();
        Cache::flush();
        self::state(5);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * Claim aus dem Beispiel «zwei-zuweisungen»: Zuweisungen a-17 und a-23, Konfigurationsversion 42.
     *
     * @param  array<string, mixed>  $override
     */
    private static function claim(array $override = []): RoleClaim
    {
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/zwei-zuweisungen.json'), true, flags: JSON_THROW_ON_ERROR);
        $claims['iat'] = CarbonImmutable::now()->getTimestamp() - 10;
        $claims['exp'] = $claims['iat'] + 300;
        $claims = [...$claims, ...$override];

        return RoleClaim::read($claims, 'registry', self::ORG, 'registry', CarbonImmutable::now());
    }

    /**
     * Herkunft aus dem Beispiel «klassenlehrperson», für die Zuweisung des Claims.
     *
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function origin(string $assignment = 'a-17', array $override = []): array
    {
        $origin = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/access-assignment/valid/klassenlehrperson.json'), true, flags: JSON_THROW_ON_ERROR);

        return [...$origin, 'assignment' => $assignment, ...$override];
    }

    private static function key(string $assignment): string
    {
        return (string) (new ReflectionMethod(AccessOrigin::class, 'key'))->invoke(null, self::claim(), $assignment);
    }

    /** Aktueller, vollständiger Sperrstand der Organisation ohne Einträge. */
    private static function state(int $version, string $configuration = '42'): void
    {
        AccessState::applyState([
            'organization_id' => self::ORG,
            'module' => 'registry',
            'security_version' => $version,
            'configuration_version' => $configuration,
            'generated_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'complete' => true,
            'entries' => [],
        ]);
    }

    /** E53, S2: Die Geltungsbereiche kommen von Ident und werden kurz vorgehalten, nicht bei jedem Zugriff neu geholt. */
    public function test_scopes_are_fetched_once_and_kept(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin())]);

        $this->assertSame(['site' => 'site-nord', 'class' => 'class-3a'], AccessOrigin::scopes(self::claim(), 'a-17'));
        $this->assertSame(['site' => 'site-nord', 'class' => 'class-3a'], AccessOrigin::scopes(self::claim(), 'a-17'));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://ident.example/api/v1/access/assignments/a-17?organization_id='.self::ORG);

        AccessOrigin::forget(self::claim(), 'a-17');
        $this->assertNotNull(AccessOrigin::scopes(self::claim(), 'a-17'));
        Http::assertSentCount(2);
    }

    /** E53, Datenminimierung: Die ganze Herkunft wird nie vorgehalten; jeder Abruf geht an Ident und steht dort im Protokoll. */
    public function test_whole_origin_is_always_fresh(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin())]);

        $origin = AccessOrigin::of(self::claim(), 'a-17');
        $this->assertNotNull($origin);
        $this->assertSame('pedagogy.class_teacher', $origin['function_role']);
        $this->assertNotNull(AccessOrigin::of(self::claim(), 'a-17'));
        Http::assertSentCount(2);
    }

    /** Datenminimierung: Vorgehalten wird nur, was die Geltungsbereiche und ihre erneute Prüfung brauchen. */
    public function test_only_an_excerpt_is_kept(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin())]);
        $this->assertNotNull(AccessOrigin::scopes(self::claim(), 'a-17'));

        $raw = (string) Cache::get(self::key('a-17'));
        $this->assertStringNotContainsString('class-3a', $raw);
        $kept = json_decode(Crypt::decryptString($raw), true);
        $this->assertIsArray($kept);
        $this->assertSame(['actor', 'configuration_version', 'scopes', 'state', 'valid_from', 'valid_until'], collect($kept)->keys()->sort()->values()->all());
    }

    /** E53, E56: Jeder Treffer wird erneut gegen den Claim geprüft; passt er nicht, wird er verworfen und neu geholt. */
    public function test_kept_scopes_are_checked_again(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin())]);
        $this->assertNotNull(AccessOrigin::scopes(self::claim(), 'a-17'));
        $kept = (array) json_decode(Crypt::decryptString((string) Cache::get(self::key('a-17'))), true);

        foreach ([['configuration_version' => '41'], ['state' => 'suspended'], ['valid_until' => '2026-12-17T22:30:00Z'], ['actor' => ['type' => 'person', 'subject' => '999999999999999999']]] as $n => $change) {
            Cache::put(self::key('a-17'), Crypt::encryptString((string) json_encode([...$kept, ...$change, 'scopes' => ['class' => 'class-9z']])), 60);
            $this->assertSame(['site' => 'site-nord', 'class' => 'class-3a'], AccessOrigin::scopes(self::claim(), 'a-17'), "Fall {$n}");
            Http::assertSentCount($n + 2);
        }
    }

    /** E53: Der Schlüssel trennt nach Modul und Konfigurationsversion; ein anderer Stand trifft den Eintrag nicht. */
    public function test_key_separates_module_and_version(): void
    {
        $key = self::key('a-17');
        config(['eduksx.module' => 'glossary']);
        $this->assertNotSame($key, self::key('a-17'));
        $this->assertNotSame(self::key('a-17'), self::key('a-23'));
        $this->assertStringNotContainsString('a-17', $key);
        $this->assertStringNotContainsString(self::ORG, $key);
    }

    /** E53, R38: Eine Sperre aus dem Sperrstand geht immer vor, auch wenn die Geltungsbereiche noch vorgehalten sind. */
    public function test_block_wins_over_kept_scopes(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin())]);
        $this->assertNotNull(AccessOrigin::scopes(self::claim(), 'a-17'));

        AccessState::applyEvent(['organization_id' => self::ORG, 'module' => 'registry', 'security_version' => 6, 'changes' => [['kind' => 'assignment', 'effect' => 'locked', 'id' => 'a-17']]]);

        $this->assertNull(AccessOrigin::of(self::claim(), 'a-17'));
        $this->assertNull(AccessOrigin::scopes(self::claim(), 'a-17'));
        Http::assertSentCount(1);
    }

    /** R38, E66: Ist der Sperrstand veraltet, gibt es keine Herkunft, auch keine vorgehaltene; Ident wird nicht gefragt. */
    public function test_no_origin_with_stale_state(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin())]);
        $claim = self::claim();
        $this->assertNotNull(AccessOrigin::scopes($claim, 'a-17'));

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(200));
        $this->assertTrue(AccessState::isStale(self::ORG));
        $this->assertNull(AccessOrigin::scopes($claim, 'a-17'));
        $this->assertNull(AccessOrigin::of($claim, 'a-17'));
        Http::assertSentCount(1);
    }

    /** E53, R18: Nach Ablauf des Tokens gibt es keine Herkunft mehr; es wird auch nichts mehr geholt. */
    public function test_origin_ends_with_the_token(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin())]);
        $claim = self::claim();
        $this->assertNotNull(AccessOrigin::scopes($claim, 'a-17'));

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(RoleClaim::MAX_LIFETIME));
        self::state(6);
        $this->assertNull(AccessOrigin::scopes($claim, 'a-17'));
        $this->assertNull(AccessOrigin::of($claim, 'a-17'));
        Http::assertSentCount(1);
    }

    /** E53: Vorgehalten wird höchstens bis zum Ende der Zuweisung; eine abgelaufene oder noch nicht gültige Herkunft gilt nicht. */
    public function test_origin_respects_the_validity_of_the_assignment(): void
    {
        Http::fake(['ident.example/*' => Http::sequence()
            ->push(self::origin('a-17', ['valid_until' => '2026-12-17T22:30:00Z']))
            ->push(self::origin('a-17', ['valid_from' => '2026-12-18T00:00:00Z']))
            ->push(self::origin('a-17', ['valid_until' => '2026-12-17T22:32:00Z']))
            ->push(self::origin())]);

        $this->assertNull(AccessOrigin::scopes(self::claim(), 'a-17'), 'abgelaufen');
        $this->assertNull(AccessOrigin::scopes(self::claim(), 'a-17'), 'noch nicht gültig');
        $this->assertNotNull(AccessOrigin::scopes(self::claim(), 'a-17'));

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(90));
        self::state(6);
        $this->assertNotNull(AccessOrigin::scopes(self::claim(), 'a-17'), 'nach dem Ende der Zuweisung neu geholt');
        Http::assertSentCount(4);
    }

    /** E57, E60: Bei Gästen nennt die Herkunft die Gastsitzung; sie muss zur Sitzung des Tokens passen. */
    public function test_guest_origin_fits_the_guest_session(): void
    {
        $roles = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/zwei-zuweisungen.json'), true, flags: JSON_THROW_ON_ERROR)['eduksx_roles'];
        $guest = self::claim(['eduksx_roles' => [...$roles, 'actor' => 'guest'], 'sid' => 's-9']);
        Http::fake(['ident.example/*' => Http::sequence()
            ->push(self::origin('a-17', ['actor' => ['type' => 'guest', 'subject' => 's-8']]))
            ->push(self::origin('a-17', ['actor' => ['type' => 'person', 'subject' => $guest->subject]]))
            ->push(self::origin('a-17', ['actor' => ['type' => 'guest', 'subject' => 's-9']]))]);

        $this->assertNull(AccessOrigin::scopes($guest, 'a-17'), 'andere Gastsitzung');
        $this->assertNull(AccessOrigin::scopes($guest, 'a-17'), 'andere Art des Akteurs');
        $this->assertNotNull(AccessOrigin::scopes($guest, 'a-17'));
    }

    /** R22, R34: Nur Zuweisungen aus dem Claim; für andere wird Ident gar nicht gefragt. */
    public function test_only_assignments_of_the_claim(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin('a-99'))]);

        $this->assertNull(AccessOrigin::of(self::claim(), 'a-99'));
        $this->assertNull(AccessOrigin::scopes(self::claim(), 'a-99'));
        Http::assertNothingSent();
    }

    /** R34, E56: Eine Herkunft für ein anderes Konto, mit anderem Zustand oder anderer Konfigurationsversion gilt nicht und wird nicht vorgehalten. */
    public function test_origin_must_fit_the_claim(): void
    {
        Http::fake(['ident.example/*' => Http::sequence()
            ->push(self::origin('a-17', ['actor' => ['type' => 'person', 'subject' => '999999999999999999']]))
            ->push(self::origin('a-17', ['state' => 'revoked']))
            ->push(self::origin('a-17', ['configuration_version' => '43']))
            ->push(self::origin('a-23'))
            ->push(self::origin())]);

        foreach (range(1, 4) as $attempt) {
            $this->assertNull(AccessOrigin::scopes(self::claim(), 'a-17'), "Versuch {$attempt}");
        }
        $this->assertNotNull(AccessOrigin::scopes(self::claim(), 'a-17'));
        Http::assertSentCount(5);
    }

    /** R34: Ist Ident nicht erreichbar, gibt es keine Herkunft; der Verweis ist nicht aufgelöst und es wird verweigert. */
    public function test_fails_closed_without_ident(): void
    {
        Http::fake(['ident.example/*' => Http::sequence()->pushStatus(503)->pushFailedConnection()]);

        $this->assertNull(AccessOrigin::of(self::claim(), 'a-17'));
        $this->assertNull(AccessOrigin::scopes(self::claim(), 'a-17'));
    }

    /** R34: Ohne eingeschalteten Sperrstand gibt es keine Herkunft; lokal nur für Zuweisungen des lokalen Bestands, nie von Ident. */
    public function test_no_origin_without_state_or_in_local_operation(): void
    {
        Http::fake();
        config(['eduksx.access_state.enabled' => false]);
        $this->assertNull(AccessOrigin::of(self::claim(), 'a-17'));

        config(['eduksx.access_state' => ['enabled' => true, 'local' => true]]);
        $this->assertNull(AccessOrigin::of(self::claim(), 'a-17'));
        $this->assertNull(AccessOrigin::scopes(self::claim(), 'a-17'));
        Http::assertNothingSent();
    }

    /** VM23 a: Herkunft einer Modulzuweisung ohne Funktionsrolle; sie passt nur zu einem Eintrag derselben Art und wird nie vorgehalten. */
    public function test_module_assignment(): void
    {
        $module = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/modulzuweisung.json'), true, flags: JSON_THROW_ON_ERROR)['eduksx_roles'];
        $claim = self::claim(['eduksx_roles' => $module]);
        $example = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/access-assignment/valid/modulzuweisung.json'), true, flags: JSON_THROW_ON_ERROR);
        $origin = [...$example, 'assignment' => 'm-4', 'valid_from' => '2026-12-01T00:00:00Z'];
        Http::fake(['ident.example/*' => function () use (&$origin) {
            return Http::response($origin);
        }]);

        $this->assertSame(['organization' => self::ORG], AccessOrigin::scopes($claim, 'm-4'));
        $this->assertSame(['organization' => self::ORG], AccessOrigin::scopes($claim, 'm-4'));
        Http::assertSentCount(2);
        $this->assertSame('module', AccessOrigin::of($claim, 'm-4')['origin'] ?? null);

        $origin = self::origin('m-4');   // Ident nennt eine Funktion, das Token eine Modulzuweisung
        $this->assertNull(AccessOrigin::of($claim, 'm-4'));
        $origin = [...$example, 'assignment' => 'a-17', 'valid_from' => '2026-12-01T00:00:00Z'];
        $this->assertNull(AccessOrigin::scopes($claim, 'a-17'));
    }
}
