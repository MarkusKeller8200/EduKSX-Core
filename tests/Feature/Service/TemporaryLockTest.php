<?php

namespace EduKSX\Core\Tests\Feature\Service;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Service\ServiceAccessLog;
use EduKSX\Core\Service\ServiceAccount;
use EduKSX\Core\Service\ServiceAccountAudit;
use EduKSX\Core\Service\ServiceAccountDenied;
use EduKSX\Core\Service\ServiceAccountResponsibleLocked;
use EduKSX\Core\Service\ServiceAccountResponsibleLost;
use EduKSX\Core\Service\ServiceAccounts;
use EduKSX\Core\Service\ServiceResponsibles;
use EduKSX\Core\Tests\Feature\Access\BesideAccounts;
use EduKSX\Core\Tests\Feature\Access\BesideIdentTestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

/** Vorübergehende Sperre der verantwortlichen Person und Stellvertretung (Architektur MX15 a bis d; F132, #560). Nur erfundene Konten. */
final class TemporaryLockTest extends BesideIdentTestCase
{
    private const READ = 'glossary:terms.read';

    private CarbonImmutable $start;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/service-accounts');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.service_accounts', array_merge($app['config']->get('eduksx.service_accounts'), [
            'check_responsible' => true,
            'privileged_scopes' => ['glossary:terms.write'],
            'sensitive_scopes' => ['glossary:health.read'],
            'scopes' => [self::READ => 'Lesen', 'glossary:terms.write' => 'Schreiben', 'glossary:health.read' => 'Besonders schützenswert'],
            'ability' => 'service.manage',
            'manage_all_ability' => 'service.manage',
            'scope_abilities' => [self::READ => ['service.manage'], 'glossary:terms.write' => ['service.manage'], 'glossary:health.read' => ['service.manage']],
        ]));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('service.manage', fn (Authenticatable $user): bool => true);
        foreach ([self::ADMIN, self::ADMIN2, self::PERSON] as $account) {
            self::insert(self::ORG, $account, 'org_admin');
        }
        Event::fake([ServiceAccountResponsibleLost::class, ServiceAccountResponsibleLocked::class]);
        CarbonImmutable::setTestNow($this->start = CarbonImmutable::now()->startOfSecond());
        BesideAccounts::$locked = [];
    }

    protected function tearDown(): void
    {
        BesideAccounts::$locked = [];
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private static function user(string $id): GenericUser
    {
        return new GenericUser(['id' => $id, 'remember_token' => null]);
    }

    private static function service(): ServiceAccounts
    {
        return app(ServiceAccounts::class);
    }

    /** @return array{0: ServiceAccount, 1: string} */
    private static function account(string $scope = self::READ, ?string $organization = self::ORG, string $person = self::PERSON): array
    {
        $account = self::service()->create(self::user($person), 'Intranet', 'Begriffe anzeigen', [$scope], $organization);

        return [$account, self::service()->createToken(self::user($person), $account, 'prod', 300)['plain']];
    }

    private function at(int $hours): void
    {
        CarbonImmutable::setTestNow($this->start->addHours($hours));
    }

    private static function lock(string $person = self::PERSON): void
    {
        BesideAccounts::$locked[$person] = CarbonImmutable::now();
    }

    private static function works(string $plain): bool
    {
        return self::service()->authenticate($plain) !== null;
    }

    /** @return list<string> */
    private static function actions(ServiceAccount $account): array
    {
        return ServiceAccountAudit::query()->where('service_account_id', $account->id)->where('action', 'like', 'service.%')->where('action', '!=', 'service.created')
            ->orderBy('id')->pluck('action')->map(strval(...))->values()->all();
    }

    private static function denied(callable $do): string
    {
        try {
            $do();
        } catch (ServiceAccountDenied $e) {
            return $e->getMessage();
        }
        self::fail('Nicht abgewiesen.');
    }

    public function test_ordinary_service_continues_rests_after_a_day_and_resumes(): void
    {
        [$account, $plain] = self::account();
        self::lock();
        $this->assertTrue(self::works($plain));
        $this->assertTrue(self::works($plain));
        Event::assertDispatchedTimes(ServiceAccountResponsibleLocked::class, 1);
        $this->at(23);
        $this->assertTrue(self::works($plain));

        $this->at(24);
        $this->assertFalse(self::works($plain));
        $account->refresh();
        $this->assertTrue($account->isActive());
        $this->assertTrue($account->isResting());
        $this->assertFalse(self::service()->lacksScope($plain, 'glossary:terms.write'));
        $this->assertStringContainsString('ruht', self::denied(fn () => self::service()->createToken(self::user(self::PERSON), $account, 'neu', 30)));
        $this->assertStringContainsString('ruht', self::denied(fn () => self::service()->rotateToken(self::user(self::PERSON), $account->tokens()->firstOrFail(), 30)));

        BesideAccounts::$locked = [];
        $this->assertTrue(self::works($plain));   // von selbst, ohne Eingriff
        $this->assertFalse($account->refresh()->isResting());
        $this->assertSame(['service.responsible_locked', 'service.rests', 'service.responsible_unlocked'], self::actions($account));
        Event::assertDispatchedTimes(ServiceAccountResponsibleLocked::class, 2);
        Event::assertNotDispatched(ServiceAccountResponsibleLost::class);
        // Protokoll nennt weder Grund noch Person
        $details = ServiceAccountAudit::query()->whereIn('action', ['service.responsible_locked', 'service.rests', 'service.responsible_unlocked'])->get()->map(fn (ServiceAccountAudit $a) => $a->getAttributes());
        $this->assertStringNotContainsString(self::PERSON, (string) json_encode($details));
        $this->assertStringNotContainsString('reason', (string) json_encode($details));
    }

    public function test_repeated_lock_within_seven_days_rests_at_once(): void
    {
        [$account, $plain] = self::account();
        self::lock();
        self::works($plain);
        $this->at(1);
        BesideAccounts::$locked = [];
        self::works($plain);
        $this->at(24 * 7);
        self::lock();
        $this->assertFalse(self::works($plain));

        // nach mehr als sieben Tagen zählt die letzte Sperre nicht mehr, und ihr Zeitpunkt ist geräumt
        BesideAccounts::$locked = [];
        $this->assertTrue(self::works($plain));
        $this->at(24 * 15);
        ServiceResponsibles::run();
        $this->assertNull($account->refresh()->responsible_lock_ended_at);
        self::lock();
        $this->assertTrue(self::works($plain));
    }

    /** Endet eine Sperre zwischen zwei Prüfungen und beginnt eine neue, ist auch das eine Wiederholung. */
    public function test_unnoticed_end_counts_as_repetition(): void
    {
        [, $plain] = self::account();
        self::lock();
        $this->assertTrue(self::works($plain));
        $this->at(5);
        self::lock();
        $this->assertFalse(self::works($plain));
    }

    public function test_sensitive_services_rest_at_once(): void
    {
        $accounts = [self::account('glossary:terms.write'), self::account('glossary:health.read'), self::account(organization: null)];
        [, $ordinary] = self::account();
        self::lock();
        foreach ($accounts as [$account, $plain]) {
            $this->assertFalse(self::works($plain));
            $this->assertTrue($account->refresh()->isActive());
        }
        $this->assertTrue(self::works($ordinary));
        config(['eduksx.service_accounts.sensitive_scopes' => null]);   // ohne Liste gilt jeder Scope als heikel
        $this->assertFalse(self::works($ordinary));
        BesideAccounts::$locked = [];
        foreach ($accounts as [, $plain]) {
            $this->assertTrue(self::works($plain));
        }
    }

    public function test_ordered_or_unknown_lock_suspends(): void
    {
        [$account, $plain] = self::account();
        BesideAccounts::$locked = [self::PERSON => null];
        $this->assertFalse(self::works($plain));
        $this->assertFalse($account->refresh()->isActive());

        // vorübergehend, dann verfügt: gesperrt, ohne «aufgehoben» im Protokoll
        BesideAccounts::$locked = [];
        [$second, $plain] = self::account();
        self::lock();
        self::works($plain);
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'locked', self::PERSON);
        $this->assertFalse(self::works($plain));
        $this->assertFalse($second->refresh()->isActive());
        $this->assertNull($second->responsible_locked_since);
        $this->assertSame(['service.responsible_locked', 'service.responsible_suspended'], self::actions($second));

        // unmöglicher Zeitpunkt: wie unbekannt
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'unlocked', self::PERSON);
        BesideAccounts::$locked = [];
        [$third, $plain] = self::account();
        BesideAccounts::$locked = [self::PERSON => CarbonImmutable::now()->addDay()];
        self::works($plain);
        $this->assertFalse($third->refresh()->isActive());
    }

    public function test_deputy_keeps_a_sensitive_service_running(): void
    {
        [$account, $plain] = self::account('glossary:terms.write');
        $admin = self::user(self::ADMIN);
        $deputy = self::user(self::ADMIN2);
        self::denied(fn () => self::service()->proposeDeputy($admin, $account, self::user(self::PERSON)));
        self::denied(fn () => self::service()->proposeDeputy($admin, $account, $admin));
        self::service()->proposeDeputy($admin, $account, $deputy);
        self::lock();
        $this->assertFalse(self::works($plain));   // erst vorgeschlagen
        self::service()->acceptResponsibility($deputy, $account->refresh());
        $this->assertSame(self::PERSON, $account->responsible_user_id);
        $this->assertTrue(self::works($plain));   // dasselbe Token gilt weiter
        $this->assertContains('service.resumed', self::actions($account));

        self::lock(self::ADMIN2);   // auch die Stellvertretung gesperrt
        $this->assertFalse(self::works($plain));
        unset(BesideAccounts::$locked[self::ADMIN2]);
        $this->assertTrue(self::works($plain));

        self::service()->removeDeputy($deputy, $account->refresh());
        $this->assertFalse(self::works($plain));
    }

    public function test_deputy_takes_over_or_is_forgotten(): void
    {
        [$account] = self::account();
        [$other] = self::account();
        $admin = self::user(self::ADMIN);
        foreach ([$account, $other] as $one) {
            self::service()->proposeDeputy($admin, $one, self::user(self::ADMIN2));
            self::service()->acceptResponsibility(self::user(self::ADMIN2), $one->refresh());
        }
        self::service()->proposeResponsible($admin, $account, self::user(self::ADMIN2));
        self::service()->acceptResponsibility(self::user(self::ADMIN2), $account->refresh());
        $this->assertSame(self::ADMIN2, $account->responsible_user_id);
        $this->assertNull($account->deputy_user_id);

        SecurityLog::forget(self::ADMIN2);
        $this->assertNull($other->refresh()->deputy_user_id);
        $this->assertStringNotContainsString(self::ADMIN2, (string) json_encode(ServiceAccountAudit::query()->get()));
    }

    /** Die Frist bei verlorenem Zugang beginnt und läuft auch während einer vorübergehenden Sperre. */
    public function test_deadline_runs_beside_the_lock(): void
    {
        [$account] = self::account();
        DB::table('access_assignments')->where('subject', self::PERSON)->update(['state' => Assignments::REVOKED, 'ended_at' => now(), 'ended_by_id' => 'system']);
        self::lock();
        $this->assertSame(['started' => 1, 'suspended' => 0], ServiceResponsibles::run());
        $this->assertNotNull($account->refresh()->responsible_lost_at);
        $this->at(24 * 31);
        $this->assertSame(1, ServiceResponsibles::run()['suspended']);
    }

    public function test_without_the_migration_every_lock_suspends(): void
    {
        (require __DIR__.'/../../../database/migrations/service-accounts/2026_12_30_000100_add_temporary_lock_to_service_accounts.php')->down();
        $this->assertFalse(Schema::hasColumn('service_accounts', 'deputy_user_id'));
        [$account, $plain] = self::account();
        $this->assertStringContainsString('Migration', self::denied(fn () => self::service()->proposeDeputy(self::user(self::ADMIN), $account->refresh(), self::user(self::ADMIN2))));
        $this->assertTrue(self::works($plain));
        self::lock();
        $this->assertFalse(self::works($plain));
        $this->assertFalse($account->refresh()->isActive());
    }

    /** Eine Absage beim Ausstellen macht die Sperre nicht rückgängig, und die Meldung kommt nur einmal. */
    public function test_refused_token_keeps_the_state(): void
    {
        [$resting] = self::account('glossary:terms.write');
        [$ordered] = self::account(person: self::ADMIN);
        self::lock();
        for ($i = 0; $i < 2; $i++) {
            self::denied(fn () => self::service()->createToken(self::user(self::PERSON), $resting, 'neu', 30));
        }
        $this->assertTrue($resting->refresh()->isResting());
        Event::assertDispatchedTimes(ServiceAccountResponsibleLocked::class, 1);
        BesideAccounts::$locked = [self::ADMIN => null];
        self::denied(fn () => self::service()->rotateToken(self::user(self::ADMIN), $ordered->tokens()->firstOrFail(), 30));
        $this->assertFalse($ordered->refresh()->isActive());
    }

    public function test_deleted_person_does_not_wake_a_resting_service(): void
    {
        [$account, $plain] = self::account('glossary:terms.write');
        self::lock();
        $this->assertFalse(self::works($plain));
        SecurityLog::forget(self::PERSON);
        $this->assertFalse(self::works($plain));
        $this->assertNotNull($account->refresh()->responsible_lost_at);
        $this->assertNotContains('service.responsible_unlocked', self::actions($account));
    }

    /** Zeitstempel gelten in der Zeitzone des Moduls (#462): Dieselbe Sperre ist beim zweiten Aufruf keine neue. */
    public function test_works_in_the_time_zone_of_the_module(): void
    {
        $before = date_default_timezone_get();
        config(['app.timezone' => 'Europe/Zurich']);
        date_default_timezone_set('Europe/Zurich');
        try {
            CarbonImmutable::setTestNow($this->start = CarbonImmutable::parse('2027-02-01 10:00:00', 'Europe/Zurich'));
            [$account, $plain] = self::account();
            BesideAccounts::$locked = [self::PERSON => CarbonImmutable::now('UTC')];
            $this->assertTrue(self::works($plain));
            $this->assertTrue(self::works($plain));
            $this->assertSame(['service.responsible_locked'], self::actions($account));
            $this->at(24);
            $this->assertFalse(self::works($plain));
        } finally {
            date_default_timezone_set($before);
        }
    }

    public function test_module_reports_the_change_and_old_marks_are_removed(): void
    {
        [$account, $plain] = self::account();
        self::lock();
        ServiceResponsibles::lockChanged(self::PERSON);
        BesideAccounts::$locked = [];
        ServiceResponsibles::lockChanged(self::PERSON);
        $this->assertNotNull($account->refresh()->responsible_lock_ended_at);
        $this->at(2);
        self::lock();
        $this->assertFalse(self::works($plain));   // Wiederholung, obwohl der Dienst dazwischen nie aufrief

        self::service()->setStatus(self::user(self::ADMIN), $account->refresh(), false);
        ServiceResponsibles::prune();
        $this->assertNull($account->refresh()->responsible_locked_since);
        $this->assertFalse($account->isResting());

        $this->at(24 * 400);
        $this->assertGreaterThan(0, ServiceAccessLog::prune());
        $this->assertNotContains('service.rests', self::actions($account));
    }
}
