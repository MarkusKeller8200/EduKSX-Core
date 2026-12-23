<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\IdentAccessClient;
use EduKSX\Core\Access\IdentAccessFailed;
use EduKSX\Core\Events\PlatformEventReceived;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Testing\ReleasedState;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/**
 * Abruf bei Ident: Abgleich des Sperr- und Sicherheitsversionsstands (E52) und Herkunft einer Zuweisung (E53),
 * docs/KONZEPT-ROLLEN.md «Abgrenzung Ident und Core». Jeder Test nennt die Regel, die er belegt (R35).
 */
final class AccessSyncTest extends TestCase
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
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17T22:31:00Z'));
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function example(string $schema, string $name): array
    {
        return json_decode((string) file_get_contents(Schemas::directory()."/v2/examples/{$schema}/valid/{$name}.json"), true, flags: JSON_THROW_ON_ERROR) + ($schema === 'access-state' ? ['released' => ReleasedState::of()] : []);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: int}>  $entries
     * @return array<string, mixed>
     */
    private static function state(int $version, array $entries = [], ?int $since = null): array
    {
        $state = [
            'organization_id' => self::ORG,
            'module' => 'registry',
            'security_version' => $version,
            'configuration_version' => '42',
            'generated_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'complete' => $since === null, 'released' => ReleasedState::of(),
            'entries' => array_map(fn (array $e): array => ['kind' => $e[0], 'effect' => $e[1], 'id' => $e[2], 'security_version' => $e[3], 'effective_at' => '2026-12-17T22:30:00Z'], $entries),
        ];

        return $since === null ? $state : $state + ['since' => $since];
    }

    /** E52, S2: Der erste Abgleich holt den vollständigen Stand, mit Dienst-Token und nur für die eigene Organisation. */
    public function test_first_sync_fetches_complete_state(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::example('access-state', 'vollstaendiger-stand'))]);

        $this->assertTrue(AccessState::sync(self::ORG));
        $this->assertSame(118, AccessState::securityVersion(self::ORG));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertFalse(AccessState::isStale(self::ORG));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://ident.example/api/v1/access/state?organization_id='.self::ORG.'&released=1'
            && $request->hasHeader('Authorization', 'Bearer '.self::TOKEN));
    }

    /** E52: Danach holt der Abgleich nur die Änderungen seit der bekannten Sicherheitsversion. */
    public function test_later_sync_fetches_changes_since(): void
    {
        AccessState::applyState(self::state(116));
        Http::fake(['ident.example/*' => Http::response(self::example('access-state', 'aenderungen-seit'))]);

        $this->assertTrue(AccessState::sync(self::ORG));
        $this->assertSame(118, AccessState::securityVersion(self::ORG));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ASSIGNMENT, 'a-31'));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '&since=116'));
    }

    /** E52: Schliessen die Änderungen nicht an oder ist eine Lücke offen, holt der Abgleich den vollständigen Stand. */
    public function test_sync_falls_back_to_complete_state(): void
    {
        AccessState::applyState(self::state(5));
        Http::fake(['ident.example/*' => Http::sequence()
            ->push(self::state(9, [['account', 'locked', self::SUB, 9]], since: 7))
            ->push(self::state(9, [['account', 'locked', self::SUB, 9]]))
            ->push(self::state(12, [['account', 'locked', self::SUB, 9]]))]);

        $this->assertTrue(AccessState::sync(self::ORG));
        $this->assertSame(9, AccessState::securityVersion(self::ORG));
        Http::assertSentCount(2);

        AccessState::applyEvent(['organization_id' => self::ORG, 'module' => 'registry', 'security_version' => 12, 'changes' => [['kind' => 'role', 'effect' => 'revoked', 'id' => 'pedagogy.teacher']]]);
        $this->assertTrue(AccessState::isStale(self::ORG));
        $this->assertTrue(AccessState::sync(self::ORG));
        $this->assertFalse(AccessState::isStale(self::ORG));
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ROLE, 'pedagogy.teacher'), 'der vollständige Stand ersetzt die Einträge');
        Http::assertSentCount(3);
    }

    /** R34, R38: Misslingt der Abgleich, wird nichts freigegeben; der Stand veraltet von selbst. */
    public function test_failed_sync_grants_nothing(): void
    {
        AccessState::applyState(self::state(5, [['account', 'locked', self::SUB, 5]]));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(200));
        $wrongModule = self::state(6);
        $wrongModule['module'] = 'glossary';
        $otherOrganization = self::state(6);
        $otherOrganization['organization_id'] = '0193a1b2-0000-7000-8000-00000000a002';
        Http::fake(['ident.example/*' => Http::sequence()
            ->push(['title' => 'Forbidden'], 403)
            ->push('kein JSON')
            ->push(['organization_id' => self::ORG])
            ->push($wrongModule)
            ->push($otherOrganization)
            ->pushFailedConnection()]);
        foreach (range(1, 6) as $ignored) {
            $this->assertFalse(AccessState::sync(self::ORG));
        }
        Http::assertSentCount(6);

        $this->assertSame(5, AccessState::securityVersion(self::ORG));
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::SUB));
        $this->assertTrue(AccessState::isStale(self::ORG));
    }

    /** E52: Im lokalen Betrieb und ohne Adresse oder Token gibt es keinen Abgleich und keinen Aufruf. */
    public function test_no_sync_without_ident(): void
    {
        Http::fake();
        config(['eduksx.access_state.local' => true, 'eduksx.access_state.ident_url' => null]);
        $this->assertTrue(AccessState::local());
        $this->assertFalse(AccessState::sync(self::ORG));
        $this->artisan('eduksx:zugriffsstand')->expectsOutputToContain('Lokaler Betrieb')->assertSuccessful();

        config(['eduksx.access_state.local' => false, 'eduksx.access_state.ident_url' => 'https://ident.example', 'eduksx.access_state.token' => null]);
        $this->assertFalse(IdentAccessClient::configured());
        $this->assertFalse(AccessState::sync(self::ORG));

        config(['eduksx.access_state.token' => self::TOKEN, 'eduksx.access_state.ident_url' => 'http://ident.example']);
        $this->assertFalse(IdentAccessClient::configured(), 'nur https');
        $this->assertFalse(AccessState::sync(self::ORG));
        $this->artisan('eduksx:zugriffsstand')->assertFailed();
        Http::assertNothingSent();
    }

    /** E52: Der Befehl gleicht alle Organisationen mit lokalem Stand ab; ohne Schalter steht er nicht im Zeitplan. */
    public function test_command_syncs_tracked_organizations(): void
    {
        AccessState::track(self::ORG);
        $this->assertSame([self::ORG], AccessState::organizations());
        $this->assertTrue(AccessState::isStale(self::ORG));
        Http::fake(['ident.example/*' => Http::sequence()->push(self::example('access-state', 'vollstaendiger-stand'))->pushStatus(503)->pushStatus(503)]);

        $this->artisan('eduksx:zugriffsstand')->expectsOutputToContain('1 Stand/Stände abgeglichen, 0 misslungen.')->assertSuccessful();
        $this->assertFalse(AccessState::isStale(self::ORG));
        $this->artisan('eduksx:zugriffsstand', ['--status' => true])->expectsOutputToContain(self::ORG.': Version 118, aktuell')->assertSuccessful();

        $this->artisan('eduksx:zugriffsstand')->assertFailed();

        $names = array_map(fn ($event): string => (string) $event->description, $this->app->make(Schedule::class)->events());
        $this->assertContains('eduksx-access-state', $names);
        $this->assertContains('eduksx-access-state-full', $names);
    }

    /** E57: Der tägliche Lauf holt den vollständigen Stand, auch wenn die Änderungen anschliessen würden. */
    public function test_full_run_fetches_complete_state(): void
    {
        AccessState::applyState(self::state(5, [['assignment', 'locked', 'a-9', 5]]));
        Http::fake(['ident.example/*' => Http::response(self::state(5))]);

        $this->artisan('eduksx:zugriffsstand', ['--voll' => true])->assertSuccessful();
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ASSIGNMENT, 'a-9'), 'was Ident nicht mehr führt, fällt weg');
        Http::assertSent(fn (Request $request): bool => ! str_contains($request->url(), 'since='));
    }

    /** E52: Erkennt der Core beim Empfang einer Meldung eine Lücke, gleicht er nach der Antwort sofort ab. */
    public function test_gap_in_event_triggers_sync(): void
    {
        AccessState::applyState(self::state(5));
        Http::fake(['ident.example/*' => Http::response(self::state(8, [['account', 'locked', self::SUB, 8]]))]);
        $event = new PlatformEventReceived('0193a1b2-1111-7000-8000-0000000000e1', AccessState::EVENT, 'https://ident.example', '2026-12-17T22:30:00Z', null, [
            'organization_id' => self::ORG, 'module' => 'registry', 'security_version' => 8, 'changes' => [['kind' => 'account', 'effect' => 'locked', 'id' => self::SUB]],
        ]);
        Event::dispatch($event->eventName(), $event);

        $this->assertTrue(AccessState::isStale(self::ORG));
        Http::assertNothingSent();
        $this->app->terminate();
        $this->assertFalse(AccessState::isStale(self::ORG));
        $this->assertSame(8, AccessState::securityVersion(self::ORG));
    }

    /** E53: Die Herkunft einer Zuweisung kommt von Ident und muss zu Anfrage, Organisation und Modul passen. */
    public function test_assignment_origin(): void
    {
        Http::fake(['ident.example/*' => Http::response(self::example('access-assignment', 'delegation'))]);

        $assignment = IdentAccessClient::assignment(self::ORG, 'a-60');
        $this->assertSame('pedagogy.class_teacher', $assignment['function_role']);
        $this->assertSame('a-31', $assignment['delegated_from']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://ident.example/api/v1/access/assignments/a-60?organization_id='.self::ORG
            && $request->hasHeader('Authorization', 'Bearer '.self::TOKEN));

        foreach ([[self::ORG, 'a-31'], ['0193a1b2-0000-7000-8000-00000000a002', 'a-60'], [self::ORG, '../state'], [self::ORG, '..'], [self::ORG, '.'], ['keine-uuid', 'a-60']] as [$organization, $id]) {
            try {
                IdentAccessClient::assignment($organization, $id);
                $this->fail("{$id} hätte abgewiesen werden müssen.");
            } catch (IdentAccessFailed $e) {
                $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
            }
        }
    }

    /** R34: Ist Ident nicht erreichbar oder die Antwort nicht lesbar, gibt es keine Herkunft (der Aufrufer verweigert). */
    public function test_assignment_origin_fails_closed(): void
    {
        Http::fake(['ident.example/*' => Http::sequence()->pushStatus(404)->push(['assignment' => 'a-60'])->pushFailedConnection()]);
        foreach (range(1, 3) as $ignored) {
            try {
                IdentAccessClient::assignment(self::ORG, 'a-60');
                $this->fail('Hätte scheitern müssen.');
            } catch (IdentAccessFailed $e) {
                $this->assertStringStartsWith('Ident: ', $e->getMessage());
            }
        }
    }
}
