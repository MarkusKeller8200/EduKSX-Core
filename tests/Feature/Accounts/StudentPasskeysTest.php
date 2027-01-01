<?php

namespace EduKSX\Core\Tests\Feature\Accounts;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Accounts\AccountManagement;
use EduKSX\Core\Accounts\AccountManagementMail;
use EduKSX\Core\Accounts\ManagedAccounts;
use EduKSX\Core\Accounts\PasskeyAccounts;
use EduKSX\Core\Accounts\PasskeyExceptions;
use EduKSX\Core\Accounts\PasskeyMail;
use EduKSX\Core\Accounts\PasskeyRequirement;
use EduKSX\Core\Accounts\PasskeySetup;
use EduKSX\Core\Accounts\PasskeyStep;
use EduKSX\Core\Accounts\StudentPasskeys;
use EduKSX\Core\Auth\PasskeyFailed;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\PasswordRules;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\Fixtures\PrResolver;
use EduKSX\Core\Tests\Fixtures\PrStudentAccounts;
use EduKSX\Core\Tests\Fixtures\PrUser;
use EduKSX\Core\Tests\Fixtures\SoftAuthenticator;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Passkey-Pflicht für Lernende (#424, KONZEPT-ANMELDUNG §3e). Nur erfundene Daten. */
final class StudentPasskeysTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-0000000000aa';

    private const LONG = 'ein recht langes Passwort';

    private PrUser $admin;

    private PrUser $teacher;

    private PrUser $student;

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'account-management', 'account-passkeys', 'student-passkeys', 'passkeys', 'federation'] as $area) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$area);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.url', 'https://schule.example');
        $app['config']->set('eduksx.account_management.contact', 'kontrolle@schule.example');
        $admin = ['accounts.view', 'accounts.reset_factor', 'accounts.passkey_exception', 'accounts.student_passkey_duty'];
        $app['config']->set('eduksx.access', [
            'abilities' => array_fill_keys([...$admin, 'accounts.student_passkey_confirm'], ['scope_action' => 'admin']),
            'roles' => ['reader' => [], 'teacher' => ['accounts.student_passkey_confirm'], 'admin' => $admin],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->later(0, CarbonImmutable::parse('2027-01-04T08:00:00Z'));
        PrUser::table();
        $this->app->bind(PasskeyAccounts::class, PrStudentAccounts::class);
        $this->app->bind(ManagedAccounts::class, PrStudentAccounts::class);
        PrResolver::$ready = 2;
        PrStudentAccounts::$contact = 'schulleitung@schule.example';
        Federation::accountsUsing(new PrResolver);
        Abilities::registerGates(fn (PrUser $u): array => [$u->role]);
        Mail::fake();
        $this->admin = $this->user(1, 'admin', 'staff', []);
        $this->teacher = $this->user(2, 'teacher', 'staff', ['7a', '7b']);
        $this->student = $this->user(3, 'reader', 'student', ['7a']);
        $this->givePasskey($this->admin);
    }

    protected function tearDown(): void
    {
        PasswordRules::flush();
        Federation::accountsUsing(null);
        PrStudentAccounts::$classes = [];
        parent::tearDown();
    }

    /** @param  list<string>  $classes */
    private function user(int $n, string $role = 'reader', string $groups = 'student', array $classes = ['7a'], array $values = []): PrUser
    {
        $user = new PrUser;
        $user->forceFill([...['id' => sprintf('0193a1b2-0000-7000-8000-%012d', $n), 'role' => $role, 'groups' => $groups, 'organization_id' => self::ORG, 'email' => "person{$n}@schule.example",
            'password' => self::LONG, 'created_at' => CarbonImmutable::parse('2026-01-01'), 'privileged' => $role === 'admin'], ...$values])->save();
        PrStudentAccounts::$classes[$user->id] = $classes;

        return $user;
    }

    /** Jede Anfrage mit eigener Sitzung: ein Gerät je Aufruf */
    private function request(?PrUser $user = null, bool $fresh = true, bool $passkey = false): Request
    {
        $request = Request::create('https://schule.example/konto', 'POST');
        $request->setLaravelSession(new Store('geraet', new ArraySessionHandler(120)));
        if ($user !== null) {
            $request->setUserResolver(fn (): PrUser => $user);
            if ($fresh) {
                StepUp::confirmed($request, $passkey);
            }
        }

        return $request;
    }

    private function students(): StudentPasskeys
    {
        return app(StudentPasskeys::class);
    }

    private function givePasskey(PrUser $user, bool $synced = false): void
    {
        $request = $this->request();
        Passkeys::register($request, $user->id, (new SoftAuthenticator(backupEligible: $synced))->register(Passkeys::registrationOptions($request, $user->id, $user->email, confirmed: true)), 'Laptop');
        DB::table(Passkeys::TABLE)->where('account_id', $user->id)->update(['last_used_on' => now()->toDateString()]);
    }

    private function on(?string $group = null): void
    {
        $this->students()->enable($this->request($this->admin), $group, true);
    }

    private function later(int $days, ?CarbonImmutable $from = null): void
    {
        $this->travelTo($now = ($from ?? CarbonImmutable::now())->addDays($days));
        CarbonImmutable::setTestNow($now);
    }

    private function step(PrUser $user, bool $code = false): PasskeyStep
    {
        return app(PasskeyRequirement::class)->afterPassword($user->id, $code);
    }

    private function confirm(PrUser $account, string $number, ?PrUser $teacher = null, bool $fresh = true): void
    {
        $this->students()->confirm($this->request($teacher ?? $this->teacher, $fresh), $account->id, $number);
    }

    /** @return array{account_id: string, recovery_codes: list<string>, passkeys: int} */
    private function finish(Request $device, bool $synced = false): array
    {
        $setup = app(PasskeySetup::class);

        return $setup->complete($device, (new SoftAuthenticator(backupEligible: $synced))->register($setup->options($device)), 'Schulgerät');
    }

    private function assertDenied(string $message, callable $step): void
    {
        try {
            $step();
            $this->fail('Erwartet: '.$message);
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, implode(' ', $e->validator->errors()->all()));
        }
    }

    /** @return list<array<string, mixed>> */
    private static function details(string $action): array
    {
        return array_values(DB::table(SecurityLog::table())->where('action', $action)->orderBy('id')->pluck('details')->map(fn (mixed $d): array => (array) json_decode((string) $d, true))->all());
    }

    public function test_einschalten_nur_bewusst_und_ohne_gefahr_sich_auszusperren(): void
    {
        $on = fn (PrUser $u, bool $confirmed = true, bool $fresh = true, ?string $group = null) => $this->students()->enable($this->request($u, $fresh), $group, $confirmed);
        $this->assertDenied('fehlt das Recht', fn () => $on($this->teacher));
        $this->assertDenied('zweiten Faktor', fn () => $on($this->admin, fresh: false));
        $this->assertDenied('Gerät oder einen Sicherheitsschlüssel', fn () => $on($this->admin, confirmed: false));
        $this->assertDenied('Diese Gruppe', fn () => $on($this->admin, group: '9z'));
        PrStudentAccounts::$contact = null;
        PrResolver::$ready = 1;
        $this->assertDenied('Notfallkonten bereit sein. Für die tägliche Zusammenfassung', fn () => $on($this->admin));
        PrStudentAccounts::$contact = 'schulleitung@schule.example';
        PrResolver::$ready = 2;
        $this->assertNull($this->students()->dueAt($this->student->id), 'ab Werk aus');
        $on($this->admin, group: '7b');
        $on($this->admin, group: '7b');
        $this->assertNull($this->students()->dueAt($this->student->id), 'andere Klasse');
        $on($this->admin);
        $this->assertSame([['7b'], [null]], array_map(fn (array $row): array => [$row['group_id']], $this->students()->enabledFor($this->request($this->admin))));
        $this->assertSame('2027-02-03', $this->students()->dueAt($this->student->id)?->toDateString());
        $this->assertNull($this->students()->dueAt($this->teacher->id));
        $this->assertNull(app(PasskeyRequirement::class)->dueAt($this->student->id), 'die Wege der Erwachsenen bleiben zu');
        $this->assertTrue(app(PasskeyRequirement::class)->applies($this->student->id));
        $this->assertSame([['to' => 'on', 'scope' => 'group', 'group' => '7b', 'devices_confirmed' => true], ['to' => 'on', 'scope' => 'organization', 'devices_confirmed' => true]], self::details('passkey.student_duty_changed'));

        $this->assertDenied('mit dem Passkey', fn () => $this->students()->disable($this->request($this->admin), null));
        $this->students()->disable($this->request($this->admin, passkey: true), null);
        $this->assertNull($this->students()->dueAt($this->student->id));
        $this->assertSame(PasskeyStep::Open, $this->step($this->student));
    }

    public function test_im_modus_ueber_den_anbieter_gilt_die_pflicht_nicht(): void
    {
        $this->on();
        DB::table('auth_mode_changes')->insert(['id' => (string) Str::uuid7(), 'mode' => 'federated', 'provider' => 'ident', 'changed_at' => now(), 'reason' => 'probe']);
        $this->assertNull($this->students()->dueAt($this->student->id));
        $this->assertDenied('über den Anbieter', fn () => $this->on('7a'));
    }

    public function test_erste_einrichtung_mit_passwort_und_lehrperson(): void
    {
        $this->on();
        $this->assertSame(PasskeyStep::Prompt, $this->step($this->student));
        $device = $this->request();
        $this->assertDenied('stimmen nicht', fn () => $this->students()->request($device, 'kennung', $this->student->id, 'falsch'));
        $this->assertDenied('stimmen nicht', fn () => $this->students()->request($device, 'kennung', null, self::LONG));
        $number = $this->students()->request($device, 'kennung', $this->student->id, self::LONG);
        $this->assertSame(['status' => 'waiting', 'number' => $number], $this->students()->status($device));
        $this->assertDenied('noch nicht bestätigt', fn () => $this->students()->start($copy = tap($this->request(), fn (Request $r) => $r->session()->put($device->session()->all()))));
        $this->assertSame([[$this->student->id, 'first']], array_map(fn (array $w): array => [$w['account_id'], $w['kind']], $this->students()->waiting($this->request($this->teacher, fresh: false))));
        $this->confirm($this->student, $number);
        $this->assertSame('confirmed', $this->students()->status($device)['status'] ?? null);
        $this->assertDenied('abgelaufen', fn () => $this->students()->start($this->request()));
        $this->students()->start($device);
        $this->assertSame(['new_password' => false], app(PasskeySetup::class)->pending($device));
        try {
            $this->finish($device, synced: true);
            $this->fail('synchronisierter Passkey angenommen');
        } catch (PasskeyFailed $e) {
            $this->assertSame('synced_not_allowed', $e->reason);
        }
        $this->assertSame(self::LONG, $this->student->refresh()->password, 'erst mit dem ersten Passkey gelöscht');
        $result = $this->finish($device);
        $this->assertSame([[], 1], [$result['recovery_codes'], $result['passkeys']]);
        $this->assertSame(['', 0], [$this->student->refresh()->password, $this->student->sessions]);
        $this->assertSame(PasskeyStep::Passkey, $this->step($this->student), 'kein Passwort als Rückfall');
        $this->assertFalse(app(PasskeySetup::class)->needsBackup($this->student->id));
        $this->assertSame([['via' => 'teacher', 'code_removed' => false]], self::details('passkey.setup_completed'));
        $this->assertSame(['first'], array_column(StudentPasskeys::resets($this->student->id), 'kind'));
    }

    public function test_zuruecksetzen_im_unterricht(): void
    {
        $this->on();
        $this->givePasskey($this->student);
        $device = $this->request();
        $number = $this->students()->request($device, 'kennung', $this->student->id);
        $foreign = $this->request();
        $this->students()->request($foreign, 'kennung', $this->student->id);   // jemand anders nennt dieselbe Kennung
        $this->confirm($this->student, $number);
        $this->assertSame(['confirmed', 'waiting'], [$this->students()->status($device)['status'] ?? null, $this->students()->status($foreign)['status'] ?? null]);
        $this->assertSame([0, '', 0], [Passkeys::count($this->student->id), $this->student->refresh()->password, $this->student->sessions]);
        // nicht fertig eingerichtet: neue Anfrage auch in der Frist ohne Passwort
        $device = $this->request();
        $this->confirm($this->student, $this->students()->request($device, 'kennung', $this->student->id));
        $this->students()->start($device);
        $this->finish($device);
        $this->assertSame(1, Passkeys::count($this->student->id));
        $this->assertCount(2, StudentPasskeys::resets($this->student->id));
    }

    public function test_wer_bestaetigen_darf(): void
    {
        $this->on();
        $this->later(31);
        $this->assertSame(PasskeyStep::Setup, $this->step($this->student), 'nach der Frist meldet das Passwort nicht mehr an');
        $number = $this->students()->request($device = $this->request(), 'kennung', $this->student->id);
        $other = $this->user(4, 'teacher', 'staff', ['8c']);
        $pupil = $this->user(5, 'teacher', 'student', ['7a']);
        foreach ([$other, $pupil] as $person) {
            $this->assertDenied('können Sie nicht bestätigen', fn () => $this->confirm($this->student, $number, $person));
        }
        $this->assertSame([], $this->students()->waiting($this->request($other)));
        $this->assertDenied('zweiten Faktor', fn () => $this->confirm($this->student, $number, fresh: false));
        $this->assertDenied('fehlt das Recht', fn () => $this->confirm($this->student, $number, $this->admin));
        $adult = $this->user(6, 'reader', 'student,guardian');
        $this->assertDenied('können Sie nicht bestätigen', fn () => $this->confirm($adult, $number));
        $wrong = $number === '000000' ? '000001' : '000000';
        foreach ([1, 2, 3] as $i) {
            $this->assertDenied('Kennzahl stimmt nicht', fn () => $this->confirm($this->student, $wrong));
        }
        $this->assertDenied('Kennzahl stimmt nicht', fn () => $this->confirm($this->student, $number));
        $this->assertSame('waiting', $this->students()->status($device)['status'] ?? null);
        $this->assertCount(4, self::details('passkey.student_refused'));
        for ($i = 0; $i < StudentPasskeys::RESETS_PER_DAY; $i++) {
            Cache::flush();   // Grenze je Konto und Adresse, hier nicht gemeint
            $this->confirm($this->student, $this->students()->request($this->request(), 'kennung', $this->student->id));
        }
        Cache::flush();
        $number = $this->students()->request($this->request(), 'kennung', $this->student->id);
        $this->assertDenied('für heute ist erreicht', fn () => $this->confirm($this->student, $number));
    }

    public function test_ohne_passendes_konto_dieselbe_antwort(): void
    {
        $this->on();
        $locked = $this->user(7, values: ['lock_reason' => 'left']);
        foreach ([null, $this->teacher->id, $locked->id, $this->student->id] as $id) {   // das letzte: in der Frist nur mit Passwort
            $number = $this->students()->request($device = $this->request(), 'kennung', $id);
            $this->assertMatchesRegularExpression('/^\d{6}$/', $number);
            $this->assertSame('waiting', $this->students()->status($device)['status'] ?? null);
        }
        $this->assertSame(0, DB::table(StudentPasskeys::REQUESTS)->count());
        $this->travel(16)->minutes();
        $this->assertSame('expired', $this->students()->status($device)['status'] ?? null);
    }

    public function test_klasse_zeigt_nur_ja_oder_nein(): void
    {
        $this->on('7a');
        $this->givePasskey($this->student);
        $second = $this->user(8);
        $this->assertSame([['account_id' => $this->student->id, 'passkey' => true], ['account_id' => $second->id, 'passkey' => false]], $this->students()->classOverview($this->request($this->teacher, fresh: false), '7a'));
        $this->assertDenied('nicht zu Ihren Klassen', fn () => $this->students()->classOverview($this->request($this->teacher), '8c'));
    }

    public function test_taeglicher_lauf(): void
    {
        $this->givePasskey($this->student, synced: true);
        $this->on();
        $this->assertSame(PasskeyStep::Prompt, $this->step($this->student), 'synchronisierte Passkeys zählen nicht');
        $second = $this->user(8);
        $this->givePasskey($second);
        $this->confirm($second, $this->students()->request($this->request(), 'kennung', $second->id));
        $this->assertSame(['reports' => 0, 'synced' => 0], $this->students()->maintain());
        $this->later(1);
        $this->artisan('eduksx:passkey-pflicht', ['--nachfuehren' => true])->expectsOutputToContain('1 Zusammenfassung')->assertSuccessful();
        Mail::assertQueued(PasskeyMail::class, function (PasskeyMail $mail): bool {
            return $mail->kind === 'student_report' && $mail->hasTo('schulleitung@schule.example') && ($mail->summary['reset'] ?? null) === 1
                && str_contains($mail->render(), 'zurückgesetzt: 1, durch 1 Lehrperson') && ! str_contains($mail->render(), 'person8');
        });
        $this->assertNull(DB::table(StudentPasskeys::RESETS)->value('confirmed_by_id'), 'Lehrperson nur bis zur Zusammenfassung');
        $this->later(200);
        $this->assertSame(['reports' => 0, 'synced' => 1], $this->students()->maintain());
        app(PasskeyRequirement::class)->maintain();
        $this->assertNull($this->student->refresh()->lock_reason, 'Lernende werden nicht gesperrt');
        $this->later(400);
        $this->students()->disable($this->request($this->admin, passkey: true), null);
        $this->students()->maintain();
        $this->assertSame(['off'], DB::table(StudentPasskeys::CHANGES)->pluck('stage')->all());
    }

    public function test_ausnahme_und_zuruecksetzen_durch_die_verwaltung(): void
    {
        $this->on();
        $this->later(31);
        $exceptions = app(PasskeyExceptions::class);
        $exceptions->grant($this->request($this->admin), $this->student->id, 30);
        $this->assertSame(PasskeyStep::Open, $this->step($this->student));
        $exceptions->end($this->request($this->admin), $this->student->id);
        $this->assertSame(PasskeyStep::Setup, $this->step($this->student));

        $management = app(AccountManagement::class);
        $this->assertDenied('persönlich übergebenen Code', fn () => $management->resetFactor($this->request($this->admin), $this->student->id));
        $code = $management->resetFactor($this->request($this->admin), $this->student->id, withCode: true)['code'];
        $mail = Mail::queued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->url !== null)->last();
        $device = $this->request();
        app(PasskeySetup::class)->openReset($device, Str::afterLast((string) $mail?->url, '/'), (string) $code);
        $this->assertSame([], $this->finish($device)['recovery_codes']);
        $this->assertSame('', $this->student->refresh()->password);

        // wartet noch ein Link der Verwaltung, genügt auch die Lehrperson
        $management->resetFactor($this->request($this->admin), $this->student->id, withCode: true);
        $this->assertTrue(AccountManagement::mustUseLink($this->student->id));
        $device = $this->request();
        $this->confirm($this->student, $this->students()->request($device, 'kennung', $this->student->id));
        $this->students()->start($device);
        $this->finish($device);
        $this->assertFalse(AccountManagement::mustUseLink($this->student->id));
    }

    public function test_verknuepfen_und_loeschen(): void
    {
        $this->on();
        $links = fn (): ?bool => app(PasskeyRequirement::class)->passwordLinks($this->student->id, null);
        $this->assertTrue($links());
        $this->confirm($this->student, $this->students()->request($this->request(), 'kennung', $this->student->id, self::LONG));
        $this->givePasskey($this->student);
        $this->assertFalse($links());
        $this->students()->request($this->request(), 'kennung', $this->student->id);
        $this->assertSame(1, StudentPasskeys::forgetAccount($this->teacher->id));
        $this->assertSame(3, StudentPasskeys::forgetAccount(strtoupper($this->student->id)));
        $this->assertSame(1, StudentPasskeys::forgetOrganization(self::ORG));
    }

    public function test_fehlversuche_und_grenzen(): void
    {
        $this->on();
        $this->assertDenied('stimmen nicht', fn () => $this->students()->request($this->request(), 'kind1', $this->student->id, 'falsch'));
        $this->assertCount(1, self::details('passkey.setup_failed'));
        for ($i = 0; $i < 12; $i++) {
            try {
                $this->students()->request($this->request(), 'niemand', null, 'falsch');
            } catch (ValidationException) {
            }
        }
        $this->assertDenied('Zu viele', fn () => $this->students()->request($this->request(), 'niemand', null, 'falsch'));
        $this->travel(2)->minutes();
        $this->assertDenied('stimmen nicht', fn () => $this->students()->request($this->request(), 'niemand sonst', null, 'falsch'));

        $this->later(31);
        $this->students()->request($device = $this->request(), 'kind1', $this->student->id);
        for ($i = 0; $i < 12; $i++) {
            $this->students()->request($this->request(), 'kind1', $this->student->id);
        }
        $this->assertSame(8, DB::table(StudentPasskeys::REQUESTS)->count());
        $this->assertSame([['cause' => 'limit']], self::details('passkey.student_refused'), 'einmal je Stunde');
        DB::table(StudentPasskeys::REQUESTS)->delete();
        $this->assertSame('waiting', $this->students()->status($device)['status'] ?? null, 'verrät nicht, dass es das Konto gibt');
    }

    public function test_erster_passkey_nur_mit_der_lehrperson_und_nie_fuer_privilegierte(): void
    {
        $this->on();
        $options = fn (PrUser $user): array => Passkeys::registrationOptions($this->request(), $user->id, $user->email);
        try {
            $options($this->student);
            $this->fail('ohne Lehrperson');
        } catch (PasskeyFailed $e) {
            $this->assertSame('confirmation_required', $e->reason);
        }
        $this->givePasskey($this->student);
        $this->assertNotSame([], $options($this->student), 'ein weiterer mit dem eigenen Passkey');

        $privileged = $this->user(8, 'admin');
        $this->assertNull($this->students()->dueAt($privileged->id));
        $this->assertNull(app(PasskeyRequirement::class)->passwordLinks($privileged->id, null), 'LinkPolicy verlangt den zweiten Faktor');
    }
}
