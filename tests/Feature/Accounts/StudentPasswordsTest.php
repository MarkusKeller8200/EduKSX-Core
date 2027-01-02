<?php

namespace EduKSX\Core\Tests\Feature\Accounts;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Accounts\PasskeyAccounts;
use EduKSX\Core\Accounts\PasskeyMail;
use EduKSX\Core\Accounts\StudentPasskeys;
use EduKSX\Core\Accounts\StudentPasswords;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Testing\AssertsConformance;
use EduKSX\Core\Tests\Fixtures\PrResolver;
use EduKSX\Core\Tests\Fixtures\PrStudentAccounts;
use EduKSX\Core\Tests\Fixtures\PrUser;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/** Vergessenes Passwort einer lernenden Person am Gerät freigeben (#677, KONZEPT-ANMELDUNG §3e PL-O4). Nur erfundene Daten. */
final class StudentPasswordsTest extends TestCase
{
    use AssertsConformance;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-0000000000aa';

    private const OLD = 'ein recht langes Passwort';

    private const NEW = 'vier bunte Wörter reichen';

    private PrUser $admin;

    private PrUser $teacher;

    private PrUser $student;

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'account-management', 'account-passkeys', 'student-passkeys', 'student-passwords', 'passkeys', 'federation'] as $area) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$area);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.access', [
            'abilities' => array_fill_keys(['accounts.student_password_switch', 'accounts.student_password_confirm'], ['scope_action' => 'admin']),
            'roles' => ['reader' => [], 'teacher' => ['accounts.student_password_confirm'], 'admin' => ['accounts.student_password_switch']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-01-04T08:00:00Z'));
        PrUser::table();
        $this->app->bind(PasskeyAccounts::class, PrStudentAccounts::class);
        PrResolver::$ready = 2;
        PrStudentAccounts::$contact = 'schulleitung@schule.example';
        Federation::accountsUsing(new PrResolver);
        Abilities::registerGates(fn (PrUser $u): array => [$u->role]);
        Mail::fake();
        $this->admin = $this->user(1, 'admin', 'staff', []);
        $this->teacher = $this->user(2, 'teacher', 'staff', ['7a', '7b']);
        $this->student = $this->user(3);
    }

    protected function tearDown(): void
    {
        Federation::accountsUsing(null);
        PrStudentAccounts::$classes = [];
        parent::tearDown();
    }

    /**
     * @param  list<string>  $classes
     * @param  array<string, mixed>  $values
     */
    private function user(int $n, string $role = 'reader', string $groups = 'student', array $classes = ['7a'], array $values = []): PrUser
    {
        $user = new PrUser;
        $user->forceFill([...['id' => sprintf('0193a1b2-0000-7000-8000-%012d', $n), 'role' => $role, 'groups' => $groups, 'organization_id' => self::ORG, 'email' => "person{$n}@schule.example",
            'password' => self::OLD, 'created_at' => CarbonImmutable::parse('2026-01-01'), 'privileged' => $role === 'admin'], ...$values])->save();
        PrStudentAccounts::$classes[$user->id] = $classes;

        return $user;
    }

    private function request(?PrUser $user = null, bool $fresh = true): Request
    {
        $request = Request::create('https://schule.example/konto', 'POST');
        $request->setLaravelSession(new Store('geraet', new ArraySessionHandler(120)));
        if ($user !== null) {
            $request->setUserResolver(fn (): PrUser => $user);
            if ($fresh) {
                StepUp::confirmed($request);
            }
        }

        return $request;
    }

    private function passwords(): StudentPasswords
    {
        return app(StudentPasswords::class);
    }

    private function on(string $group = '7a'): void
    {
        $this->passwords()->enable($this->request($this->admin), $group);
    }

    private function confirm(PrUser $account, string $number, ?PrUser $teacher = null, bool $fresh = true): void
    {
        $this->passwords()->confirm($this->request($teacher ?? $this->teacher, $fresh), $account->id, $number);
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

    public function test_das_kind_setzt_das_passwort_selbst(): void
    {
        $this->on();
        $this->student->forceFill(['sessions' => 3])->save();
        $number = $this->passwords()->request($device = $this->request(), $this->student->id);
        $waiting = $this->passwords()->waiting($this->request($this->teacher, fresh: false));
        $this->assertSame([$this->student->id], array_column($waiting, 'account_id'));
        $this->assertStringNotContainsString($number, (string) json_encode($waiting), 'die Kennzahl steht nur am Gerät');
        $this->assertDenied('noch nicht bestätigt', fn () => $this->passwords()->complete($other = $this->request(), self::NEW, self::NEW));

        $this->confirm($this->student, $number);

        $this->assertSame(self::OLD, $this->student->refresh()->password, 'bis das Kind fertig ist, gilt das bisherige');
        $this->assertSame('confirmed', $this->passwords()->status($device)['status'] ?? null);
        $this->assertDenied('15', fn () => $this->passwords()->complete($device, 'zu kurz', 'zu kurz'));
        $this->assertSame('confirmed', $this->passwords()->status($device)['status'] ?? null, 'ein zu kurzes Passwort verbraucht die Freigabe nicht');

        $this->passwords()->complete($device, self::NEW, self::NEW);

        $this->assertSame(self::NEW, $this->student->refresh()->password);
        $this->assertSame(0, $this->student->sessions, 'alle Sitzungen enden');
        $this->assertDenied('Bitte neu beginnen', fn () => $this->passwords()->complete($device, self::NEW, self::NEW));
        $this->assertSame([true], array_column(StudentPasswords::resets($this->student->id), 'completed'));
        $log = DB::table(SecurityLog::table())->where('action', 'like', 'password.student_%')->orderBy('id')->get();
        $this->assertSame(['password.student_switched', 'password.student_confirmed', 'password.student_reset'], $log->pluck('action')->all());
        foreach ([$number, self::NEW, 'person3'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) json_encode([$log, DB::table(StudentPasswords::RESETS)->get()]));
        }
    }

    /** Auflage: Ein zweiter Faktor wird nicht zurückgesetzt. */
    /** Eine ältere Freigabe an einem verlassenen Gerät öffnet das Konto nicht mehr. */
    public function test_nur_die_neuste_freigabe_gilt(): void
    {
        $this->on();
        $number = $this->passwords()->request($left = $this->request(), $this->student->id);
        $this->confirm($this->student, $number);
        $number = $this->passwords()->request($device = $this->request(), $this->student->id);
        $this->confirm($this->student, $number);
        $this->assertDenied('Bitte neu beginnen', fn () => $this->passwords()->complete($left, self::NEW, self::NEW));
        $this->passwords()->complete($device, self::NEW, self::NEW);
        $this->assertSame(0, DB::table(StudentPasswords::REQUESTS)->count());
    }

    public function test_zweiter_faktor_bleibt(): void
    {
        $this->on();
        $this->student->forceFill(['code_since' => now()->subYear()])->save();
        $number = $this->passwords()->request($device = $this->request(), $this->student->id);
        $this->confirm($this->student, $number);
        $this->passwords()->complete($device, self::NEW, self::NEW);

        $this->assertNotNull($this->student->refresh()->code_since);
    }

    public function test_ab_werk_aus_und_je_klasse_einschaltbar(): void
    {
        $number = $this->passwords()->request($this->request(), $this->student->id);
        $this->assertSame(0, DB::table(StudentPasswords::REQUESTS)->count());
        $this->assertDenied('können Sie nicht bestätigen', fn () => $this->confirm($this->student, $number));
        $this->assertDenied('fehlt das Recht', fn () => $this->passwords()->enable($this->request($this->teacher), '7a'));
        $this->assertDenied('zweiten Faktor', fn () => $this->passwords()->enable($this->request($this->admin, fresh: false), '7a'));
        $this->assertDenied('gibt es in Ihrer Organisation nicht', fn () => $this->passwords()->enable($this->request($this->admin), '9z'));
        PrStudentAccounts::$contact = null;
        $this->assertDenied('Funktionsadresse', fn () => $this->on());
        PrStudentAccounts::$contact = 'schulleitung@schule.example';

        $this->on('7b');
        $this->on('7b');
        $this->assertSame(['7b'], array_column($this->passwords()->enabledFor($this->request($this->admin)), 'group_id'));
        $this->passwords()->request($this->request(), $this->student->id);
        $this->assertSame(0, DB::table(StudentPasswords::REQUESTS)->count(), 'andere Klasse');

        // Ausschalten wirkt auch nach der Freigabe
        $this->on();
        $number = $this->passwords()->request($device = $this->request(), $this->student->id);
        $this->confirm($this->student, $number);
        $this->passwords()->disable($this->request($this->admin), '7a');
        $this->assertDenied('Bitte neu beginnen', fn () => $this->passwords()->complete($device, self::NEW, self::NEW));
        $this->assertSame(self::OLD, $this->student->refresh()->password);
        $this->assertSame([false], array_column(StudentPasswords::resets($this->student->id), 'completed'));
    }

    public function test_anfrage_verraet_kein_konto(): void
    {
        $this->on();
        $locked = $this->user(7, values: ['lock_reason' => 'left']);
        $privileged = $this->user(8, values: ['privileged' => true]);
        foreach ([null, $this->teacher->id, $locked->id, $privileged->id, $this->student->id] as $id) {
            $number = $this->passwords()->request($device = $this->request(), $id);
            $this->assertMatchesRegularExpression('/^\d{6}$/', $number);
            $this->assertSame(['status' => 'waiting', 'number' => $number], $this->passwords()->status($device));
        }
        $this->assertSame([$this->student->id], DB::table(StudentPasswords::REQUESTS)->pluck('account_id')->all());
        $this->travel(16)->minutes();
        $this->assertSame('expired', $this->passwords()->status($device)['status'] ?? null);
        $this->assertDenied('stimmt nicht', fn () => $this->confirm($this->student, $number));
    }

    public function test_freigabe_gilt_15_minuten(): void
    {
        $this->on();
        $number = $this->passwords()->request($device = $this->request(), $this->student->id);
        $this->confirm($this->student, $number);
        $this->travel(16)->minutes();

        $this->assertDenied('abgelaufen', fn () => $this->passwords()->complete($device, self::NEW, self::NEW));
        $this->assertSame(self::OLD, $this->student->refresh()->password);
    }

    public function test_wer_freigeben_darf(): void
    {
        $this->on();
        $number = $this->passwords()->request($this->request(), $this->student->id);
        $other = $this->user(4, 'teacher', 'staff', ['8c']);
        $pupil = $this->user(5, 'teacher', 'student');
        foreach ([$other, $pupil] as $person) {
            $this->assertDenied('können Sie nicht bestätigen', fn () => $this->confirm($this->student, $number, $person));
        }
        $this->assertSame([], $this->passwords()->waiting($this->request($other)));
        $this->assertDenied('zweiten Faktor', fn () => $this->confirm($this->student, $number, fresh: false));
        $this->assertDenied('fehlt das Recht', fn () => $this->confirm($this->student, $number, $this->admin));
        foreach ([1, 2, 3] as $i) {
            $this->assertDenied('Kennzahl stimmt nicht', fn () => $this->confirm($this->student, $number === '000000' ? '000001' : '000000'));
        }
        $this->assertDenied('Kennzahl stimmt nicht', fn () => $this->confirm($this->student, $number));
        for ($i = 0; $i < StudentPasswords::RESETS_PER_DAY; $i++) {
            Cache::flush();
            $this->confirm($this->student, $this->passwords()->request($this->request(), $this->student->id));
        }
        Cache::flush();
        $number = $this->passwords()->request($this->request(), $this->student->id);
        $this->assertDenied('für heute ist erreicht', fn () => $this->confirm($this->student, $number));
    }

    /** Unter der Passkey-Pflicht gilt PL9: Dort gibt es kein Passwort. */
    public function test_unter_der_passkey_pflicht_gilt_der_weg_nicht(): void
    {
        $this->on();
        DB::table(StudentPasskeys::CHANGES)->insert(['id' => '0193a1b2-0000-7000-8000-00000000d001', 'organization_id' => self::ORG, 'group_id' => null, 'stage' => 'on', 'changed_at' => now()]);
        $this->passwords()->request($this->request(), $this->student->id);

        $this->assertSame(0, DB::table(StudentPasswords::REQUESTS)->count());
    }

    public function test_zusammenfassung_und_loeschen(): void
    {
        $this->on();
        $this->confirm($this->student, $this->passwords()->request($this->request(), $this->student->id));
        $this->assertSame(0, $this->passwords()->maintain(), 'erst am Folgetag');
        $this->travel(1)->days();
        $this->assertSame(1, $this->passwords()->maintain());
        Mail::assertQueued(PasskeyMail::class, fn (PasskeyMail $mail): bool => $mail->kind === 'student_password_report' && $mail->hasTo('schulleitung@schule.example')
            && str_contains($mail->render(), 'freigegeben: 1, durch 1 Lehrperson') && ! str_contains($mail->render(), 'person3'));
        $this->assertNull(DB::table(StudentPasswords::RESETS)->value('confirmed_by_id'));
        $this->assertSame(0, DB::table(StudentPasswords::REQUESTS)->count());

        $contact = PrStudentAccounts::$contact;
        $this->confirm($this->student, $this->passwords()->request($this->request(), $this->student->id));
        PrStudentAccounts::$contact = null;
        $this->assertDenied('Funktionsadresse', fn () => $this->confirm($this->student, $this->passwords()->request($this->request(), $this->student->id)));   // ohne Kontrolle keine Freigabe
        $this->travel(8)->days();
        $this->assertSame(0, $this->passwords()->maintain());
        $this->assertSame([null, null], DB::table(StudentPasswords::RESETS)->pluck('confirmed_by_id')->all(), 'auch ohne Adresse höchstens 7 Tage');
        PrStudentAccounts::$contact = $contact;

        $this->confirm($this->student, $this->passwords()->request($this->request(), $this->student->id));
        $this->assertSame(1, StudentPasswords::forgetAccount($this->teacher->id));
        $this->assertSame(4, StudentPasswords::forgetAccount(strtoupper($this->student->id)));
        $this->assertSame(1, StudentPasswords::forgetOrganization(self::ORG));
    }

    public function test_tabellen_entsprechen_dem_db_standard(): void
    {
        DB::statement('drop table '.(new PrUser)->getTable());
        $this->assertDatabaseConforms();
    }
}
