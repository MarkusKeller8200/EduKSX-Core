<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\AuthModeRefused;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\LocalExit;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/** Notausgang für Module ohne Rückweg von Ident (KONZEPT-ANMELDUNG AU4, #645). Alle Werte erfunden. */
final class LocalExitTest extends TestCase
{
    use RefreshDatabase;

    private const ISSUER = 'https://ident.example.test';

    private const ADMIN = '0f1e2d3c-0000-4000-8000-000000000001';

    private const TEACHER = '0f1e2d3c-0000-4000-8000-000000000002';

    private const EMERGENCY = '0f1e2d3c-0000-4000-8000-000000000003';

    private const LOCAL = '0f1e2d3c-0000-4000-8000-000000000004';

    private const LOCAL_ADMIN = '0f1e2d3c-0000-4000-8000-000000000005';

    private const FORMER = '0f1e2d3c-0000-4000-8000-000000000006';

    private const GOOGLE = '0f1e2d3c-0000-4000-8000-000000000007';

    private const EXIT = ['modus' => 'local', '--konto' => self::EMERGENCY, '--auftrag' => 'ST-2027-1', '--feststellung' => 'BE-2027-1', '--ausfall-seit' => '2027-02-01'];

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
        $app['config']->set('eduksx.commands.contact', 'betrieb@schule.example');
        $app['config']->set('eduksx.federation.providers', [
            'ident' => ['kind' => 'ident', 'issuer' => self::ISSUER, 'client_id' => 'client-1'],
            'google' => ['kind' => 'google', 'client_id' => 'client-2', 'domains' => ['schule.example']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-02-08T08:00:00Z'));   // Montag
        $this->accounts = new ModeTestAccounts([
            ['id' => self::ADMIN, 'password' => 'Passwort-0001', 'privileged' => true],
            ['id' => self::TEACHER, 'password' => 'Passwort-0002'],
            ['id' => self::EMERGENCY, 'password' => 'Passwort-0003', 'privileged' => true, 'emergency' => true],
            ['id' => self::LOCAL, 'password' => 'Passwort-0004'],
            ['id' => self::LOCAL_ADMIN, 'password' => 'Passwort-0005', 'privileged' => true],
            ['id' => self::FORMER, 'password' => 'Passwort-0006'],
            ['id' => self::GOOGLE, 'password' => 'Passwort-0007'],
        ]);
        Federation::accountsUsing($this->accounts);
        foreach ([self::ADMIN, self::TEACHER] as $n => $id) {
            $this->link(self::ISSUER, $id, 'sub-'.$n);
        }
        $this->link('https://accounts.google.com', self::GOOGLE, 'sub-9');
        SecurityLog::step('identity.unlinked', ['type' => 'account', 'id' => self::FORMER], 'ok', null, ['method' => 'oidc', 'provider' => 'ident']);
        DB::table(AuthMode::TABLE)->insert(['id' => (string) Str::uuid7(), 'mode' => 'federated', 'provider' => 'ident', 'reason' => 'probe', 'changed_at' => CarbonImmutable::now()->subMonths(6)]);
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function link(string $issuer, string $accountId, string $subject): void
    {
        DB::table(Federation::TABLE)->insert(['id' => (string) Str::uuid7(), 'issuer' => $issuer, 'subject' => $subject, 'account_id' => $accountId, 'linked_at' => CarbonImmutable::now()]);
    }

    private function signsIn(string $id): bool
    {
        return AuthMode::attemptLocal($this->accounts->find($id), 'Passwort-000'.substr($id, -1));
    }

    private function exit(): void
    {
        $this->twoPeople('eduksx:anmeldemodus', self::EXIT)->expectsOutputToContain('Gesperrte Konten: 4.')->assertSuccessful()->run();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function incomplete(): array
    {
        return [
            'ohne Entscheid' => [['--auftrag' => null], '--auftrag'],
            'ohne Feststellung' => [['--feststellung' => null], '--feststellung'],
            'zweimal dasselbe Schreiben' => [['--feststellung' => 'ST-2027-1'], '--feststellung'],
            'vier Arbeitstage' => [['--ausfall-seit' => '2027-02-02'], '--ausfall-seit'],
            'ohne Beginn' => [['--ausfall-seit' => null], '--ausfall-seit'],
            'beides' => [['--eingestellt' => true], '--ausfall-seit'],
        ];
    }

    /** @param  array<string, mixed>  $change */
    #[DataProvider('incomplete')]
    public function test_needs_decision_finding_and_threshold(array $change, string $named): void
    {
        $arguments = array_filter([...self::EXIT, ...$change], fn (mixed $value): bool => $value !== null);
        $this->artisan('eduksx:anmeldemodus', $arguments + ['--kuerzel' => 'ab'])->expectsOutputToContain($named)->assertFailed()->run();
        $this->assertSame('federated', AuthMode::current());
        $this->assertSame(0, DB::table('command_requests')->count());
    }

    public function test_linked_accounts_are_locked_and_emergency_accounts_stay_open(): void
    {
        $this->exit();

        $this->assertSame('local', AuthMode::current());
        $this->assertEquals([self::ADMIN => 'linked', self::TEACHER => 'linked', self::LOCAL_ADMIN => 'privileged', self::FORMER => 'linked'], DB::table(LocalExit::TABLE)->pluck('reason', 'account_id')->all());
        foreach ([self::ADMIN, self::TEACHER, self::LOCAL_ADMIN, self::FORMER] as $id) {
            $this->assertFalse($this->signsIn($id), $id);
            $this->assertTrue(LocalExit::holds($id));
        }
        foreach ([self::EMERGENCY, self::LOCAL, self::GOOGLE] as $id) {
            $this->assertTrue($this->signsIn($id), $id);
        }
        $details = json_decode((string) DB::table('security_events')->where('action', 'auth.mode_changed')->value('details'), true);
        $this->assertSame(['reference' => 'ST-2027-1', 'finding' => 'BE-2027-1', 'cause' => 'outage', 'since' => '2027-02-01', 'held' => 4], array_intersect_key($details, array_flip(['reference', 'finding', 'cause', 'since', 'held'])));
        $this->assertSame(1, DB::table('security_events')->where('action', 'system.sessions_ended')->count(), 'Wer angemeldet war, ist es nicht mehr.');
    }

    /** Auch eine Anmeldung über den Anbieter führt vor der Freigabe nicht hinein. */
    public function test_a_provider_does_not_open_a_locked_account(): void
    {
        $this->exit();
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $this->link('https://accounts.google.com', self::FORMER, 'sub-8');
        try {
            FederatedLogin::complete($request, new Identity('google', 'https://accounts.google.com', 'sub-8'), $this->accounts);
            $this->fail('Angemeldet trotz Sperre.');
        } catch (FederationFailed $e) {
            $this->assertSame('account_locked', $e->reason);
        }
    }

    /** Freigeben, dann löst die Kontoverwaltung die Verknüpfung: Erst danach gilt das Passwort. */
    public function test_each_account_is_released_on_its_own(): void
    {
        $this->exit();
        $this->assertFalse(AuthMode::returnsToLocal(self::TEACHER));
        $this->artisan('eduksx:anmeldemodus', ['--ids' => true])->expectsOutputToContain('gesperrte Konten: 4')->expectsOutput(self::TEACHER)->assertSuccessful()->run();
        $this->artisan('eduksx:anmeldemodus', ['--freigeben' => [self::TEACHER], '--kuerzel' => 'ab'])->expectsOutputToContain('--auftrag')->assertFailed()->run();
        $this->artisan('eduksx:anmeldemodus', ['--freigeben' => [self::TEACHER, self::LOCAL], '--auftrag' => 'AB-1', '--kuerzel' => 'ab'])->expectsOutputToContain('nicht gesperrt')->assertFailed()->run();
        $this->assertTrue(LocalExit::holds(self::TEACHER));

        $this->twoPeople('eduksx:anmeldemodus', ['--freigeben' => [self::TEACHER, self::LOCAL_ADMIN], '--auftrag' => 'AB-1'])->expectsOutputToContain('Freigegeben: 2')->assertSuccessful()->run();

        $this->assertTrue($this->signsIn(self::LOCAL_ADMIN));
        $this->assertFalse($this->signsIn(self::TEACHER), 'noch verknüpft');
        $this->assertTrue(AuthMode::returnsToLocal(self::TEACHER), 'Die Kontoverwaltung darf lösen.');
        $this->assertSame(2, DB::table('security_events')->where('action', 'auth.local_released')->count());
        DB::table(Federation::TABLE)->where('account_id', self::TEACHER)->delete();
        $this->assertTrue($this->signsIn(self::TEACHER));
        $this->assertFalse($this->signsIn(self::ADMIN), 'nicht freigegeben');

        $this->artisan('eduksx:anmeldemodus', ['--prune' => true])->assertSuccessful()->run();
        $this->assertEqualsCanonicalizing([self::ADMIN, self::FORMER], DB::table(LocalExit::TABLE)->pluck('account_id')->all());
        IdentityLinks::forgetAccount(self::ADMIN);
        $this->assertSame([self::FORMER], LocalExit::held());
    }

    /** Das erste Konto der Kontoverwaltung: Niemand könnte seine Verknüpfung in der Oberfläche lösen. */
    public function test_first_account_is_unlinked_on_the_server(): void
    {
        $this->exit();
        $this->twoPeople('eduksx:anmeldemodus', ['--freigeben' => [self::ADMIN], '--verknuepfung-loesen' => true, '--auftrag' => 'AB-2'])->expectsOutputToContain('Gelöste Verknüpfungen: 1')->assertSuccessful()->run();
        $this->assertTrue($this->signsIn(self::ADMIN));
        $this->assertSame(1, DB::table('security_events')->where('action', 'identity.unlinked')->where('target_id', self::ADMIN)->count());

        // auch nachträglich
        $this->twoPeople('eduksx:anmeldemodus', ['--freigeben' => [self::TEACHER], '--auftrag' => 'AB-3'])->assertSuccessful()->run();
        $this->assertFalse($this->signsIn(self::TEACHER));
        $this->twoPeople('eduksx:anmeldemodus', ['--freigeben' => [self::TEACHER], '--verknuepfung-loesen' => true, '--auftrag' => 'AB-4'])->assertSuccessful()->run();
        $this->assertTrue($this->signsIn(self::TEACHER));
    }

    /** Ein Passkey von früher führt nicht hinein; das Modul kennt die Sperre nicht. */
    public function test_an_old_passkey_does_not_open_a_locked_account(): void
    {
        $this->exit();
        $held = (new \ReflectionProperty(Passkeys::class, 'held'))->getValue();
        $this->assertSame([true, false], [$held(self::ADMIN), $held(self::LOCAL)]);
    }

    /** Ein anderer Anbieter als Ident hebt die Sperren nicht auf. */
    public function test_another_provider_keeps_the_locks(): void
    {
        $this->exit();
        $this->twoPeople('eduksx:anmeldemodus', ['--freigeben' => [self::LOCAL_ADMIN], '--auftrag' => 'AB-5'])->assertSuccessful()->run();
        $this->link('https://accounts.google.com', self::LOCAL_ADMIN, 'sub-7');
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn (): ?Authenticatable => $this->accounts->find(self::LOCAL_ADMIN));
        StepUp::confirmed($request);
        AuthMode::rememberProbe($request, 'google', self::LOCAL_ADMIN);
        AuthMode::switchTo($request, 'federated', $this->accounts->find(self::LOCAL_ADMIN) ?? throw new \LogicException);
        $this->assertCount(3, LocalExit::held());
    }

    /** In der Oberfläche gibt es den Notausgang nicht; die Rückkehr zu Ident verlangt die Probeanmeldung und beendet die Sperren. */
    public function test_only_on_the_server_and_back_with_a_probe(): void
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn (): ?Authenticatable => $this->accounts->find(self::ADMIN));
        $admin = $this->accounts->find(self::ADMIN) ?? throw new \LogicException;
        StepUp::confirmed($request);
        $refused = function (string $reason, string $mode) use ($request, $admin): void {
            try {
                AuthMode::switchTo($request, $mode, $admin);
                $this->fail('Erwartet: '.$reason);
            } catch (AuthModeRefused $e) {
                $this->assertSame($reason, $e->reason);
            }
        };
        $refused('exit_on_server', 'local');
        try {
            AuthMode::switchToLocalByCommand(self::EMERGENCY);
            $this->fail('Ohne Angaben umgeschaltet.');
        } catch (AuthModeRefused $e) {
            $this->assertSame('exit_on_server', $e->reason);
        }
        $this->exit();
        StepUp::confirmed($request);
        $refused('probe_missing', 'federated');
        $this->assertCount(4, LocalExit::held());

        AuthMode::rememberProbe($request, 'ident', self::ADMIN);
        AuthMode::switchTo($request, 'federated', $admin);
        $this->assertSame([], LocalExit::held());
        $this->assertFalse($this->signsIn(self::TEACHER));
    }

    public function test_discontinued_and_without_ident(): void
    {
        $arguments = array_diff_key(self::EXIT, ['--ausfall-seit' => 1]) + ['--eingestellt' => true];
        $this->twoPeople('eduksx:anmeldemodus', $arguments)->assertSuccessful()->run();
        $this->assertStringContainsString('discontinued', (string) DB::table('security_events')->where('action', 'auth.mode_changed')->value('details'));

        // Modul nur mit Google: AU4 betrifft es nicht
        config(['eduksx.federation.providers' => ['google' => config('eduksx.federation.providers.google')]]);
        DB::table(Federation::TABLE)->where('issuer', self::ISSUER)->delete();
        $this->assertTrue(LocalExit::concerns(), 'Das Protokoll kennt noch frühere Verknüpfungen mit Ident.');
        DB::table('security_events')->delete();
        $this->assertFalse(LocalExit::concerns());
        $this->assertNull(AuthMode::localRefusal());
    }

    public function test_missing_table_stops_the_exit(): void
    {
        Schema::drop(LocalExit::TABLE);
        $this->artisan('eduksx:anmeldemodus', self::EXIT + ['--kuerzel' => 'ab'])->expectsOutputToContain('eduksx-federation-migrations')->assertFailed()->run();
        $this->assertSame('federated', AuthMode::current());
        $this->assertFalse(LocalExit::holds(self::ADMIN));
    }
}
