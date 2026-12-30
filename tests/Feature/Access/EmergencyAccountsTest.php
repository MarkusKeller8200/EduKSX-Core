<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\EmergencyAccountSetup;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\PlatformRelease;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\PasswordRules;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Auth\Totp;
use EduKSX\Core\Console\EmergencyAccountCommand;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\AuthModeRefused;
use EduKSX\Core\Federation\EmergencyAccess;
use EduKSX\Core\Federation\EmergencyAccounts;
use EduKSX\Core\Federation\EmergencyNoticeMail;
use EduKSX\Core\Federation\Events\BreakGlassLogin;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\System\SystemCheck;
use EduKSX\Core\System\SystemChecks;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use Mockery;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Response;

/** Zwei Notfallkonten mit Befehl und Meldung (KONZEPT-ANMELDUNG NK1–NK6, #352). Alle Werte erfunden. */
final class EmergencyAccountsTest extends BesideIdentTestCase
{
    private const CONTACTS = 'technik@schule.example, leitung@schule.example';

    private const REFERENCE = 'GS-2026-352';

    private CoreEmergencyAccounts $accounts;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/passkeys');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['eduksx.federation.emergency_contacts' => self::CONTACTS, 'app.url' => 'https://modul.example.test/pfad']);
        $this->accounts = new CoreEmergencyAccounts([
            self::ADMIN => ['id' => self::ADMIN, 'password' => 'Passwort-0001', 'privileged' => true],
            self::PERSON => ['id' => self::PERSON, 'password' => 'Passwort-0002'],
        ]);
        Federation::accountsUsing($this->accounts);
    }

    protected function tearDown(): void
    {
        PasswordRules::flush();   // im Prozess zwischengespeichert, andere Tests setzen eine eigene Liste
        parent::tearDown();
    }

    /** @return array{login: string, password: string, secret: string} */
    private function store(int $number): array
    {
        $credentials = EmergencyAccountSetup::credentials($number);
        EmergencyAccountSetup::store($number, $credentials, 1, self::REFERENCE);

        return $credentials;
    }

    private function id(int $number): string
    {
        return (string) ($this->accounts->emergencyAccount($number)?->getAuthIdentifier() ?? throw new LogicException('Notfallkonto fehlt'));
    }

    private function switchMode(): void
    {
        $identity = new Identity('ident', self::ISSUER, 'sub-admin');
        if (IdentityLinks::accountFor($identity) === null) {
            IdentityLinks::link($identity, self::ADMIN);
        }
        $request = $this->signedIn(self::ADMIN);
        $request->setUserResolver(fn (): ?Authenticatable => $this->accounts->find(self::ADMIN));
        FederatedLogin::complete($request, $identity, $this->accounts);
        StepUp::confirmed($request);
        if (! DB::table(PlatformRelease::TABLE)->exists()) {
            self::releaseSwitch('federated', self::ADMIN, self::PERSON);
        }
        AuthMode::switchTo($request, 'federated', $this->accounts->find(self::ADMIN) ?? throw new LogicException);
    }

    private function assertSwitchRefused(string $message): void
    {
        try {
            $this->switchMode();
            $this->fail($message);
        } catch (AuthModeRefused $e) {
            $this->assertSame('emergency_missing', $e->reason, $message);
        }
        $this->assertSame('local', AuthMode::current());
    }

    /** @return array<string, mixed> */
    private static function lastEntry(string $action): array
    {
        $row = DB::table(SecurityLog::table())->where('action', $action)->orderByDesc('id')->first();
        self::assertNotNull($row, $action);

        return [...(array) $row, 'details' => json_decode((string) $row->details, true)];
    }

    /** @return list<string> */
    private static function checks(): array
    {
        config(['eduksx.system.checks' => ['emergency_accounts']]);

        return array_map(fn (SystemCheck $check): string => $check->status.': '.$check->hint, app(SystemChecks::class)->run());
    }

    private static function passkey(string $account, bool $synced): void
    {
        DB::table(Passkeys::TABLE)->insert(['id' => (string) Str::uuid7(), 'account_id' => $account, 'user_handle' => str_repeat('h', 20), 'credential_id' => Str::random(20),
            'public_key' => 'x', 'backup_eligible' => $synced, 'label' => 'Schlüssel', 'created_on' => '2026-12-23']);
    }

    /** Testliste 1: Umschalten verlangt zwei bereite Notfallkonten (NK1). */
    public function test_umschalten_verlangt_zwei_bereite_konten(): void
    {
        $this->assertSwitchRefused('keines');
        $this->store(1);
        $this->assertSwitchRefused('eines');
        $this->store(2);

        $account = $this->accounts->emergencyAccount(2) ?? throw new LogicException;
        $this->accounts->lockEmergencyAccount($account);
        $this->assertSwitchRefused('gesperrt');
        $this->store(2);
        $this->accounts->ready = false;
        $this->assertSwitchRefused('Riegel des Moduls');
        $this->accounts->ready = true;
        config(['eduksx.federation.emergency_contacts' => 'technik@schule.example, TECHNIK@schule.example, ungueltig']);
        $this->assertSwitchRefused('nur eine Funktionsadresse');
        config(['eduksx.federation.emergency_contacts' => self::CONTACTS]);

        $this->switchMode();
        $this->assertSame('federated', AuthMode::current());
    }

    /** NK3: zweiter Faktor Einmalcode oder gerätegebundener Passkey, nie ein synchronisierbarer; nie verknüpft (AN8). */
    public function test_bereit_nur_mit_zulaessigem_zweitem_faktor(): void
    {
        $this->assertSame('missing', EmergencyAccess::problem($this->accounts, 1));
        $this->store(1);
        $this->assertNull(EmergencyAccess::problem($this->accounts, 1));
        $this->accounts->change($this->id(1), ['code' => false]);
        $this->assertSame('factor', EmergencyAccess::problem($this->accounts, 1));
        self::passkey(strtoupper($this->id(1)), false);
        $this->assertNull(EmergencyAccess::problem($this->accounts, 1));
        self::passkey($this->id(1), true);
        $this->assertSame('synced_passkey', EmergencyAccess::problem($this->accounts, 1));

        $this->store(1);   // Zurücksetzen entfernt alle Passkeys
        $this->assertSame(0, DB::table(Passkeys::TABLE)->count());
        $this->assertNull(EmergencyAccess::problem($this->accounts, 1));
        $this->accounts->change($this->id(1), ['emergency' => false]);
        $this->assertSame('missing', EmergencyAccess::problem($this->accounts, 1));
    }

    /** Testliste 2: Der Anbieter fällt aus. */
    public function test_ausfall_des_anbieters(): void
    {
        $credentials = $this->store(1);
        $this->store(2);
        $this->switchMode();
        Http::fake(fn () => throw new RuntimeException('nicht erreichbar'));
        Event::fake([BreakGlassLogin::class]);

        $account = $this->accounts->emergencyAccount(1) ?? throw new LogicException;
        $this->assertTrue(AuthMode::attemptLocal($account, $credentials['password']));
        $this->assertTrue(AuthMode::requiresSecondFactor($account));
        $this->assertFalse(AuthMode::attemptLocal($this->accounts->find(self::PERSON), 'Passwort-0002'));
        AuthMode::localLoginSucceeded($account);

        Event::assertDispatchedTimes(BreakGlassLogin::class);
        $entry = self::lastEntry('breakglass.login');
        $this->assertSame([$this->id(1), $this->id(1), ['number' => 1, 'mode' => 'federated']], [$entry['actor_id'], $entry['target_id'], $entry['details']]);
        $this->assertSame(1, self::logged('breakglass.login'));
    }

    /** NK4 und Testliste 3: jede Anmeldung, auch im Modus `local`, mit Eintrag und Meldung an beide Adressen. */
    public function test_anmeldung_und_falscher_code_werden_gemeldet(): void
    {
        $this->store(1);
        Mail::fake();
        Event::fake([BreakGlassLogin::class]);
        $account = $this->accounts->emergencyAccount(1) ?? throw new LogicException;
        AuthMode::localLoginSucceeded($account);
        AuthMode::localLoginSucceeded($this->accounts->find(self::PERSON) ?? throw new LogicException);

        Event::assertNotDispatched(BreakGlassLogin::class);
        $this->assertSame('local', self::lastEntry('breakglass.login')['details']['mode']);
        $this->assertSame(1, self::logged('breakglass.login'));
        foreach (['technik@schule.example', 'leitung@schule.example'] as $address) {
            Mail::assertQueued(EmergencyNoticeMail::class, fn (EmergencyNoticeMail $mail): bool => $mail->hasTo($address) && $mail->event === 'login' && $mail->number === 1);
        }
        Mail::assertQueuedCount(2);

        EmergencyAccess::codeFailed($account);
        EmergencyAccess::codeFailed($account);
        EmergencyAccess::codeFailed($this->accounts->find(self::PERSON) ?? throw new LogicException);
        $this->assertSame(2, self::logged('breakglass.code_failed'));   // jeder Versuch steht im Protokoll
        $this->assertSame(['denied', 'ok'], [self::lastEntry('breakglass.code_failed')['result'], self::lastEntry('breakglass.login')['result']]);
        Mail::assertQueuedCount(4);   // die Meldung geht höchstens einmal je Stunde
        $this->travel(61)->minutes();
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(61));
        EmergencyAccess::codeFailed($account);
        Mail::assertQueuedCount(6);
    }

    /** NK5: nur Ereignis, Zeitpunkt, Instanz und Nummer; kein Link. */
    public function test_inhalt_der_meldung(): void
    {
        foreach (EmergencyAccess::EVENTS as $event) {
            $mail = new EmergencyNoticeMail($event, 2, '2026-12-23T08:00:00+00:00');
            $text = $mail->render();
            $this->assertStringContainsString('Notfallkonto 2', $text, $event);
            $this->assertStringContainsString('Instanz: modul.example.test', $text);
            $this->assertStringContainsString('23.12.2026, 09:00 Uhr', $text);
            $this->assertStringNotContainsString('http', $text);
            $this->assertStringNotContainsString('notfall.invalid', $text);
        }
        $this->assertSame('Notfallkonto 2 – modul.example.test', $mail->envelope()->subject);
        $this->expectException(\InvalidArgumentException::class);
        new EmergencyNoticeMail('unbekannt', 1, '2026-12-23T08:00:00+00:00');
    }

    /** Testliste 3: Ein Fehler beim Versand hält nichts auf und ist im Protokoll und auf der Systemseite sichtbar, ohne Adresse. */
    public function test_versandfehler_ist_sichtbar(): void
    {
        $this->store(1);
        $this->store(2);
        $this->assertSame(['ok: Notfallkonto 1: bereit', 'ok: Notfallkonto 2: bereit'], self::checks());

        Log::spy();
        Mail::shouldReceive('to')->twice()->andThrow(new RuntimeException('technik@schule.example abgelehnt'));
        AuthMode::localLoginSucceeded($this->accounts->emergencyAccount(1) ?? throw new LogicException);
        $this->assertSame(1, self::logged('breakglass.login'));
        $this->assertSame(2, self::logged('breakglass.notice_failed'));
        $this->assertSame(['number' => 1, 'event' => 'login'], self::lastEntry('breakglass.notice_failed')['details']);
        $this->assertStringNotContainsString('schule.example', (string) json_encode(DB::table(SecurityLog::table())->get()));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'eduksx.emergency.notice_failed' && $context === ['exception' => RuntimeException::class])->twice();
        $this->assertStringContainsString('nicht zugestellt: 2', self::checks()[2]);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(31));
        $this->assertCount(2, self::checks());
        (new EmergencyNoticeMail('login', 1, '2026-12-23T08:00:00+00:00'))->failed(new RuntimeException('x'));   // aus der Warteschlange
        $this->assertSame(3, self::logged('breakglass.notice_failed'));
    }

    /** Mit der Warteschlange «sync» meldet Laravel denselben Fehler zweimal; es bleibt bei einem Eintrag je Adresse. */
    public function test_versandfehler_mit_sync_nur_einmal(): void
    {
        $this->store(1);
        Mail::shouldReceive('to')->twice()->andReturnUsing(fn (): object => new class
        {
            public function queue(EmergencyNoticeMail $mail): void
            {
                $mail->failed(new RuntimeException('x'));
                throw new RuntimeException('x');
            }
        });
        AuthMode::localLoginSucceeded($this->accounts->emergencyAccount(1) ?? throw new LogicException);
        $this->assertSame(2, self::logged('breakglass.notice_failed'));
    }

    /** Anlegen und Zurücksetzen mit fester Rolle, Eintrag samt Auftrag und Meldung (NK2, NK4, MX10). */
    public function test_anlegen_und_zuruecksetzen(): void
    {
        $first = $this->store(1);
        $id = $this->id(1);
        $this->assertMatchesRegularExpression('/^notfall-1-[a-z0-9]{10}@notfall\.invalid$/', $first['login']);
        $this->assertSame(24, strlen($first['password']));
        $entry = self::lastEntry('breakglass.created');
        $this->assertSame([$id, self::REFERENCE, 'console', ['number' => 1, 'mode' => 'local']], [$entry['target_id'], $entry['reason'], $entry['actor_type'], $entry['details']]);
        $this->assertSame(['signin_repair'], array_column(PlatformAssignments::effective($id), 'role'));
        Mail::assertQueuedCount(2);

        $second = $this->store(1);
        $this->assertSame($id, $this->id(1));
        $this->assertNotSame($first['password'], $second['password']);
        $this->assertSame([1, 1], [self::logged('breakglass.reset'), self::logged('access.platform.emergency_removed')]);
        $this->assertSame(1, DB::table(PlatformAssignments::TABLE)->where('subject', $id)->where('state', 'active')->count());
        $all = (string) json_encode(DB::table(SecurityLog::table())->get());
        foreach ([...array_values($first), ...array_values($second)] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    /** Ohne eingetragene Rolle oder ohne lokale Plattformrollen entsteht nur das Konto; Zurücksetzen geht im Notfall immer. */
    public function test_ohne_feste_rolle(): void
    {
        $this->store(1);
        config(['eduksx.access_state.local_with_ident' => false]);
        $this->store(1);
        $this->assertSame(1, self::logged('breakglass.reset'));
        $this->assertSame(0, self::logged('access.platform.emergency_removed'));
        self::passkey($this->id(1), true);   // Zurücksetzen entfernt Passkeys auch ohne Rolle
        $this->store(1);
        $this->assertSame(0, DB::table(Passkeys::TABLE)->count());
        $account = $this->accounts->emergencyAccount(1) ?? throw new LogicException;
        self::refused(fn () => EmergencyAccountSetup::remove(1, $account, self::REFERENCE));
        $this->assertNotNull($this->accounts->emergencyAccount(1));
        self::refused(fn () => EmergencyAccountSetup::lock(1, $account, 'Notiz zur Person'));   // nie ohne Auftrag, auch nicht am Befehl vorbei
        self::refused(fn () => EmergencyAccountSetup::remove(3, $account, self::REFERENCE));
        $this->assertNotSame('locked', EmergencyAccess::problem($this->accounts, 1));
        $this->assertFalse(EmergencyAccountSetup::lock(1, $account, self::REFERENCE));   // gesperrt, die Rolle bleibt stehen
        $this->assertSame('locked', EmergencyAccess::problem($this->accounts, 1));
        $this->assertSame(['number' => 1], self::lastEntry('breakglass.role_kept')['details']);

        config(['eduksx.access_state.local_with_ident' => true, 'eduksx.access_platform.emergency_role' => null]);
        $this->store(2);
        $this->assertSame([], PlatformAssignments::effective($this->id(2)));
    }

    /** #549: Fallen Protokoll und Meldung zugleich aus, erfährt es der Betrieb ausserhalb der Datenbank, ohne Personendaten. */
    public function test_ausfall_von_protokoll_und_meldung_ist_erkennbar(): void
    {
        $file = storage_path('app/eduksx/notfallkonto-ausfall');
        File::delete($file);
        $this->beforeApplicationDestroyed(fn () => File::delete($file));
        $this->store(1);
        $this->store(2);
        $account = $this->accounts->emergencyAccount(1) ?? throw new LogicException;
        $broken = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$broken): void {
            if ($broken && str_starts_with($sql, 'insert') && str_contains($sql, SecurityLog::table())) {
                throw new RuntimeException('gestört');
            }
        });
        $mail = true;
        Mail::shouldReceive('to')->andReturnUsing(function () use (&$mail): object {
            return $mail ? throw new RuntimeException('technik@schule.example abgelehnt') : Mockery::mock(['queue' => null]);
        });

        $mail = false;
        AuthMode::localLoginSucceeded($account);
        $this->assertFileDoesNotExist($file, 'nur das Protokoll gestört: Die Meldung ging hinaus');

        $mail = true;
        Log::spy();
        AuthMode::localLoginSucceeded($account);
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context): bool => $message === 'eduksx.emergency.unnoticed' && $context === ['event' => 'login', 'number' => 1])->twice();
        $this->assertSame(CarbonImmutable::now()->getTimestamp()."\n", File::get($file), 'nur der Zeitpunkt');
        $this->assertStringContainsString('zugleich ausgefallen', self::checks()[2]);
        $this->assertStringStartsWith('error: ', self::checks()[2]);

        $broken = false;
        AuthMode::localLoginSucceeded($account);
        $this->assertCount(1, EmergencyAccess::unnoticed(), 'nur die Meldung gestört: steht im Protokoll');

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(31));
        $this->assertSame([], EmergencyAccess::unnoticed());
    }

    public function test_auch_ein_gestoertes_anwendungsprotokoll_haelt_die_anmeldung_nicht_auf(): void
    {
        $this->store(1);
        $this->beforeApplicationDestroyed(fn () => File::delete(storage_path('app/eduksx/notfallkonto-ausfall')));
        Schema::drop(SecurityLog::table());
        Mail::shouldReceive('to')->andThrow(new RuntimeException('x'));
        Log::shouldReceive('warning', 'critical')->andThrow(new RuntimeException('Platte voll'));
        AuthMode::localLoginSucceeded($this->accounts->emergencyAccount(1) ?? throw new LogicException);
        $this->assertCount(1, EmergencyAccess::unnoticed(), 'auch ohne eingerichtetes Protokoll');
    }

    /** Ein gestörtes Protokoll hält weder Anmeldung noch Sperre auf; die Meldung geht trotzdem hinaus. */
    public function test_gestoertes_protokoll_haelt_nichts_auf(): void
    {
        $this->store(1);
        Mail::fake();
        Log::spy();
        $account = $this->accounts->emergencyAccount(1) ?? throw new LogicException;
        $broken = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$broken): void {
            if ($broken && str_starts_with($query, 'insert into "'.SecurityLog::table().'"')) {
                throw new RuntimeException('gestört');
            }
        });
        try {
            AuthMode::localLoginSucceeded($account);
            Cache::shouldReceive('add')->andThrow(new RuntimeException('gestört'));
            EmergencyAccess::codeFailed($account);
            $this->assertFalse(EmergencyAccountSetup::lock(1, $account, self::REFERENCE));   // auch der Entzug der Rolle braucht seinen Eintrag
        } finally {
            $broken = false;
        }
        $this->assertSame('locked', EmergencyAccess::problem($this->accounts, 1));
        Mail::assertQueuedCount(6);
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context): bool => $message === 'eduksx.emergency.not_logged' && ! str_contains((string) json_encode($context), 'gestört'))->times(4);
    }

    /** NK1: Ein drittes Notfallkonto und zwei Nummern für dasselbe Konto fallen auf. */
    public function test_weiteres_notfallkonto_wird_gemeldet(): void
    {
        $this->accounts->change(self::PERSON, ['emergency' => true]);
        $account = $this->accounts->find(self::PERSON) ?? throw new LogicException;
        AuthMode::localLoginSucceeded($account);
        EmergencyAccess::codeFailed($account);
        $this->assertSame(0, self::lastEntry('breakglass.login')['details']['number']);
        Mail::assertQueued(EmergencyNoticeMail::class, fn (EmergencyNoticeMail $mail): bool => str_contains($mail->render(), 'Nicht vorgesehenes Notfallkonto'));
        Mail::assertQueuedCount(4);

        $this->store(1);
        $this->accounts->same = true;
        $this->assertNull(EmergencyAccess::problem($this->accounts, 2));
        $this->assertFalse(EmergencyAccess::ready($this->accounts));
    }

    /** Der Text eines Datenbankfehlers enthält die Werte der Abfrage und erscheint darum nirgends. */
    public function test_datenbankfehler_ohne_geheimnisse(): void
    {
        $this->accounts->failing = true;
        Log::spy();
        [$status, $output] = $this->dialogue('anlegen', function (string $shown): string {
            preg_match('/Authenticator-App: ([A-Z2-7 ]+)/', $shown, $found);

            return Totp::code(str_replace(' ', '', $found[1] ?? ''));
        });
        $this->assertSame(1, $status);
        $this->assertStringContainsString('Die Datenbank hat den Schritt abgewiesen', $output);
        $this->assertStringNotContainsString('geheimer-hash', $output);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => array_keys($context) === ['action', 'number', 'code'])->once();
    }

    /** Speichert das Modul nicht vollständig, bleibt nichts zurück und nichts geht hinaus. */
    public function test_unvollstaendig_gespeichert_wird_verworfen(): void
    {
        $this->accounts->broken = true;
        try {
            DB::transaction(fn () => $this->store(1));
            $this->fail('Hätte scheitern müssen.');
        } catch (LogicException) {
        }
        $this->assertSame(0, self::logged('breakglass.created'));
        Mail::assertNothingQueued();
    }

    public function test_sperren_und_entfernen(): void
    {
        $this->store(1);
        $id = $this->id(1);
        $this->artisan('eduksx:notfallkonto', ['aktion' => 'sperren', 'nummer' => '1', '--auftrag' => self::REFERENCE, '--kuerzel' => 'ab'])->assertSuccessful();
        $this->assertSame('locked', EmergencyAccess::problem($this->accounts, 1));
        $this->assertSame([], PlatformAssignments::effective($id));
        $this->artisan('eduksx:notfallkonto', ['aktion' => 'entfernen', 'nummer' => '1', '--auftrag' => self::REFERENCE, '--kuerzel' => 'ab'])
            ->expectsConfirmation('Notfallkonto 1 endgültig entfernen?', 'no')->assertFailed();
        $this->assertNotNull($this->accounts->emergencyAccount(1));
        $this->artisan('eduksx:notfallkonto', ['aktion' => 'entfernen', 'nummer' => '1', '--auftrag' => self::REFERENCE, '--kuerzel' => 'ab'])
            ->expectsConfirmation('Notfallkonto 1 endgültig entfernen?', 'yes')->assertSuccessful();
        $this->assertNull($this->accounts->emergencyAccount(1));
        $this->assertSame([$id, self::REFERENCE], [self::lastEntry('breakglass.removed')['target_id'], self::lastEntry('breakglass.removed')['reason']]);
        $this->assertSame([1, 1], [self::logged('breakglass.locked'), self::logged('breakglass.removed')]);
        Mail::assertQueuedCount(8);   // dazu die Meldung zum abgebrochenen Entfernen an beide Adressen (#555)
    }

    public function test_befehl_weist_unvollstaendiges_ab(): void
    {
        $command = 'eduksx:notfallkonto';
        $this->artisan($command, ['aktion' => 'anlegen', 'nummer' => '1'])->expectsOutputToContain('--auftrag')->assertFailed();
        $this->artisan($command, ['aktion' => 'anlegen', 'nummer' => '3', '--auftrag' => self::REFERENCE, '--kuerzel' => 'ab'])->expectsOutputToContain('1 oder 2')->assertFailed();
        $this->artisan($command, ['aktion' => 'loeschen', 'nummer' => '1', '--auftrag' => self::REFERENCE, '--kuerzel' => 'ab'])->assertFailed();
        $this->artisan($command, ['aktion' => 'zuruecksetzen', 'nummer' => '1', '--auftrag' => self::REFERENCE, '--kuerzel' => 'ab'])->expectsOutputToContain('besteht nicht')->assertFailed();
        $this->artisan($command, ['aktion' => 'anlegen', 'nummer' => '1', '--auftrag' => self::REFERENCE, '--kuerzel' => 'ab', '--no-interaction' => true])->expectsOutputToContain('Bildschirm')->assertFailed();
        $this->artisan($command)->expectsOutputToContain('nicht eingerichtet')->assertFailed();
        config(['eduksx.federation.emergency_contacts' => null]);
        $this->artisan($command, ['aktion' => 'anlegen', 'nummer' => '1', '--auftrag' => self::REFERENCE, '--kuerzel' => 'ab'])->expectsOutputToContain('EDUKSX_EMERGENCY_CONTACTS')->assertFailed();
        $this->assertNotSame([], self::refused(fn () => $this->store(1)));
        $this->assertNull($this->accounts->emergencyAccount(1));

        config(['eduksx.federation.emergency_contacts' => self::CONTACTS]);
        $this->store(1);
        $this->store(2);
        $this->artisan($command)->expectsOutputToContain('Notfallkonto 2: bereit')->assertSuccessful();
        $this->artisan($command, ['aktion' => 'anlegen', 'nummer' => '1', '--auftrag' => self::REFERENCE, '--kuerzel' => 'ab'])->expectsOutputToContain('besteht schon')->assertFailed();
        Federation::accountsUsing(new BesideAccounts([]));
        $this->artisan($command)->expectsOutputToContain('nicht über den Core')->assertFailed();
        $this->assertSame([], self::checks());
    }

    /** Gespeichert wird erst nach richtigem Code; nach drei falschen bleibt alles beim Alten (NK2). */
    public function test_befehl_legt_nach_richtigem_code_an(): void
    {
        [$status, $output] = $this->dialogue('anlegen', fn (string $shown): string => '000000x');
        $this->assertSame(1, $status);
        $this->assertStringContainsString('nichts gespeichert', $output);
        $this->assertNull($this->accounts->emergencyAccount(1));

        $attempt = 0;
        [$status, $output] = $this->dialogue('anlegen', function (string $shown) use (&$attempt): string {
            preg_match('/Authenticator-App: ([A-Z2-7 ]+)/', $shown, $found);

            return ++$attempt === 1 ? 'falsch' : Totp::code(str_replace(' ', '', $found[1] ?? ''));
        });
        $this->assertSame(0, $status, $output);
        $this->assertNull(EmergencyAccess::problem($this->accounts, 1));
        preg_match('/Passwort: (\S+)/', $output, $password);
        $account = $this->accounts->emergencyAccount(1) ?? throw new LogicException;
        $this->assertTrue($this->accounts->verifyPassword($account, $password[1] ?? ''));
        $this->assertGreaterThan(0, $this->accounts->step($this->id(1)), 'Der Code gilt nicht nochmals.');
    }

    /** Ein verknüpftes Notfallkonto: Die Ursache steht da, bevor Zugangsdaten erscheinen. */
    public function test_verknuepftes_konto_laesst_sich_nicht_zuruecksetzen(): void
    {
        $this->store(1);
        $id = $this->id(1);
        $this->accounts->change($id, ['emergency' => false]);   // vorher ein gewöhnliches, verknüpftes Konto
        IdentityLinks::link(new Identity('ident', self::ISSUER, 'sub-notfall'), $id);
        $this->accounts->change($id, ['emergency' => true]);
        $this->assertSame('linked', EmergencyAccess::problem($this->accounts, 1));
        $this->assertStringContainsString('mit einem Anbieter verknüpft', self::checks()[0]);
        $this->artisan('eduksx:notfallkonto', ['aktion' => 'zuruecksetzen', 'nummer' => '1', '--auftrag' => self::REFERENCE, '--kuerzel' => 'ab'])->expectsOutputToContain('Beantragt')->assertSuccessful();
        [$status, $output] = $this->dialogue('zuruecksetzen', fn (string $shown): string => throw new LogicException('fragt nicht nach dem Code'));
        $this->assertSame(1, $status);
        $this->assertStringContainsString('zuerst die Verknüpfung lösen', $output);
        $this->assertStringNotContainsString('Passwort', $output);
        $this->expectException(AssignmentRefused::class);
        $this->store(1);
    }

    /** Systemseite: im Modus local ein Hinweis, danach ein Fehler. */
    public function test_systemseite(): void
    {
        $this->assertStringStartsWith('ok: nicht eingerichtet', self::checks()[0]);
        $this->store(1);
        $this->assertSame(['ok: Notfallkonto 1: bereit', 'warning: Notfallkonto 2: nicht eingerichtet'], self::checks());
        self::mode('federated');
        config(['eduksx.federation.emergency_contacts' => '']);
        $checks = self::checks();
        $this->assertSame('error: Notfallkonto 2: nicht eingerichtet', $checks[1]);
        $this->assertStringStartsWith('error: EDUKSX_EMERGENCY_CONTACTS', $checks[2]);
    }

    /** @return array{0: int, 1: string} */
    private function dialogue(string $action, \Closure $answer): array
    {
        $output = new BufferedOutput;
        AnswerStream::$shown = '';
        AnswerStream::$answer = function () use ($output, $answer): string {
            AnswerStream::$shown .= $output->fetch();

            return $answer(AnswerStream::$shown);
        };
        if (! in_array('eduksx-antwort', stream_get_wrappers(), true)) {
            stream_wrapper_register('eduksx-antwort', AnswerStream::class);
        }
        $input = new ArrayInput(['aktion' => $action, 'nummer' => '1', '--auftrag' => self::REFERENCE, '--kuerzel' => 'cd', '--bestaetigen' => true]);
        $input->setStream(fopen('eduksx-antwort://', 'r') ?: throw new LogicException);
        $input->setInteractive(true);
        $command = new EmergencyAccountCommand;
        $command->setLaravel($this->app ?? throw new LogicException);
        $status = $command->run($input, $output);

        return [$status, AnswerStream::$shown.$output->fetch()];
    }
}

/** Eingabe, die auf das Gezeigte antwortet: Der Code hängt vom Schlüssel auf der Konsole ab. */
final class AnswerStream
{
    public static ?\Closure $answer = null;

    public static string $shown = '';

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        return self::$answer === null ? '' : (self::$answer)()."\n";
    }

    public function stream_eof(): bool
    {
        return false;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
    }
}

/** Kontomodell eines Moduls, das seine Notfallkonten über den Core führt. */
final class CoreEmergencyAccounts implements AccountResolver, EmergencyAccounts
{
    public bool $ready = true;

    public bool $broken = false;

    public bool $same = false;

    public bool $failing = false;

    /** @param  array<string, array<string, mixed>>  $accounts */
    public function __construct(private array $accounts) {}

    /** @param  array<string, mixed>  $values */
    public function change(string $id, array $values): void
    {
        $this->accounts[$id] = [...$this->accounts[$id], ...$values];
    }

    public function step(string $id): int
    {
        return (int) $this->accounts[$id]['step'];
    }

    public function emergencyAccount(int $number): ?Authenticatable
    {
        $number = $this->same ? 1 : $number;
        foreach ($this->accounts as $account) {
            if (($account['number'] ?? null) === $number) {
                return new GenericUser($account);
            }
        }

        return null;
    }

    public function storeEmergencyAccount(int $number, string $login, string $password, string $totpSecret, int $totpStep): Authenticatable
    {
        if ($this->failing) {
            throw new QueryException('testing', 'insert into users (password) values (?)', ['geheimer-hash'], new RuntimeException('doppelt'));
        }
        $id = (string) ($this->emergencyAccount($number)?->getAuthIdentifier() ?? Str::uuid7());
        $this->accounts[$id] = ['id' => $id, 'number' => $number, 'login' => $login, 'password' => $password, 'code' => ! $this->broken, 'step' => $totpStep,
            'emergency' => true, 'privileged' => true, 'locked' => false];

        return new GenericUser($this->accounts[$id]);
    }

    public function hasEmergencyCode(Authenticatable $account): bool
    {
        return (bool) ($account->code ?? false);
    }

    public function lockEmergencyAccount(Authenticatable $account): void
    {
        $this->change((string) $account->getAuthIdentifier(), ['locked' => true]);
    }

    public function removeEmergencyAccount(Authenticatable $account): void
    {
        unset($this->accounts[(string) $account->getAuthIdentifier()]);
    }

    public function find(string $accountId): ?Authenticatable
    {
        return isset($this->accounts[$accountId]) ? new GenericUser($this->accounts[$accountId]) : null;
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        return null;
    }

    public function isLocked(Authenticatable $account): bool
    {
        return (bool) ($account->locked ?? false);
    }

    public function isPrivileged(Authenticatable $account): bool
    {
        return (bool) ($account->privileged ?? false);
    }

    public function verifyPassword(Authenticatable $account, string $password): bool
    {
        return $account->getAuthPassword() === $password;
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
        return ($this->accounts[(string) $account->getAuthIdentifier()]['external'] ?? false) === true;
    }

    public function emergencyAccountsReady(): bool
    {
        return $this->ready;
    }

    public function revokeLocalSessions(Authenticatable $except): void {}

    public function deactivate(string $accountId): void {}

    public function activeAccountIds(): iterable
    {
        return array_keys($this->accounts);
    }
}
