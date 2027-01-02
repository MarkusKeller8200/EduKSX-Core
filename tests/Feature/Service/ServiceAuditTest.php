<?php

namespace EduKSX\Core\Tests\Feature\Service;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\ServiceAuditReader;
use EduKSX\Core\Service\IdentServiceTokens;
use EduKSX\Core\Service\ServiceAccessLog;
use EduKSX\Core\Service\ServiceAccountAudit;
use EduKSX\Core\Service\ServiceAccounts;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Tests\Fixtures\Account as User;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use ReflectionMethod;

/** Protokoll der Servicekonten: Löschschutz, Fristen, Referenzen und Halt (#301, #558; EduKSX-Architektur KONZEPT-ROLLEN §8i DT7). */
final class ServiceAuditTest extends TestCase
{
    use AssertsConformance, RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000c001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000c002';

    private const SECOND = '0193a1b2-0000-7000-8000-0000000c0777';

    private const RECORD = '0193a1b2-0000-7000-8000-00000000d001';

    protected function defineDatabaseMigrations(): void
    {
        foreach (['history', 'security', 'service-accounts'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.access', [
            'abilities' => [
                'terms.read' => ['scope_action' => 'read', 'label' => 'Begriffe lesen'],
                'health.read' => ['scope_action' => 'read', 'label' => 'Dossiers lesen', 'sensitive' => true],
            ],
            'roles' => ['reader' => ['terms.read'], 'editor' => ['reader'], 'admin' => ['editor', 'health.read']],
        ]);
        $app['config']->set('eduksx.service_accounts.scopes', ['demo:terms.read' => 'Begriffe', 'demo:health.read' => 'Dossiers']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Abilities::registerGates(fn (User $u): array => ['admin']);
        CarbonImmutable::setTestNow('2027-01-10 08:00:00');
        Route::middleware('eduksx.service-token:demo:health.read')->get('/api/v1/dossiers', function (Request $request) {
            match ($request->query('wie')) {
                'eins' => ServiceAccessLog::records($request, [strtoupper(self::RECORD)]),
                'alle' => ServiceAccessLog::records($request, [], 420, 'dossiers.changed_since'),
                'leer' => ServiceAccessLog::records($request, []),
                'name' => ServiceAccessLog::records($request, ['Lea Muster']),
                'suche' => ServiceAccessLog::records($request, [], 3, 'Name = Lea'),
                'zwei' => [ServiceAccessLog::records($request, [self::RECORD]), ServiceAccessLog::records($request, [self::SECOND])],
                'zwei-name' => [ServiceAccessLog::records($request, [self::RECORD]), ServiceAccessLog::records($request, ['Lea Muster'])],
                default => null,
            };

            return $request->query('wie') === 'fehlt' ? response()->json([], 404) : ['geheim' => true];
        });
        Route::middleware('eduksx.service-token:demo:terms.read')->get('/api/v1/begriffe', fn () => []);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: string, 1: string} Token und Servicekonto */
    private function token(string $organization = self::ORG): array
    {
        $person = new User;
        $person->id = '0193a1b2-0000-7000-8000-00000000a001';
        $accounts = app(ServiceAccounts::class);
        $account = $accounts->create($person, 'Beispiel', 'Test', ['demo:terms.read', 'demo:health.read'], $organization);

        return [$accounts->createToken($person, $account, 'a', 365)['plain'], (string) $account->getKey()];
    }

    private function call_(string $token, string $path): TestResponse
    {
        return $this->getJson($path, ['Authorization' => 'Bearer '.$token]);
    }

    public function test_entries_cannot_be_removed_by_hand(): void
    {
        $this->token();
        $entry = ServiceAccountAudit::query()->firstOrFail();
        foreach ([
            fn () => $entry->delete(), fn () => ServiceAccountAudit::query()->delete(), fn () => ServiceAccountAudit::query()->where('id', $entry->id)->forceDelete(),
            fn () => ServiceAccountAudit::query()->truncate(), fn () => ServiceAccountAudit::query()->update(['result' => 'denied']), fn () => ServiceAccountAudit::destroy($entry->id),
            fn () => ServiceAccountAudit::query()->upsert([['action' => 'x']], ['id']),
        ] as $i => $step) {
            try {
                $step();
                $this->fail("Schritt {$i} wurde nicht abgewiesen");
            } catch (LogicException $e) {
                $this->assertStringContainsString('Hand', $e->getMessage());
            }
        }
        $this->assertSame(2, ServiceAccountAudit::query()->count());
    }

    /** Besonders schützenswerte Antworten werden auch für Wiederholungen nie aufbewahrt (#655); jeder Abruf nennt seine Datensätze. */
    public function test_sensitive_answer_is_never_kept_for_replay(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/idempotency');
        $runs = 0;
        Route::middleware(['eduksx.service-token:demo:health.read', 'eduksx.idempotency'])->post('/api/v1/dossiers', function (Request $request) use (&$runs): array {
            $runs++;
            ServiceAccessLog::records($request, [self::RECORD]);

            return ['geheim' => true];
        });
        [$token] = $this->token();
        $headers = ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => self::RECORD];
        $this->postJson('/api/v1/dossiers', [], $headers)->assertOk();
        $this->postJson('/api/v1/dossiers', [], $headers)->assertStatus(409)->assertJsonPath('code', 'idempotent_response_unavailable');
        $this->assertNull(DB::table('idempotency_keys')->sole()->response);
        $this->assertSame(1, $runs);
    }

    public function test_sensitive_access_names_its_records_or_gives_nothing(): void
    {
        [$token, $account] = $this->token();
        DB::table('service_account_audit')->delete();

        $this->call_($token, '/api/v1/dossiers')->assertStatus(500);
        $this->call_($token, '/api/v1/dossiers?wie=name')->assertStatus(500);
        $this->call_($token, '/api/v1/dossiers?wie=suche')->assertStatus(500);
        $this->assertSame(['service.access_sensitive' => 3], array_count_values(ServiceAccountAudit::query()->pluck('action')->all()));
        $this->call_($token, '/api/v1/dossiers?wie=fehlt')->assertNotFound();

        DB::table('service_account_audit')->delete();
        foreach (['eins', 'alle', 'leer'] as $how) {
            $this->call_($token, '/api/v1/dossiers?wie='.$how)->assertOk();
        }
        $this->call_($token, '/api/v1/begriffe')->assertOk();   // ohne besonders schützenswertes Recht keine Angabe nötig
        $base = ['organization' => self::ORG, 'scopes' => ['demo:health.read']];
        $this->assertSame([
            $base + ['records' => [self::RECORD], 'count' => 1], $base + ['selection' => 'dossiers.changed_since', 'count' => 420], $base + ['records' => [], 'count' => 0],
        ], ServiceAccountAudit::query()->where('action', 'service.records')->orderBy('id')->get()->map(fn (ServiceAccountAudit $e): ?array => $e->details)->all());
        $this->assertSame(7, ServiceAccountAudit::query()->where('organization_id', self::ORG)->where('service_account_id', $account)->count());
        $this->assertStringNotContainsString('Lea', (string) json_encode(DB::table('service_account_audit')->get()));

        $request = Request::create('/');
        ServiceAccessLog::records($request, ['ohne Zugriff']);
        $this->assertSame(7, ServiceAccountAudit::query()->count());
    }

    /** Ein Modul nennt die Datensätze auch in Blöcken: Jeder Aufruf zählt und wird geprüft. */
    public function test_every_call_names_its_records(): void
    {
        [$token] = $this->token();
        $this->call_($token, '/api/v1/dossiers?wie=zwei')->assertOk();
        $this->assertSame([[self::RECORD], [self::SECOND]], ServiceAccountAudit::query()->where('action', 'service.records')->orderBy('id')->get()->map(fn (ServiceAccountAudit $e): mixed => $e->details['records'] ?? null)->all());
        $this->call_($token, '/api/v1/dossiers?wie=zwei-name')->assertStatus(500);
    }

    /** Auch abgewiesene Aufrufe mit einem Token aus Ident gehören der Schule. */
    public function test_refused_ident_calls_carry_the_organization(): void
    {
        $log = new ReflectionMethod(IdentServiceTokens::class, 'log');
        foreach (['ident_token.rejected', 'ident_token.used'] as $action) {
            $log->invoke(app(IdentServiceTokens::class), $action, ['service' => 'dienst-1', 'organization' => self::ORG, 'reason' => 'x'], 'denied', 60);
            $this->assertContains($action, ServiceAuditReader::ACTIONS);
        }
        $this->assertSame(2, ServiceAccountAudit::query()->where('organization_id', self::ORG)->count());
    }

    public function test_hold_covers_sensitive_entries_only(): void
    {
        [$token, $account] = $this->token();
        foreach (['dossiers?wie=eins', 'dossiers?wie=alle', 'dossiers?wie=leer', 'begriffe'] as $path) {
            $this->call_($token, '/api/v1/'.$path)->assertOk();
        }
        [$other] = $this->token(self::OTHER);
        $this->call_($other, '/api/v1/dossiers?wie=eins')->assertOk();
        SecurityLog::step('access.decision.allowed', null, 'ok', self::ORG, ['records' => [self::RECORD]]);
        SecurityLog::step('access.decision.allowed', null, 'ok', self::ORG, ['records' => ['0193a1b2-0000-7000-8000-00000000d002']]);

        $hold = SecurityHolds::place(self::ORG, 'ISV-2027-001', SecurityHolds::REQUEST, ['target' => ['type' => 'record', 'id' => self::RECORD]], now()->addMonths(3));
        $this->assertSame(1, DB::table(SecurityHolds::ENTRIES)->count(), 'nur der Zugriff auf diesen Datensatz');
        $this->assertSame(2, DB::table(ServiceAccessLog::HOLDS)->count(), 'Referenz und Massenabruf, nur diese Organisation');
        $this->assertSame(3, SecurityHolds::open(self::ORG)[0]['entries']);

        $service = SecurityHolds::place(self::ORG, 'ISV-2027-002', SecurityHolds::INCIDENT, ['target' => ['type' => 'service_account', 'id' => $account]], now()->addMonths(3));
        $this->assertSame(6, DB::table(ServiceAccessLog::HOLDS)->where('security_hold_id', $service)->count());
        try {
            SecurityHolds::place(self::ORG, 'ISV-2027-003', SecurityHolds::INCIDENT, ['target' => ['type' => 'service_account', 'id' => self::RECORD]], now()->addMonths(3));
            $this->fail('leere Auswahl');
        } catch (InvalidArgumentException) {
            $this->assertCount(2, SecurityHolds::open(self::ORG));
        }

        CarbonImmutable::setTestNow('2032-01-20 08:00:00');
        ServiceAccessLog::prune();
        $this->assertSame(6, DB::table('service_account_audit')->whereIn('action', ServiceAccessLog::HELD)->count(), 'ein Halt geht vor');
        SecurityHolds::release(self::ORG, $service);
        ServiceAccessLog::prune();
        $this->assertSame(2, DB::table('service_account_audit')->whereIn('action', ServiceAccessLog::HELD)->count());
        SecurityHolds::release(self::ORG, $hold);
        ServiceAccessLog::prune();
        $this->assertSame(0, DB::table('service_account_audit')->whereIn('action', ServiceAccessLog::HELD)->count());
    }

    public function test_administration_is_kept_like_role_decisions(): void
    {
        [, $account] = $this->token();
        $accounts = app(ServiceAccounts::class);
        $person = new User;
        $person->id = '0193a1b2-0000-7000-8000-00000000a001';
        ServiceAccountAudit::query()->create(['action' => 'sync.run', 'result' => 'ok']);
        ServiceAccountAudit::query()->create(['action' => 'sync.long', 'result' => 'ok']);
        ServiceAccountAudit::query()->create(['action' => 'token.created', 'result' => 'denied', 'service_account_id' => $account]);
        config(['eduksx.service_accounts.audit_months' => ['sync.long' => 24, 'token.created' => 1]]);
        $left = fn (): array => DB::table('service_account_audit')->orderBy('id')->pluck('action')->all();

        CarbonImmutable::setTestNow('2028-02-01 08:00:00');
        $this->assertSame(1, ServiceAccessLog::prune());
        $this->assertSame(['service.created', 'token.created', 'sync.long', 'token.created'], $left());

        CarbonImmutable::setTestNow('2032-02-01 08:00:00');   // Eintrag über 5 Jahre alt, Token seit gut 4 Jahren abgelaufen
        ServiceAccessLog::prune();
        $this->assertSame(['service.created', 'token.created'], $left(), 'abgewiesener Versuch ab dem Eintrag, der Rest ab dem Ende');

        $model = ServiceAccounts::accountModel()::query()->findOrFail($account);
        $accounts->setStatus($person, $model, false);
        CarbonImmutable::setTestNow('2033-02-01 08:00:00');
        ServiceAccessLog::prune();
        $this->assertSame(['service.created', 'service.disabled'], $left(), 'Token seit 5 Jahren abgelaufen');
        CarbonImmutable::setTestNow('2037-02-05 08:00:00');
        ServiceAccessLog::prune();
        $this->assertSame([], $left(), 'Servicekonto seit 5 Jahren gesperrt');

        CarbonImmutable::setTestNow('2027-01-10 08:00:00');
        $this->token();
        CarbonImmutable::setTestNow('2037-02-05 08:00:00');
        ServiceAccessLog::prune();
        $this->assertSame([], $left(), 'laufend: höchstens 10 Jahre');
    }

    public function test_migration_adds_the_organization_to_existing_entries(): void
    {
        $migration = require __DIR__.'/../../../database/migrations/service-accounts/2026_12_31_000100_add_organization_and_holds_to_service_account_audit.php';
        $migration->down();
        ServiceAuditReader::flush();
        $this->assertFalse(Schema::hasColumn('service_account_audit', 'organization_id'));
        [$token] = $this->token();
        $this->call_($token, '/api/v1/begriffe')->assertOk();   // ohne Migration läuft alles weiter
        $this->assertSame(0, ServiceAccessLog::hold(self::ORG, self::RECORD, ['target' => ['type' => 'record', 'id' => self::RECORD]]));
        $migration->up();
        $this->assertSame(self::ORG, DB::table('service_account_audit')->where('action', 'service.access')->value('organization_id'));
        $migration->up();
    }

    public function test_wrong_aliases_stop_the_start(): void
    {
        $this->assertServiceAccountsConform();
        ServiceAccounts::assertConfigured();
        config(['eduksx.service_accounts.legacy_scopes' => ['demo:alt' => ['demo:tippfehler']]]);
        ServiceAccounts::assertConfigured();   // wirkt nicht, fällt darum erst im Konformitätstest auf
        try {
            $this->assertServiceAccountsConform();
            $this->fail('Tippfehler nicht gemeldet');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('demo:tippfehler', $e->getMessage());
        }
        foreach ([
            ['legacy_scopes' => ['demo:terms.read' => ['demo:health.read']]],
            ['legacy_scopes' => [], 'stored_aliases' => ['demo:terms.read' => 'demo:health.read']],
            ['stored_aliases' => [], 'models' => ['audit' => User::class]],
        ] as $wrong) {
            foreach ($wrong as $key => $value) {
                config(['eduksx.service_accounts.'.$key => $value]);
            }
            $this->assertNotSame([], ServiceAccounts::configurationProblems(false));
        }
        $this->expectException(LogicException::class);
        ServiceAccounts::assertConfigured();
    }
}
