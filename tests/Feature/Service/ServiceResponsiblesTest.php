<?php

namespace EduKSX\Core\Tests\Feature\Service;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AccountReferences;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\RestRegister;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Service\ServiceAccount;
use EduKSX\Core\Service\ServiceAccountAudit;
use EduKSX\Core\Service\ServiceAccountDenied;
use EduKSX\Core\Service\ServiceAccountResponsibleLost;
use EduKSX\Core\Service\ServiceAccounts;
use EduKSX\Core\Service\ServiceResponsibles;
use EduKSX\Core\System\SystemCheck;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\Feature\Access\BesideAccounts;
use EduKSX\Core\Tests\Feature\Access\BesideIdentTestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use LogicException;
use RuntimeException;

/** Verantwortliche Person eines Servicekontos (Architektur MX15; F108 s, #442). Nur erfundene Konten. */
final class ServiceResponsiblesTest extends BesideIdentTestCase
{
    /** @var list<string> Konten mit den Rechten für Servicekonten und Scopes */
    public static array $entitled = [];

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/service-accounts');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.service_accounts.check_responsible', true);
        $app['config']->set('eduksx.system.checks', ['service_accounts']);
        $app['config']->set('eduksx.service_accounts.privileged_scopes', ['glossary:terms.write']);
        $app['config']->set('eduksx.service_accounts.scopes', ['glossary:terms.read' => 'Lesen', 'glossary:terms.write' => 'Schreiben']);
        $app['config']->set('eduksx.service_accounts.ability', 'service.manage');
        $app['config']->set('eduksx.service_accounts.manage_all_ability', 'service.manage');
        $app['config']->set('eduksx.service_accounts.scope_abilities', ['glossary:terms.read' => ['service.read'], 'glossary:terms.write' => ['service.write']]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::$entitled = [self::ADMIN, self::ADMIN2, self::PERSON];
        foreach (['service.manage', 'service.read', 'service.write'] as $ability) {
            Gate::define($ability, fn (Authenticatable $user): bool => in_array($user->getAuthIdentifier(), self::$entitled, true));
        }
        foreach ([self::ADMIN, self::PERSON] as $account) {
            self::insert(self::ORG, $account, 'org_admin');
        }
        Event::fake([ServiceAccountResponsibleLost::class]);
    }

    private static function user(string $id): GenericUser
    {
        return new GenericUser(['id' => $id, 'remember_token' => null]);
    }

    private static function service(): ServiceAccounts
    {
        return app(ServiceAccounts::class);
    }

    /**
     * @param  list<string>  $scopes
     * @return array{0: ServiceAccount, 1: string}
     */
    private static function account(array $scopes = ['glossary:terms.read'], string $person = self::PERSON): array
    {
        $account = self::service()->create(self::user($person), 'Intranet', 'Begriffe anzeigen', $scopes, self::ORG);

        return [$account, self::service()->createToken(self::user($person), $account, 'prod', 300)['plain']];
    }

    private static function loseAccess(string $account = self::PERSON): void
    {
        DB::table('access_assignments')->where('subject', $account)->update(['state' => Assignments::REVOKED, 'ended_at' => now(), 'ended_by_id' => 'system']);
    }

    private static function denied(callable $step): string
    {
        try {
            $step();
        } catch (ServiceAccountDenied $e) {
            return $e->getMessage();
        }
        self::fail('Erwartet: abgewiesen.');
    }

    public function test_deadline_30_days_and_7_with_privileged_scopes(): void
    {
        [$normal, $plain] = self::account();
        [$privileged] = self::account(['glossary:terms.write']);
        $this->assertSame(['started' => 0, 'suspended' => 0], ServiceResponsibles::run());
        self::loseAccess();
        $start = CarbonImmutable::now();
        $this->assertSame(['started' => 2, 'suspended' => 0], ServiceResponsibles::run());
        $this->assertSame(['started' => 0, 'suspended' => 0], ServiceResponsibles::run());   // Meldung nur einmal
        Event::assertDispatchedTimes(ServiceAccountResponsibleLost::class, 2);
        Event::assertDispatched(fn (ServiceAccountResponsibleLost $e): bool => $e->serviceAccountId === $normal->id && $e->organizationId === self::ORG && ! $e->suspended && $e->until === '2027-01-22T08:00:00Z');

        CarbonImmutable::setTestNow($start->addDays(7));
        $this->assertSame(['started' => 0, 'suspended' => 1], ServiceResponsibles::run());
        $this->assertFalse($privileged->refresh()->isActive());
        $this->assertNotNull(self::service()->authenticate($plain));

        // die Frist gilt auch, wenn der tägliche Lauf ausbleibt
        CarbonImmutable::setTestNow($start->addDays(30));
        $this->assertNull(self::service()->authenticate($plain));
        $this->assertFalse($normal->refresh()->isActive());
        Event::assertDispatched(fn (ServiceAccountResponsibleLost $e): bool => $e->serviceAccountId === $normal->id && $e->suspended);
        $this->assertSame('System', ServiceAccountAudit::query()->where('action', 'service.responsible_suspended')->where('service_account_id', $normal->id)->value('actor_label'));
    }

    public function test_deadline_ends_when_access_returns(): void
    {
        [$account] = self::account();
        self::loseAccess();
        ServiceResponsibles::run();
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        ServiceResponsibles::run();
        $this->assertNull($account->refresh()->responsible_lost_at);
        $this->assertTrue($account->isActive());
    }

    /** #545: Zugang aus dem Modul zählt; er beendet auch eine laufende Frist. Ohne Meldung bleibt es bei der Frist. */
    public function test_access_reported_by_the_module(): void
    {
        [$account] = self::account();
        self::loseAccess();
        BesideAccounts::$reported = [self::PERSON];
        $this->assertSame(['started' => 0, 'suspended' => 0], ServiceResponsibles::run());
        $this->assertSame(ServiceResponsibles::PRESENT, ServiceResponsibles::standing(self::PERSON, null));

        BesideAccounts::$reported = [];
        $this->assertSame(['started' => 1, 'suspended' => 0], ServiceResponsibles::run());
        $this->assertNotNull($account->refresh()->responsible_lost_at);
        BesideAccounts::$reported = [self::PERSON];
        ServiceResponsibles::run();
        $this->assertNull($account->refresh()->responsible_lost_at);
        $this->assertTrue($account->isActive());
    }

    /** #545: Sperre und Notfallkonto gehen der Meldung des Moduls vor. */
    public function test_lock_and_emergency_account_outrank_the_module(): void
    {
        BesideAccounts::$reported = [self::PERSON, self::EMERGENCY];
        $this->assertSame(ServiceResponsibles::LOST, ServiceResponsibles::standing(self::EMERGENCY, self::ORG));
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'locked', self::PERSON);
        $this->assertSame(ServiceResponsibles::LOCKED, ServiceResponsibles::standing(self::PERSON, self::ORG));
    }

    /** Sperre der Person: sofort, mit dem nächsten Aufruf, und nicht von selbst zurück. */
    public function test_locked_person_suspends_at_once(): void
    {
        [$account, $plain] = self::account();
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'locked', self::PERSON);
        $this->assertNull(self::service()->authenticate($plain, 'glossary:terms.read'));
        $this->assertFalse($account->refresh()->isActive());
        $this->assertStringContainsString('verantwortliche Person', self::denied(fn () => self::service()->setStatus(self::user(self::ADMIN), $account, true)));
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'unlocked', self::PERSON);
        $this->assertNull(self::service()->authenticate($plain));
        self::service()->setStatus(self::user(self::ADMIN), $account, true);
        $this->assertNull($account->refresh()->responsible_lost_at);
        $this->assertNotNull(self::service()->authenticate($plain));
    }

    /** Verknüpft: Der Entzug einer Rolle in Ident ist nicht erkennbar, eine Sperre unter der Kennung aus Ident schon. */
    public function test_linked_person(): void
    {
        [$account] = self::account();
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->assertSame(['started' => 0, 'suspended' => 0], ServiceResponsibles::run());
        AccessState::record(AccessState::PLATFORM, AccessState::ACCOUNT, 'locked', 'sub-1');
        $this->assertSame(['started' => 0, 'suspended' => 1], ServiceResponsibles::run());
        $this->assertFalse($account->refresh()->isActive());
    }

    public function test_handover(): void
    {
        [$account, $plain] = self::account();
        $admin = self::user(self::ADMIN);
        $new = self::user(self::ADMIN2);
        $this->assertStringContainsString('sich selbst', self::denied(fn () => self::service()->proposeResponsible($admin, $account, $admin)));
        $this->assertStringContainsString('Notfallkonto', self::denied(fn () => self::service()->proposeResponsible($admin, $account, self::user(self::EMERGENCY))));
        $this->assertStringContainsString('Zugang', self::denied(fn () => self::service()->proposeResponsible($admin, $account, $new)));   // ohne Rolle
        self::insert(self::ORG, self::ADMIN2, 'org_admin');
        self::service()->proposeResponsible($admin, $account, $new);

        // nur die vorgeschlagene Person, mit eigenen Rechten für die Scopes und rechtzeitig
        self::denied(fn () => self::service()->acceptResponsibility($admin, $account));
        self::$entitled = [self::ADMIN];
        self::denied(fn () => self::service()->acceptResponsibility($new, $account));
        self::$entitled = [self::ADMIN, self::ADMIN2];
        $now = CarbonImmutable::now();
        CarbonImmutable::setTestNow($now->addDays(15));
        self::denied(fn () => self::service()->acceptResponsibility($new, $account));
        CarbonImmutable::setTestNow($now->addDays(2));
        $this->assertNotNull(self::service()->authenticate($plain));

        self::service()->acceptResponsibility($new, $account);
        $this->assertSame(self::ADMIN2, $account->responsible_user_id);
        $this->assertNull($account->responsible_proposed_id);
        $this->assertNull(self::service()->authenticate($plain));   // die frühere Person kennt das Token
        $this->assertSame(3, ServiceAccountAudit::query()->where('action', 'service.responsible_accepted')->where('result', 'denied')->count());
        self::denied(fn () => self::service()->acceptResponsibility($new, $account));   // nur einmal
    }

    public function test_old_proposals_are_removed(): void
    {
        [$account] = self::account();
        self::service()->proposeResponsible(self::user(self::PERSON), $account, self::user(self::ADMIN));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(15));
        config(['eduksx.service_accounts.check_responsible' => false]);   // aufräumen hängt nicht am Schalter
        $this->assertSame(1, ServiceResponsibles::prune());
        $this->assertNull($account->refresh()->responsible_proposed_id);
    }

    /** Nach dem Zurückspielen ist der Beginn der Frist nicht mehr bekannt: ohne Person sofort gesperrt. */
    public function test_after_a_restore(): void
    {
        [$account] = self::account();
        self::loseAccess();
        $this->assertSame(['started' => 0, 'suspended' => 1], ServiceResponsibles::run(true));
        $this->assertFalse($account->refresh()->isActive());
    }

    /** Bis zum Pflichtlauf nach dem Zurückspielen ist der Zugang unbekannt: keine Frist beginnt, keine endet, niemand übernimmt. */
    public function test_waits_for_the_release_of_the_rest_register(): void
    {
        [$account] = self::account();
        [$lost] = self::account();
        $lost->forceFill(['responsible_lost_at' => CarbonImmutable::now()->subDays(3)])->save();
        RestRegister::restored();
        $this->assertTrue(RestRegister::paused());
        $this->assertSame(['started' => 0, 'suspended' => 0], ServiceResponsibles::run(true));
        $this->assertNull($account->refresh()->responsible_lost_at);
        $this->assertNotNull($lost->refresh()->responsible_lost_at);
        self::denied(fn () => self::service()->proposeResponsible(self::user(self::PERSON), $account, self::user(self::ADMIN)));

        self::loseAccess();
        RestRegister::release();
        $this->assertFalse($account->refresh()->isActive());   // jetzt feststellbar, Beginn unbekannt: sofort
        $this->assertTrue($lost->refresh()->isActive());   // Beginn bekannt: die laufende Frist gilt weiter

        // nach dem Zurückspielen auch alles ruhen gelassen: bleibt eine zurückgespielte Sicherung
        [$again] = self::account(person: self::ADMIN);
        RestRegister::restored();
        RestRegister::restEverything('GS-2026-18');
        RestRegister::release('GS-2026-19');
        $this->assertFalse($again->refresh()->isActive());
        self::insert(self::ORG, self::ADMIN, 'org_admin');

        // nur alles ruhen gelassen, keine Sicherung: normale Frist
        [$other] = self::account(person: self::ADMIN);
        RestRegister::restEverything('GS-2026-20');
        RestRegister::release('GS-2026-21');
        $this->assertTrue($other->refresh()->isActive());
        $this->assertNotNull($other->responsible_lost_at);
    }

    public function test_switch_and_setup(): void
    {
        config(['eduksx.service_accounts.privileged_scopes' => null]);
        [$account] = self::account();
        self::loseAccess();
        config(['eduksx.service_accounts.check_responsible' => false]);
        ServiceResponsibles::run();
        $this->assertNull($account->refresh()->responsible_lost_at);
        config(['eduksx.service_accounts.check_responsible' => true]);
        ServiceResponsibles::run();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(8));   // ohne Liste gelten alle Scopes als privilegiert
        $this->assertSame(1, ServiceResponsibles::run()['suspended']);
        Federation::accountsUsing(null);
        $this->expectException(LogicException::class);
        ServiceResponsibles::standing(self::PERSON, null);
    }

    /** #398, F104 c: Die Kennung steht nirgends mehr, die Frist beginnt sofort, das Servicekonto läuft vorerst weiter. */
    public function test_forgotten_person_is_replaced_and_reported(): void
    {
        [$account] = self::account();
        self::service()->proposeResponsible(self::user(self::PERSON), $account, self::user(self::ADMIN));
        self::service()->acceptResponsibility(self::user(self::ADMIN), $account->refresh());
        self::service()->proposeResponsible(self::user(self::ADMIN), $account->refresh(), self::user(self::PERSON));   // offen
        [$own] = self::account();
        [$off] = self::account();
        self::service()->setStatus(self::user(self::PERSON), $off, false);
        $this->assertSame([], SystemChecks::run());

        SecurityLog::forget(strtoupper(self::PERSON));

        $all = strtolower((string) json_encode([DB::table('service_accounts')->get(), DB::table('service_account_audit')->get()]));
        $this->assertStringNotContainsString(strtolower(self::PERSON), $all);
        $this->assertSame(self::ADMIN, $account->refresh()->responsible_user_id);
        $this->assertNull($account->responsible_proposed_id);
        $this->assertNull($account->responsible_proposed_at);
        $this->assertTrue(AccountReferences::isForgotten($own->refresh()->responsible_user_id));
        $this->assertTrue($own->isActive());
        $this->assertNotNull($own->responsible_lost_at);
        $this->assertSame(2, ServiceAccountAudit::query()->where('action', 'service.responsible_deleted')->count());
        Event::assertDispatchedTimes(ServiceAccountResponsibleLost::class, 1);   // das ausgeschaltete nicht
        Event::assertDispatched(fn (ServiceAccountResponsibleLost $e): bool => $e->serviceAccountId === $own->id && ! $e->suspended && $e->until !== null);
        $this->assertSame(['Verantwortliche Person'], array_map(fn (SystemCheck $check): string => $check->name, SystemChecks::run()));
        $this->assertSame(0, ServiceResponsibles::forget(self::PERSON));

        // eine neue Person beendet die Frist und die Meldung
        self::service()->proposeResponsible(self::user(self::ADMIN2), $own, self::user(self::ADMIN));
        self::service()->acceptResponsibility(self::user(self::ADMIN), $own->refresh());
        $this->assertSame([], SystemChecks::run());
    }

    public function test_forgotten_person_is_reported_without_the_check(): void
    {
        config(['eduksx.service_accounts.check_responsible' => false]);
        Federation::accountsUsing(null);
        [$account] = self::account();
        $this->assertSame(1, ServiceResponsibles::forget(self::PERSON));

        Event::assertDispatched(fn (ServiceAccountResponsibleLost $e): bool => $e->serviceAccountId === $account->id && $e->organizationId === self::ORG && ! $e->suspended && $e->until === null);
        $this->assertNull($account->refresh()->responsible_lost_at);
        $this->assertTrue($account->isActive());
        $this->assertSame(1, ServiceResponsibles::withoutPerson());
    }

    /** Ein Fehler im Listener des Moduls bricht das Vergessen nicht ab (#398). */
    public function test_failing_listener_does_not_stop_the_erasure(): void
    {
        config(['eduksx.service_accounts.check_responsible' => false]);
        [$account] = self::account();
        self::account();
        $calls = 0;
        Event::swap(new Dispatcher($this->app));
        Event::listen(ServiceAccountResponsibleLost::class, function () use (&$calls): void {
            $calls++;
            throw new RuntimeException('Mailversand gescheitert');
        });

        $this->assertSame(2, ServiceResponsibles::forget(self::PERSON));
        $this->assertSame(2, $calls);
        $this->assertTrue(AccountReferences::isForgotten($account->refresh()->responsible_user_id));
    }

    /** Führt das Modul die Spalte als UUID, wird sie leer statt ersetzt (#398). */
    public function test_uuid_column_of_a_module_becomes_empty(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Der Typ UUID besteht nur in PostgreSQL.');
        }
        config(['eduksx.service_accounts.check_responsible' => false]);
        [$account] = self::account();
        $person = '0193a1b2-0000-7000-8000-00000000d017';
        DB::statement('alter table "service_accounts" drop column "responsible_user_id"');
        DB::statement('alter table "service_accounts" add column "responsible_user_id" uuid null');
        DB::table('service_accounts')->update(['responsible_user_id' => $person]);

        $this->assertSame(0, ServiceResponsibles::forget('konto-ohne-uuid'));
        $this->assertSame(1, ServiceResponsibles::forget($person));
        $this->assertNull($account->refresh()->responsible_user_id);
        $this->assertSame(1, ServiceResponsibles::withoutPerson());
    }
}
