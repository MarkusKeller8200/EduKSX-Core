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
use Illuminate\Support\Facades\Http;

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
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** Claim aus dem Beispiel «zwei-zuweisungen»: Zuweisungen a-17 und a-23, Konfigurationsversion 42. */
    private static function claim(): RoleClaim
    {
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/zwei-zuweisungen.json'), true, flags: JSON_THROW_ON_ERROR);
        $claims['iat'] = CarbonImmutable::now()->getTimestamp() - 10;
        $claims['exp'] = $claims['iat'] + 300;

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

    /** E53, S2: Die Herkunft kommt von Ident und wird bis zum Ablauf des Tokens vorgehalten, nicht bei jedem Zugriff neu geholt. */
    public function test_origin_is_fetched_once_and_kept(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin())]);

        $origin = AccessOrigin::of(self::claim(), 'a-17');
        $this->assertNotNull($origin);
        $this->assertSame('pedagogy.class_teacher', $origin['function_role']);
        $this->assertSame(['site' => 'site-nord', 'class' => 'class-3a'], AccessOrigin::scopes(self::claim(), 'a-17'));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://ident.example/api/v1/access/assignments/a-17?organization_id='.self::ORG);

        AccessOrigin::forget(self::claim(), 'a-17');
        $this->assertNotNull(AccessOrigin::of(self::claim(), 'a-17'));
        Http::assertSentCount(2);
    }

    /** E53, R38: Eine Sperre aus dem Sperrstand geht immer vor, auch wenn die Herkunft noch vorgehalten ist. */
    public function test_block_wins_over_kept_origin(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin())]);
        $this->assertNotNull(AccessOrigin::of(self::claim(), 'a-17'));

        AccessState::applyEvent(['organization_id' => self::ORG, 'module' => 'registry', 'security_version' => 1, 'changes' => [['kind' => 'assignment', 'effect' => 'locked', 'id' => 'a-17']]]);

        $this->assertNull(AccessOrigin::of(self::claim(), 'a-17'));
        $this->assertNull(AccessOrigin::scopes(self::claim(), 'a-17'));
        Http::assertSentCount(1);
    }

    /** E53, R18: Nach Ablauf des Tokens gibt es keine Herkunft mehr; es wird auch nichts mehr geholt. */
    public function test_origin_ends_with_the_token(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin())]);
        $claim = self::claim();
        $this->assertNotNull(AccessOrigin::of($claim, 'a-17'));

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(RoleClaim::MAX_LIFETIME));
        $this->assertNull(AccessOrigin::of($claim, 'a-17'));
        Http::assertSentCount(1);
    }

    /** R22, R34: Nur Zuweisungen aus dem Claim; für andere wird Ident gar nicht gefragt. */
    public function test_only_assignments_of_the_claim(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::origin('a-99'))]);

        $this->assertNull(AccessOrigin::of(self::claim(), 'a-99'));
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
            $this->assertNull(AccessOrigin::of(self::claim(), 'a-17'), "Versuch {$attempt}");
        }
        $this->assertNotNull(AccessOrigin::of(self::claim(), 'a-17'));
        Http::assertSentCount(5);
    }

    /** R34: Ist Ident nicht erreichbar, gibt es keine Herkunft; der Verweis ist nicht aufgelöst und es wird verweigert. */
    public function test_fails_closed_without_ident(): void
    {
        Http::fake(['ident.example/*' => Http::sequence()->pushStatus(503)->pushFailedConnection()]);

        $this->assertNull(AccessOrigin::of(self::claim(), 'a-17'));
        $this->assertNull(AccessOrigin::scopes(self::claim(), 'a-17'));
    }

    /** R34: Ohne eingeschalteten Sperrstand und im lokalen Betrieb (bis Etappe 2b) gibt es keine Herkunft. */
    public function test_no_origin_without_state_or_in_local_operation(): void
    {
        Http::fake();
        config(['eduksx.access_state.enabled' => false]);
        $this->assertNull(AccessOrigin::of(self::claim(), 'a-17'));

        config(['eduksx.access_state' => ['enabled' => true, 'local' => true]]);
        $this->assertNull(AccessOrigin::of(self::claim(), 'a-17'));
        Http::assertNothingSent();
    }
}
