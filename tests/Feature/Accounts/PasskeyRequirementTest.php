<?php

namespace EduKSX\Core\Tests\Feature\Accounts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Accounts\AccountManagement;
use EduKSX\Core\Accounts\AccountManagementMail;
use EduKSX\Core\Accounts\AccountRequestMail;
use EduKSX\Core\Accounts\ManagedAccount;
use EduKSX\Core\Accounts\ManagedAccounts;
use EduKSX\Core\Accounts\PasskeyAccount;
use EduKSX\Core\Accounts\PasskeyAccounts;
use EduKSX\Core\Accounts\PasskeyExceptions;
use EduKSX\Core\Accounts\PasskeyMail;
use EduKSX\Core\Accounts\PasskeyRequirement;
use EduKSX\Core\Accounts\PasskeyRequirementChanged;
use EduKSX\Core\Accounts\PasskeySetup;
use EduKSX\Core\Accounts\PasskeyStep;
use EduKSX\Core\Accounts\RequestCheck;
use EduKSX\Core\Auth\PasskeyFailed;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\PasswordRules;
use EduKSX\Core\Auth\RecoveryCodes;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\PasskeyEnforcementAccounts;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\Fixtures\SoftAuthenticator;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/** Passkey-Pflicht für lokale Konten (#424, KONZEPT-ANMELDUNG §3d). Nur erfundene Daten. */
final class PasskeyRequirementTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-0000000000aa';

    private const OTHER_ORG = '0193a1b2-0000-7000-8000-0000000000bb';

    private const LONG = 'ein recht langes Passwort';

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'account-management', 'account-passkeys', 'passkeys', 'federation'] as $area) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$area);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.url', 'https://schule.example');
        $app['config']->set('eduksx.account_management.contact', 'kontrolle@schule.example');
        $rights = ['accounts.view', 'accounts.lock', 'accounts.reset_factor', 'accounts.passkey_exception'];
        $app['config']->set('eduksx.access', [
            'abilities' => array_fill_keys($rights, ['scope_action' => 'admin']),
            'roles' => ['reader' => [], 'viewer' => ['accounts.view'], 'admin' => $rights],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        CarbonImmutable::setTestNow($now = CarbonImmutable::parse('2026-12-28T08:00:00Z'));
        $this->travelTo($now);
        Schema::create('pr_users', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->string('email');
            $t->string('role', 20);
            $t->uuid('organization_id')->nullable();
            $t->string('password')->default(self::LONG);
            $t->boolean('privileged')->default(false);
            $t->boolean('emergency')->default(false);
            $t->string('groups')->default('staff');
            $t->boolean('self_registered')->default(false);
            $t->string('lock_reason')->nullable();
            $t->string('totp')->nullable();
            $t->text('codes')->nullable();
            $t->integer('sessions')->default(1);
            foreach (['duty_since', 'code_since', 'own_address_at', 'unlocked_at'] as $column) {
                $t->timestamp($column)->nullable();
            }
            $t->timestamp('privileged_since')->nullable();
            $t->timestamp('password_link_at')->nullable();
            $t->timestamp('address_changed_at')->nullable();
            $t->timestamp('created_at');
        });
        $this->app->bind(PasskeyAccounts::class, PrAccounts::class);
        $this->app->bind(ManagedAccounts::class, PrAccounts::class);
        PrResolver::$ready = 2;
        Federation::accountsUsing(new PrResolver);
        Abilities::registerGates(fn (PrUser $u): array => [$u->role]);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        PasswordRules::flush();   // sonst bliebe die leere Sperrliste für die nächsten Tests stehen
        Federation::accountsUsing(null);
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $values */
    private function user(int $n, string $role = 'reader', array $values = []): PrUser
    {
        $user = new PrUser;
        $user->forceFill([...['id' => sprintf('0193a1b2-0000-7000-8000-%012d', $n), 'role' => $role, 'organization_id' => self::ORG, 'email' => "person{$n}@schule.example",
            'password' => self::LONG, 'totp' => '123456', 'created_at' => CarbonImmutable::parse('2026-01-01'), 'privileged' => $role === 'admin'], ...$values])->save();

        return $user;
    }

    private function request(?PrUser $user = null, bool $fresh = true, bool $passkey = false): Request
    {
        $request = Request::create('https://schule.example/konto', 'POST');
        $session = app('session')->driver('array');
        $session->flush();
        $request->setLaravelSession($session);
        if ($user !== null) {
            $request->setUserResolver(fn (): PrUser => $user);
            if ($fresh) {
                StepUp::confirmed($request, $passkey);
            }
        }

        return $request;
    }

    private function requirement(): PasskeyRequirement
    {
        return app(PasskeyRequirement::class);
    }

    private function enrolment(): PasskeySetup
    {
        return app(PasskeySetup::class);
    }

    private function givePasskey(PrUser $user, bool $used = true): void
    {
        $request = $this->request();
        Passkeys::register($request, $user->id, (new SoftAuthenticator)->register(Passkeys::registrationOptions($request, $user->id, $user->email)), 'Laptop');
        DB::table(Passkeys::TABLE)->where('account_id', $user->id)->update(['last_used_on' => $used ? now()->toDateString() : null]);
    }

    /** Eingeschaltet durch eine Verwaltung mit Passkey */
    private function on(): PrUser
    {
        $admin = $this->user(1, 'admin');
        $this->givePasskey($admin);
        $this->requirement()->enable($this->request($admin));

        return $admin;
    }

    /** PP8: Verknüpfen mit dem Passwort geht unter der Pflicht nur, solange in der Frist noch kein Passkey besteht. */
    public function test_verknuepfen_unter_der_pflicht_nur_mit_passkey(): void
    {
        $person = $this->user(5);
        $plain = $this->user(6, 'reader', ['totp' => null]);
        $student = $this->user(7, 'reader', ['groups' => 'student']);
        $this->assertNull($this->requirement()->passwordLinks($person->id, null));   // Pflicht aus: bisherige Regel
        $this->on();

        $this->assertNull($this->requirement()->passwordLinks($student->id, null));
        $this->assertFalse($this->requirement()->passwordLinks($person->id, null));
        $this->assertFalse($this->requirement()->passwordLinks($person->id, '000000'));
        $this->assertTrue($this->requirement()->passwordLinks($person->id, '123456'));
        $this->assertTrue($this->requirement()->passwordLinks($plain->id, null));
        $this->givePasskey($person);
        $this->assertFalse($this->requirement()->passwordLinks($person->id, '123456'));
        $this->later(31);
        $this->assertFalse($this->requirement()->passwordLinks($plain->id, null));
    }

    private function later(int $days): void
    {
        $this->travelTo($now = CarbonImmutable::now()->addDays($days));
        CarbonImmutable::setTestNow($now);
    }

    private function finish(Request $request, ?string $newPassword = null, ?SoftAuthenticator $device = null): array
    {
        return $this->enrolment()->complete($request, ($device ?? new SoftAuthenticator)->register($this->enrolment()->options($request)), 'Telefon', $newPassword);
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

    private function token(string $kind): string
    {
        $mail = Mail::queued(PasskeyMail::class, fn (PasskeyMail $m): bool => $m->kind === $kind)->last();
        $this->assertNotNull($mail);
        $this->assertStringStartsWith('https://schule.example/konto/passkey-einrichten/', (string) $mail->url);

        return Str::afterLast((string) $mail->url, '/');
    }

    private function step(PrUser $user, bool $code = false): PasskeyStep
    {
        return $this->requirement()->afterPassword($user->id, $code);
    }

    /** @return list<array<string, mixed>> */
    private static function details(string $action): array
    {
        return array_values(DB::table(SecurityLog::table())->where('action', $action)->orderBy('id')->pluck('details')->map(fn (mixed $d): array => (array) json_decode((string) $d, true))->all());
    }

    public function test_einschalten_nur_ohne_gefahr_sich_auszusperren(): void
    {
        Event::fake([PasskeyRequirementChanged::class]);
        $admin = $this->user(1, 'admin');
        PrResolver::$ready = 1;
        config(['eduksx.account_management.contact' => null]);
        $this->assertSame(['contact_missing', 'admin_passkey_missing', 'emergency_missing'], array_keys($this->requirement()->problems()));
        $this->assertDenied('zweiten Faktor bestätigen', fn () => $this->requirement()->enable($this->request($admin, fresh: false)));
        $this->assertDenied('fehlt das Recht', fn () => $this->requirement()->enable($this->request($this->user(2))));
        $this->assertDenied('einen Passkey haben', fn () => $this->requirement()->enable($this->request($admin)));
        $this->assertNull(PasskeyRequirement::enabledAt());
        $this->assertSame([['cause' => 'contact_missing']], self::details('passkey.requirement_refused'));
        PrResolver::$ready = 2;
        config(['eduksx.account_management.contact' => 'kontrolle@schule.example']);
        $this->givePasskey($admin);
        $this->requirement()->enable($this->request($admin));
        $this->assertEquals(now(), PasskeyRequirement::enabledAt());
        Event::assertDispatched(PasskeyRequirementChanged::class, fn (PasskeyRequirementChanged $e): bool => $e->on && $e->reason === 'admin');

        $this->assertDenied('mit dem Passkey', fn () => $this->requirement()->disable($this->request($admin)));
        $this->requirement()->disable($this->request($admin, passkey: true));
        $this->assertNull(PasskeyRequirement::enabledAt());
        $this->assertSame(PasskeyStep::Open, $this->step($this->user(3)));
    }

    public function test_ab_werk_schaltet_der_taegliche_lauf_ein_aber_nie_gegen_einen_entscheid(): void
    {
        $admin = $this->user(1, 'admin');
        $this->assertFalse($this->requirement()->maintain()['enabled']);
        $this->givePasskey($admin);
        config(['eduksx.auth.passkey_required' => 'false']);
        $this->assertFalse($this->requirement()->maintain()['enabled']);
        config(['eduksx.auth.passkey_required' => true]);
        $this->artisan('eduksx:passkey-pflicht', ['--nachfuehren' => true])->expectsOutputToContain('Pflicht eingeschaltet')->assertSuccessful();
        $this->artisan('eduksx:passkey-pflicht')->expectsOutputToContain('Stand: on')->assertSuccessful();
        $this->artisan('eduksx:passkey-pflicht', ['stand' => 'off'])->assertFailed();
        $this->artisan('eduksx:passkey-pflicht', ['stand' => 'on', '--auftrag' => 'A-1', '--kuerzel' => 'ab'])->assertFailed();
        $this->artisan('eduksx:passkey-pflicht', ['stand' => 'off', '--auftrag' => 'A-1'])->assertFailed();
        $this->twoPeople('eduksx:passkey-pflicht', ['stand' => 'off', '--auftrag' => 'A-1'])->assertSuccessful()->run();
        $this->assertFalse($this->requirement()->maintain()['enabled'], 'ausgeschaltet bleibt aus');
        $this->artisan('eduksx:passkey-pflicht')->expectsOutputToContain('Stand: off')->assertSuccessful();
    }

    public function test_geltung(): void
    {
        $this->on();
        $applies = fn (int $n, array $values): bool => $this->requirement()->applies($this->user($n, values: $values)->id);
        $this->assertTrue($applies(10, []));
        $this->assertTrue($applies(11, ['groups' => '']), 'ohne Personengruppe');
        $this->assertTrue($applies(12, ['groups' => 'student,guardian']));
        $this->assertTrue($applies(13, ['groups' => 'guardian', 'self_registered' => true]), 'der Schule zugeordnet');
        $this->assertFalse($applies(14, ['groups' => 'student']));
        $this->assertFalse($applies(15, ['groups' => '', 'self_registered' => true]));
        $this->assertFalse($applies(16, ['emergency' => true]));
        $this->assertFalse($this->requirement()->applies('unbekannt'));
        $this->assertSame(PasskeyStep::Link, $this->requirement()->afterPassword('unbekannt', true));
        // im Modus über Anbieter meldet sich dieses Konto nicht lokal an
        DB::table('auth_mode_changes')->insert(['id' => (string) Str::uuid7(), 'mode' => 'federated', 'provider' => 'ident', 'changed_at' => now(), 'reason' => 'probe']);
        $this->assertFalse($applies(17, []));
    }

    public function test_fristen(): void
    {
        $this->on();
        $day = fn (PrUser $u): ?string => $this->requirement()->dueAt($u->id)?->toDateString();
        $this->assertSame('2027-01-27', $day($this->user(2)));
        $this->assertSame('2027-01-04', $day($this->user(3, values: ['privileged' => true])));
        $this->later(20);   // 17. Januar
        $this->assertSame('2027-01-24', $day($this->user(4, values: ['privileged' => true, 'privileged_since' => now()])));
        $this->assertSame('2027-02-16', $day($this->user(5, values: ['duty_since' => now()])), 'nicht mehr Lernende');
        $this->assertSame('2027-01-17', $day($new = $this->user(6, values: ['created_at' => now()])), 'neues Konto ohne Frist');
        $this->assertSame(PasskeyStep::Setup, $this->step($new, code: true));
    }

    public function test_anmeldung_waehrend_und_nach_der_frist(): void
    {
        $this->on();
        $plain = $this->user(2, values: ['totp' => null]);
        $code = $this->user(3);
        $privileged = $this->user(4, values: ['privileged' => true, 'totp' => null]);
        $holder = $this->user(5);
        $this->givePasskey($holder);
        $this->assertSame(PasskeyStep::Prompt, $this->step($plain));
        $this->assertSame([PasskeyStep::Setup, PasskeyStep::Prompt], [$this->step($code), $this->step($code, code: true)]);
        $this->assertSame(PasskeyStep::Setup, $this->step($privileged), 'privilegiert nie mit dem Passwort allein');
        $this->assertSame([PasskeyStep::Passkey, PasskeyStep::Open], [$this->step($holder), $this->step($holder, code: true)]);
        $this->assertTrue(PasskeyStep::Prompt->opensSession());
        $this->later(30);
        foreach ([[$plain, false, PasskeyStep::Setup], [$code, true, PasskeyStep::Setup], [$holder, true, PasskeyStep::Passkey]] as [$user, $withCode, $step]) {
            $this->assertSame($step, $this->step($user, $withCode));
            $this->assertFalse($step->opensSession());
        }
        $this->assertSame(2, $this->requirement()->maintain()['codes'], 'Verwaltung und Person mit Passkey');
        $this->assertNull($holder->refresh()->totp);
        $this->assertNotNull($code->refresh()->totp, 'braucht ihn noch zum Einrichten');
    }

    public function test_erste_einrichtung_mit_einmalcode(): void
    {
        $this->on();
        $user = $this->user(2, values: ['password' => 'kurzes Wort', 'codes' => json_encode(['alt'])]);
        $request = $this->request();
        $this->assertDenied('stimmen nicht', fn () => $this->enrolment()->startWithCode($request, $user->id, 'kurzes Wort', '000000'));
        $this->assertDenied('stimmen nicht', fn () => $this->enrolment()->startWithCode($request, $user->id, 'falsch', '123456'));
        $this->assertDenied('abgelaufen', fn () => $this->enrolment()->options($request));
        $this->assertNull($this->enrolment()->pending($request));
        $this->enrolment()->startWithCode($request, $user->id, 'kurzes Wort', '123456');
        $this->assertSame(['new_password' => true], $this->enrolment()->pending($request));
        $this->assertDenied('', fn () => $this->finish($request, 'zu kurz'));
        $done = $this->finish($request, 'jetzt aber lang genug');
        $user->refresh();
        $this->assertSame([$user->id, 1, 8], [$done['account_id'], $done['passkeys'], count($done['recovery_codes'])]);
        $this->assertSame([null, 0, 'jetzt aber lang genug'], [$user->totp, $user->sessions, $user->password]);
        $this->assertNotNull(RecoveryCodes::use($done['recovery_codes'][0], json_decode((string) $user->codes, true)));
        $this->assertSame([['via' => 'code', 'code_removed' => true]], self::details('passkey.setup_completed'));
        Mail::assertQueued(PasskeyMail::class, fn (PasskeyMail $m): bool => $m->kind === 'added' && $m->hasTo($user->email));
        $this->assertNull($this->enrolment()->pending($request));
        $this->assertSame(PasskeyStep::Passkey, $this->step($user));
        $this->assertDenied('schon einen Passkey', fn () => $this->enrolment()->requestLink($request, $user->id, 'jetzt aber lang genug'));
        $this->assertFalse($this->enrolment()->needsBackup($user->id));
        $user->forceFill(['codes' => null])->save();
        $this->assertTrue($this->enrolment()->needsBackup($user->id));
    }

    public function test_passkey_ohne_pruefung_der_person_zaehlt_nicht(): void
    {
        $this->on();
        $user = $this->user(2);
        $request = $this->request();
        $this->enrolment()->startWithCode($request, $user->id, self::LONG, '123456');
        $this->assertSame('required', $this->enrolment()->options($request)['authenticatorSelection']['userVerification']);
        try {
            $this->finish($request, device: new SoftAuthenticator(userVerified: false));
            $this->fail('erwartet: abgewiesen');
        } catch (PasskeyFailed $e) {
            $this->assertContains($e->reason, ['user_verification', 'invalid_response'], 'je nach Fassung weist schon die Bibliothek ab');
        }
        $this->assertSame(['123456', 1], [$user->refresh()->totp, $user->sessions]);
        $this->assertSame(1, $this->finish($request)['passkeys'], 'die Erlaubnis gilt weiter');
    }

    public function test_erste_einrichtung_mit_link(): void
    {
        $this->on();
        $user = $this->user(2, values: ['totp' => null]);
        $request = $this->request();
        $this->assertDenied('Einmalcode eingeben', fn () => $this->enrolment()->requestLink($request, $this->user(3)->id, self::LONG));
        $this->enrolment()->requestLink($request, $user->id, self::LONG);
        $token = $this->token('setup');
        $this->assertNull($this->enrolment()->pending($request), 'das Passwort allein genügt nie');
        $this->assertSame(['needs' => 'password'], $this->enrolment()->inspect($token));
        $this->assertDenied('ungültig', fn () => $this->enrolment()->openLink($request, $token, 'falsch'));
        $this->enrolment()->openLink($request, $token, self::LONG);
        $this->assertNull($this->enrolment()->inspect($token), 'gilt einmal');
        $this->assertSame(1, $this->finish($request)['passkeys']);

        $other = $this->user(4, values: ['totp' => null]);
        $this->enrolment()->requestLink($request, $other->id, self::LONG);
        $token = $this->token('setup');
        for ($i = 0; $i < 5; $i++) {
            $this->assertDenied('ungültig', fn () => $this->enrolment()->openLink($request, $token, 'falsch'));
        }
        $this->assertDenied('ungültig', fn () => $this->enrolment()->openLink($request, $token, self::LONG));
        $this->enrolment()->requestLink($request, $other->id, self::LONG);
        $token = $this->token('setup');
        $this->travel(61)->minutes();
        $this->assertNull($this->enrolment()->inspect($token));
        $this->assertSame(1, PasskeySetup::prune());
    }

    public function test_postfach_ist_nie_der_einzige_faktor(): void
    {
        $this->on();
        $request = $this->request();
        $reset = $this->user(2, values: ['totp' => null, 'password_link_at' => now()->subDays(6)]);
        $moved = $this->user(3, values: ['totp' => null, 'address_changed_at' => now()->subDays(6)]);
        foreach ([$reset, $moved] as $user) {
            $this->assertDenied('bei der Verwaltung', fn () => $this->enrolment()->requestLink($request, $user->id, self::LONG));
        }
        $later = $this->user(4, values: ['totp' => null]);
        $this->enrolment()->requestLink($request, $later->id, self::LONG);
        $later->forceFill(['password_link_at' => now()])->save();   // Passwort erst nach dem Link über das Postfach gesetzt
        $this->assertDenied('ungültig', fn () => $this->enrolment()->openLink($request, $this->token('setup'), self::LONG));
        $this->later(2);
        $this->enrolment()->requestLink($request, $reset->id, self::LONG);
        $this->token('setup');
    }

    public function test_verlust_mit_code_und_link(): void
    {
        $this->on();
        $user = $this->user(2);
        $request = $this->request();
        $this->enrolment()->requestRecovery(null);
        $this->enrolment()->requestRecovery('unbekannt');
        $this->enrolment()->requestRecovery($user->id);   // noch kein Passkey
        Mail::assertNotQueued(PasskeyMail::class);
        $this->enrolment()->startWithCode($request, $user->id, self::LONG, '123456');
        $codes = $this->finish($request)['recovery_codes'];

        $this->enrolment()->requestRecovery($user->id);
        $token = $this->token('recovery');
        $this->assertSame(['needs' => 'recovery_code'], $this->enrolment()->inspect($token));
        $this->assertDenied('ungültig', fn () => $this->enrolment()->openLink($request, $token, self::LONG));
        $this->enrolment()->openLink($request, $token, $codes[3]);
        $this->assertSame(['new_password' => false], $this->enrolment()->pending($request));
        $done = $this->finish($request);
        $this->assertSame(2, $done['passkeys']);
        $hashes = json_decode((string) $user->refresh()->codes, true);
        $this->assertNull(RecoveryCodes::use($codes[4], $hashes), 'alle alten Codes ungültig');

        for ($i = 0; $i < 5; $i++) {
            $this->enrolment()->requestRecovery($user->id);
        }
        Mail::assertQueued(PasskeyMail::class, fn (PasskeyMail $m): bool => $m->kind === 'recovery');
        $this->assertCount(3, Mail::queued(PasskeyMail::class, fn (PasskeyMail $m): bool => $m->kind === 'recovery'), 'drei Links je Stunde');
        $this->assertDenied('Passkey bestätigen', fn () => $this->enrolment()->renewRecoveryCodes($this->request($user)));
        $new = $this->enrolment()->renewRecoveryCodes($this->request($user, passkey: true));
        $this->assertNotNull(RecoveryCodes::use($new[0], json_decode((string) $user->refresh()->codes, true)));
    }

    public function test_zuruecksetzen_durch_die_verwaltung(): void
    {
        $admin = $this->on();
        $user = $this->user(2);
        $this->givePasskey($user);
        app(AccountManagement::class)->resetFactor($this->request($admin), $user->id);
        $mail = Mail::queued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'reset')->last();
        $token = Str::afterLast((string) $mail?->url, '/');
        $this->assertSame(PasskeyStep::Link, $this->step($user, code: true));
        $request = $this->request();
        $this->assertDenied('bei der Verwaltung', fn () => $this->enrolment()->requestLink($request, $user->id, self::LONG));
        $this->assertDenied('ungültig', fn () => $this->enrolment()->openReset($request, $token, 'falsch'));
        $this->enrolment()->openReset($request, $token, self::LONG);
        $this->assertTrue(AccountManagement::mustUseLink($user->id), 'erst der Passkey schliesst den Vorgang ab');
        $this->assertSame(1, $this->finish($request)['passkeys']);
        $this->assertFalse(AccountManagement::mustUseLink($user->id));
        $this->assertSame(PasskeyStep::Passkey, $this->step($user));

        // verfällt der Vorgang vor dem Abschluss, entsteht kein Passkey
        app(AccountManagement::class)->resetFactor($this->request($admin), $user->id, withCode: true);
        $request = $this->request();
        $code = app(AccountManagement::class)->resetFactor($this->request($admin), $user->id, withCode: true)['code'];
        $token = Str::afterLast((string) Mail::queued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'reset')->last()?->url, '/');
        $this->enrolment()->openReset($request, $token, (string) $code);
        DB::table('account_factor_resets')->where('status', 'issued')->update(['status' => 'expired', 'token_hash' => null, 'code_hash' => null]);
        $this->assertDenied('bei der Verwaltung', fn () => $this->finish($request, 'ein anderes langes Passwort'));
        $this->assertSame(0, Passkeys::count($user->id));
    }

    public function test_neues_konto(): void
    {
        $this->on();
        $old = $this->user(2);
        $new = $this->user(3, values: ['created_at' => now(), 'totp' => null]);
        $this->assertDenied('bei der Verwaltung', fn () => $this->enrolment()->startAfterActivation($this->request(), $old->id));
        $request = $this->request();
        $this->enrolment()->startAfterActivation($request, $new->id);
        $this->finish($request);
        $this->assertDenied('bei der Verwaltung', fn () => $this->enrolment()->startAfterActivation($this->request(), $new->id));
        $this->assertStringContainsString('Passkey', (new AccountRequestMail('invitation', 'https://schule.example/x', 168))->render());
        $this->assertStringNotContainsString('Passkey', (new AccountRequestMail('activation', 'https://schule.example/x', 72))->render(), 'selbst registriert: ausgenommen');
        foreach (array_keys(PasskeyMail::KINDS) as $kind) {
            $this->assertStringNotContainsString('person', (new PasskeyMail($kind, 'https://schule.example/x', '01.02.2027', 'fall'))->render());
        }
    }

    public function test_erlaubnis_gilt_kurz_und_nur_solange_nichts_geschieht(): void
    {
        $this->on();
        $user = $this->user(2);
        $request = $this->request();
        $this->enrolment()->startWithCode($request, $user->id, self::LONG, '123456');
        $user->forceFill(['lock_reason' => 'left'])->save();
        $this->assertDenied('abgelaufen', fn () => $this->enrolment()->options($request));
        $user->forceFill(['lock_reason' => null])->save();
        $this->enrolment()->startWithCode($request, $user->id, self::LONG, '123456');
        $this->travel(16)->minutes();
        $this->assertDenied('abgelaufen', fn () => $this->enrolment()->options($request));
        $this->enrolment()->startWithCode($request, $user->id, self::LONG, '123456');
        $answer = (new SoftAuthenticator)->register($this->enrolment()->options($request));
        $this->givePasskey($user);   // zugleich in einer anderen Sitzung
        $this->assertDenied('', fn () => $this->enrolment()->complete($request, $answer, 'Telefon'));
        $this->assertSame(1, Passkeys::count($user->id));
    }

    public function test_ausnahme(): void
    {
        $admin = $this->on();
        $user = $this->user(2);
        $exceptions = app(PasskeyExceptions::class);
        foreach ([
            ['zweiten Faktor', fn (): Request => $this->request($admin, fresh: false), $user, 30],
            ['fehlt das Recht', fn (): Request => $this->request($this->user(3, 'viewer')), $user, 30],
            ['1 bis 90', fn (): Request => $this->request($admin), $user, 91],
            ['eigene Konto', fn (): Request => $this->request($admin), $admin, 30],
            ['keine Ausnahme', fn (): Request => $this->request($admin), $this->user(4, 'admin'), 30],
            ['keine Ausnahme', fn (): Request => $this->request($admin), $this->user(5, values: ['privileged' => true]), 30],
            ['keine Ausnahme', fn (): Request => $this->request($admin), $this->user(6, values: ['emergency' => true]), 30],
            ['keine Ausnahme', fn (): Request => $this->request($admin), $this->user(9, 'admin', values: ['privileged' => false]), 30],   // das Modul stuft zu tief ein
            ['keine Ausnahme', fn (): Request => $this->request($admin), $this->user(7, values: ['groups' => 'student']), 30],
            ['gibt es nicht', fn (): Request => $this->request($admin), $this->user(8, values: ['organization_id' => self::OTHER_ORG]), 30],
        ] as [$message, $request, $target, $days]) {
            $this->assertDenied($message, fn () => $exceptions->grant($request(), $target->id, $days));
        }
        $this->later(40);
        $this->assertSame(PasskeyStep::Setup, $this->step($user, code: true));
        $this->assertSame('2027-03-08', $exceptions->grant($this->request($admin), $user->id, 30)->toDateString());
        $this->assertSame([PasskeyStep::Open, PasskeyStep::Link], [$this->step($user, code: true), $this->step($user)]);
        $this->assertFalse($this->requirement()->applies($user->id));
        $columns = Schema::getColumnListing(PasskeyRequirement::STATES);
        sort($columns);
        $this->assertSame(['account_id', 'created_at', 'deactivated_at', 'exception_by_id', 'exception_ended_at', 'exception_until', 'id', 'organization_id', 'restored_at', 'updated_at'], $columns, 'kein Feld für einen Grund');
        $this->assertSame([$user->id], array_column($exceptions->running($this->request($admin)), 'account_id'));
        $this->assertSame(1, $exceptions->count($this->request(PrUser::query()->findOrFail(sprintf('0193a1b2-0000-7000-8000-%012d', 3)))));
        Mail::assertQueued(PasskeyMail::class, fn (PasskeyMail $m): bool => $m->kind === 'exception' && $m->hasTo($user->email) && $m->until === '08.03.2027');
        Mail::assertQueued(PasskeyMail::class, fn (PasskeyMail $m): bool => $m->kind === 'exception_notice' && $m->hasTo('kontrolle@schule.example'));

        $exceptions->grant($this->request($admin), $user->id, 60);
        $this->assertCount(1, self::details('passkey.exception_extended'));
        $this->later(61);
        $this->assertSame(PasskeyStep::Setup, $this->step($user, code: true), 'wirkt sofort, nicht erst mit dem Lauf');
        $result = $this->requirement()->maintain();
        $this->assertSame([1, 0], [$result['exceptions'], $user->refresh()->lock_reason === null ? 0 : 1], '90 Tage zählen ab dem Ende der Ausnahme');
        $this->assertSame('expired', self::details('passkey.exception_ended')[0]['cause']);

        $exceptions->grant($this->request($admin), $user->id, 10);
        $exceptions->end($this->request($admin), $user->id);
        $this->assertSame([PasskeyStep::Setup, 0], [$this->step($user, code: true), $user->refresh()->sessions]);
        $this->assertDenied('keine Ausnahme', fn () => $exceptions->end($this->request($admin), $user->id));

        $exceptions->grant($this->request($admin), $user->id, 10);
        $user->forceFill(['privileged' => true])->save();
        $this->assertSame(PasskeyStep::Setup, $this->step($user, code: true), 'privilegiert: Ausnahme endet');
        $this->requirement()->maintain();
        $this->assertSame('privileged', last(self::details('passkey.exception_ended'))['cause']);
    }

    public function test_passkey_beendet_die_ausnahme(): void
    {
        $admin = $this->on();
        $user = $this->user(2);
        app(PasskeyExceptions::class)->grant($this->request($admin), $user->id, 30);
        $request = $this->request();
        $this->enrolment()->startWithCode($request, $user->id, self::LONG, '123456');
        $this->finish($request);
        $this->assertSame('passkey', self::details('passkey.exception_ended')[0]['cause']);
        $this->assertDatabaseCount(PasskeyRequirement::STATES, 0);
        $this->assertTrue($this->requirement()->applies($user->id));
    }

    public function test_deaktivieren_90_tage_nach_der_frist(): void
    {
        $admin = $this->on();
        $user = $this->user(2);
        $student = $this->user(3, values: ['groups' => 'student']);
        $last = $this->user(4, 'admin', ['organization_id' => self::OTHER_ORG]);
        $this->later(119);
        $this->assertSame(0, $this->requirement()->maintain()['deactivated']);
        $this->later(1);
        $this->assertSame(1, $this->requirement()->maintain()['deactivated']);
        $this->assertSame(['no_passkey', null], [$user->refresh()->lock_reason, $user->totp]);
        $this->assertSame([null, null], [$student->refresh()->lock_reason, $last->refresh()->lock_reason]);
        $this->assertSame(0, $this->requirement()->maintain()['deactivated']);

        app(AccountManagement::class)->unlock($this->request($admin), $user->id);
        $this->assertSame(PasskeyStep::Link, $this->step($user), 'entsperren allein öffnet nichts');
        $this->assertDenied('bei der Verwaltung', fn () => $this->enrolment()->requestLink($this->request(), $user->id, self::LONG));
        $this->assertSame(0, $this->requirement()->maintain()['deactivated']);
        app(AccountManagement::class)->resetFactor($this->request($admin), $user->id);
        $token = Str::afterLast((string) Mail::queued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'reset')->last()?->url, '/');
        $request = $this->request();
        $this->enrolment()->openReset($request, $token, self::LONG);
        $this->finish($request);
        $this->assertSame(PasskeyStep::Passkey, $this->step($user));
        $this->assertDatabaseCount(PasskeyRequirement::STATES, 0);
    }

    public function test_deaktiviertes_konto_mit_neuem_einmalcode_nach_dem_ausschalten(): void
    {
        $admin = $this->on();
        $user = $this->user(2);
        $this->later(120);
        $this->requirement()->maintain();
        PasskeyRequirement::disableOnServer('A-1');
        app(AccountManagement::class)->unlock($this->request($admin), $user->id);
        $this->assertSame(PasskeyStep::Link, $this->step($user), 'auch ohne Pflicht nie mit dem Passwort allein');
        app(AccountManagement::class)->resetFactor($this->request($admin), $user->id);
        $token = Str::afterLast((string) Mail::queued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'reset')->last()?->url, '/');
        app(AccountManagement::class)->completeReset($token, self::LONG, fn (string $id) => PrUser::query()->findOrFail($id)->forceFill(['totp' => '654321'])->save());
        $this->assertSame(PasskeyStep::Open, $this->step($user, code: true));
    }

    /** PP10: Was mit dem Passwort allein entstehen kann, belegt nichts. */
    public function test_gestohlenes_passwort_genuegt_waehrend_der_frist_nicht(): void
    {
        $this->on();
        $user = $this->user(2, values: ['totp' => null]);
        $this->assertSame(PasskeyStep::Prompt, $this->step($user));
        $this->later(1);
        $user->forceFill(['totp' => '123456', 'code_since' => now()])->save();
        $this->assertDenied('stimmen nicht', fn () => $this->enrolment()->startWithCode($this->request(), $user->id, self::LONG, '123456'));
        $user->forceFill(['own_address_at' => now()])->save();
        $this->assertDenied('bei der Verwaltung', fn () => $this->enrolment()->requestLink($this->request(), $user->id, self::LONG));
        $user->forceFill(['own_address_at' => null])->save();
        $this->enrolment()->requestLink($this->request(), $user->id, self::LONG);
        $this->token('setup');
    }

    public function test_passwort_allein_oeffnet_auch_nach_dem_ausschalten_nichts(): void
    {
        $this->on();
        $user = $this->user(2);
        $request = $this->request();
        $this->enrolment()->startWithCode($request, $user->id, self::LONG, '123456');
        $this->finish($request);
        PasskeyRequirement::disableOnServer('A-1');
        $this->assertSame(PasskeyStep::Passkey, $this->step($user));
        $this->assertSame(PasskeyStep::Open, $this->step($this->user(3)));
    }

    /** #385: Die Kontosperre gilt auch beim Einrichten, egal von welcher Adresse. */
    public function test_kontosperre_gilt_auch_beim_einrichten(): void
    {
        $this->on();
        $user = $this->user(2);
        for ($i = 0; $i < 10; $i++) {
            $request = $this->request();
            $request->server->set('REMOTE_ADDR', '192.0.2.'.$i);
            $this->assertDenied('stimmen nicht', fn () => $this->enrolment()->startWithCode($request, $user->id, 'falsches-passwort-beispiel', '123456'));
        }
        $this->assertDenied('in 15 Minuten', fn () => $this->enrolment()->startWithCode($this->request(), $user->id, self::LONG, '123456'));
        $this->travel(16)->minutes();
        $this->enrolment()->startWithCode($request = $this->request(), $user->id, self::LONG, '123456');
        $this->assertNotNull($this->enrolment()->pending($request));
    }

    public function test_falsche_codes_sind_je_konto_begrenzt(): void
    {
        config(['eduksx.auth.lock.failures' => 0]);   // hier zählt nur die eigene Grenze für Codes, die Kontosperre hat einen eigenen Test
        $this->on();
        $user = $this->user(2);
        for ($i = 0; $i < 12; $i++) {
            $request = $this->request();
            $request->server->set('REMOTE_ADDR', '192.0.2.'.$i);   // jedes Mal eine andere Adresse
            $this->assertDenied('stimmen nicht', fn () => $this->enrolment()->startWithCode($request, $user->id, self::LONG, '000000'));
            $this->assertDenied('Einmalcode eingeben', fn () => $this->enrolment()->requestLink($request, $user->id, self::LONG));
        }
        $this->assertDenied('stimmen nicht', fn () => $this->enrolment()->startWithCode($this->request(), $user->id, self::LONG, '123456'));
        $this->travel(61)->minutes();
        $this->enrolment()->startWithCode($request = $this->request(), $user->id, self::LONG, '123456');
        $this->assertNotNull($this->enrolment()->pending($request));
    }

    public function test_frist_beginnt_neu_wenn_konten_wieder_lokal_anmelden(): void
    {
        $this->on();
        $user = $this->user(2);
        $mode = fn (string $mode) => DB::table('auth_mode_changes')->insert(['id' => (string) Str::uuid7(), 'mode' => $mode, 'provider' => $mode === 'local' ? null : 'ident', 'changed_at' => now(), 'reason' => 'command']);
        $mode('federated');
        $this->later(130);
        $this->assertSame(0, $this->requirement()->maintain()['deactivated']);
        $mode('local');
        $this->assertSame(PasskeyStep::Prompt, $this->step($user, code: true));
        $this->assertSame(0, $this->requirement()->maintain()['deactivated']);
        $this->assertSame(now()->addDays(30)->toDateString(), $this->requirement()->dueAt($user->id)?->toDateString());
    }

    public function test_entsperrt_oder_zurueckgesetzt_wird_nicht_gleich_wieder_gesperrt(): void
    {
        $admin = $this->on();
        $away = $this->user(2, values: ['lock_reason' => 'left']);
        $reset = $this->user(3);
        $this->later(118);
        app(AccountManagement::class)->resetFactor($this->request($admin), $reset->id);
        $token = Str::afterLast((string) Mail::queued(AccountManagementMail::class, fn (AccountManagementMail $m): bool => $m->kind === 'reset')->last()?->url, '/');
        app(AccountManagement::class)->completeReset($token, self::LONG, fn (string $id) => PrUser::query()->findOrFail($id)->forceFill(['totp' => '654321', 'code_since' => now()])->save());
        $this->later(10);
        $away->forceFill(['lock_reason' => null, 'unlocked_at' => now()])->save();
        $this->assertSame(0, $this->requirement()->maintain()['deactivated']);
        $this->later(81);
        $this->assertSame(1, $this->requirement()->maintain()['deactivated']);
        $this->assertSame(['no_passkey', null], [$reset->refresh()->lock_reason, $away->refresh()->lock_reason]);
    }

    /** Vor dieser Fassung liess sich ein Gerät ohne Prüfung der Person einrichten; anmelden kann man sich damit nicht. */
    public function test_nie_benutzter_alter_passkey_zaehlt_nicht(): void
    {
        $admin = $this->user(1, 'admin');
        $user = $this->user(2);
        $this->givePasskey($admin, used: false);
        $this->givePasskey($user, used: false);
        DB::table(Passkeys::TABLE)->update(['created_on' => '2026-12-01']);
        $this->assertArrayHasKey('admin_passkey_missing', $this->requirement()->problems());
        DB::table(Passkeys::TABLE)->where('account_id', $admin->id)->update(['last_used_on' => '2026-12-02']);
        $this->requirement()->enable($this->request($admin));
        $this->later(31);
        $this->assertSame(1, $this->requirement()->maintain()['codes'], 'nur jener der Verwaltung');
        $this->assertSame(PasskeyStep::Setup, $this->step($user, code: true));
        $request = $this->request();
        $this->enrolment()->startWithCode($request, $user->id, self::LONG, '123456');
        $this->assertSame(2, $this->finish($request)['passkeys']);
    }

    public function test_code_gilt_einmal_und_beendet_andere_erlaubnisse(): void
    {
        $this->on();
        $user = $this->user(2);
        $request = $this->request();
        $this->enrolment()->startWithCode($request, $user->id, self::LONG, '123456');
        $codes = $this->finish($request)['recovery_codes'];
        $this->enrolment()->requestRecovery($user->id);
        $this->enrolment()->openLink($request, $this->token('recovery'), $codes[0]);
        $old = $request->session()->get(PasskeySetup::SESSION);
        $this->enrolment()->requestRecovery($user->id);
        $token = $this->token('recovery');
        $this->assertDenied('ungültig', fn () => $this->enrolment()->openLink($this->request(), $token, $codes[0]));
        $this->enrolment()->openLink($request = $this->request(), $token, $codes[1]);
        $this->finish($request);
        $request = $this->request();
        $request->session()->put(PasskeySetup::SESSION, $old);
        $this->assertDenied('bei der Verwaltung', fn () => $this->finish($request));
        $this->assertSame(2, Passkeys::count($user->id));
    }

    /** ZF9: Eine abgelaufene Frist ist kein Sicherheitsvorfall; ein geschütztes Konto entsperrt darum eine Person allein. */
    public function test_geschuetztes_konto_nach_der_frist_entsperren(): void
    {
        $admin = $this->on();
        $user = $this->user(2, values: ['privileged' => true]);
        $this->later(98);
        $this->assertSame(1, $this->requirement()->maintain()['deactivated']);
        $this->assertSame('no_passkey', $user->refresh()->lock_reason);
        app(AccountManagement::class)->unlock($this->request($admin), $user->id, RequestCheck::InPerson);
        $this->assertNull($user->refresh()->lock_reason);
        $this->assertSame(PasskeyStep::Link, $this->step($user, code: true), 'zurück nur mit Zurücksetzen');
    }

    public function test_notausgang_geht_auch_bei_gestoertem_protokoll(): void
    {
        $this->on();
        Schema::drop(SecurityLog::table());
        Schema::create(SecurityLog::table(), fn (Blueprint $t) => $t->id());
        $this->twoPeople('eduksx:passkey-pflicht', ['stand' => 'off', '--auftrag' => 'A-1'])->assertSuccessful()->run();
        $this->assertNull(PasskeyRequirement::enabledAt());
    }

    public function test_konto_geloescht_und_aufraeumen(): void
    {
        $admin = $this->on();
        $user = $this->user(2, values: ['totp' => null]);
        app(PasskeyExceptions::class)->grant($this->request($admin), $user->id, 5);
        $this->enrolment()->requestLink($this->request(), $user->id, self::LONG);
        $this->assertSame(1, PasskeyRequirement::forgetAccount(strtoupper($admin->id)));
        $this->assertDatabaseHas(PasskeyRequirement::STATES, ['account_id' => $user->id, 'exception_by_id' => null]);
        $this->assertSame(2, PasskeyRequirement::forgetAccount($user->id));
        $this->assertSame(0, PasskeyRequirement::forgetAccount(''));
        PasskeyRequirement::disableOnServer('A-1');
        $this->later(400);
        $this->requirement()->maintain();
        $this->assertDatabaseCount(PasskeyRequirement::CHANGES, 1);
        $this->assertNull(PasskeyRequirement::enabledAt());
    }

    public function test_ohne_tabellen_oder_anschluss_aendert_sich_nichts(): void
    {
        $user = $this->user(2);
        $this->app->offsetUnset(PasskeyAccounts::class);
        $this->assertNull(PasskeyRequirement::enabledAt());
        $this->artisan('eduksx:passkey-pflicht')->expectsOutputToContain('nicht eingerichtet')->assertSuccessful();
        $this->app->bind(PasskeyAccounts::class, PrAccounts::class);
        foreach ([PasskeySetup::LINKS, PasskeyRequirement::STATES, PasskeyRequirement::CHANGES] as $table) {
            Schema::drop($table);
        }
        $this->assertSame(['not_available'], array_keys($this->requirement()->problems()));
        $this->assertFalse($this->requirement()->maintain()['enabled']);
        $this->assertSame([PasskeyStep::Open, 0, 0], [$this->step($user), PasskeyRequirement::forgetAccount($user->id), PasskeySetup::prune()]);
    }
}

/**
 * @property string $id
 * @property string $email
 * @property string $role
 * @property string|null $organization_id
 * @property string $password
 * @property bool $privileged
 * @property bool $emergency
 * @property string $groups
 * @property bool $self_registered
 * @property string|null $lock_reason
 * @property string|null $totp
 * @property string|null $codes
 * @property int $sessions
 */
final class PrUser extends User
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $table = 'pr_users';

    protected $casts = ['privileged' => 'boolean', 'emergency' => 'boolean', 'self_registered' => 'boolean', 'duty_since' => 'immutable_datetime', 'code_since' => 'immutable_datetime', 'own_address_at' => 'immutable_datetime', 'unlocked_at' => 'immutable_datetime', 'privileged_since' => 'immutable_datetime',
        'password_link_at' => 'immutable_datetime', 'address_changed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
}

final class PrAccounts implements PasskeyAccounts
{
    public function passkeyAccount(string $accountId): ?PasskeyAccount
    {
        $user = PrUser::query()->find(strtolower($accountId));

        return $user instanceof PrUser ? self::duty($user) : null;
    }

    public function passkeyAccounts(): iterable
    {
        foreach (PrUser::query()->orderBy('id')->get() as $user) {
            yield self::duty($user);
        }
    }

    public function verifyCode(string $accountId, string $code): bool
    {
        return $this->user($accountId)->totp === $code;
    }

    public function forgetCode(string $accountId): void
    {
        $this->user($accountId)->forceFill(['totp' => null])->save();
    }

    public function recoveryCodes(string $accountId): array
    {
        return array_values((array) json_decode((string) $this->user($accountId)->codes, true));
    }

    public function storeRecoveryCodes(string $accountId, array $hashes): void
    {
        $this->user($accountId)->forceFill(['codes' => json_encode($hashes)])->save();
    }

    public function setPassword(string $accountId, string $password): void
    {
        $this->user($accountId)->forceFill(['password' => $password])->save();
    }

    public function endSessions(string $accountId): void
    {
        $this->user($accountId)->forceFill(['sessions' => 0])->save();
    }

    public function organizationId(Authenticatable $actor): ?string
    {
        return $actor instanceof PrUser ? $actor->organization_id : null;
    }

    public function isActive(Authenticatable $actor): bool
    {
        return $actor instanceof PrUser && $actor->lock_reason === null;
    }

    public function hasRight(string $accountId, string $right, ?string $organizationId): bool
    {
        return $this->user($accountId)->role === 'admin';
    }

    public function accounts(?string $organizationId): iterable
    {
        return [];
    }

    public function account(string $accountId, ?string $organizationId): ?ManagedAccount
    {
        $user = PrUser::query()->find(strtolower($accountId));

        return $user instanceof PrUser ? new ManagedAccount($user->id, $user->organization_id, 'Person', $user->email, [$user->role], $user->lock_reason !== null, $user->lock_reason,
            $user->totp !== null, $user->privileged, $user->emergency, true) : null;
    }

    public function compareRights(Authenticatable $actor, string $accountId): int
    {
        return $actor instanceof PrUser ? (int) ($actor->role === 'admin') <=> (int) ($this->user($accountId)->role === 'admin') : -1;
    }

    public function isLastAdministrator(string $accountId, ?string $organizationId): bool
    {
        return $this->user($accountId)->role === 'admin' && ! PrUser::query()->where('role', 'admin')->where('organization_id', $organizationId)->whereNull('lock_reason')->whereKeyNot($accountId)->exists();
    }

    public function lock(string $accountId, string $reason): void
    {
        $this->user($accountId)->forceFill(['lock_reason' => $reason, 'sessions' => 0])->save();
    }

    public function unlock(string $accountId): void
    {
        $this->user($accountId)->forceFill(['lock_reason' => null])->save();
    }

    public function clearSecondFactor(string $accountId): void
    {
        $this->user($accountId)->forceFill(['totp' => null, 'codes' => null, 'sessions' => 0])->save();
    }

    public function verifyPassword(string $accountId, string $password): bool
    {
        return hash_equals($this->user($accountId)->password, $password);
    }

    public function passwordResetByLinkAt(string $accountId): ?DateTimeInterface
    {
        return $this->user($accountId)->getAttribute('password_link_at');
    }

    public function addressChangedByOtherAt(string $accountId): ?DateTimeInterface
    {
        return $this->user($accountId)->getAttribute('address_changed_at');
    }

    private function user(string $id): PrUser
    {
        return PrUser::query()->findOrFail($id);
    }

    private static function duty(PrUser $user): PasskeyAccount
    {
        return new PasskeyAccount($user->id, $user->organization_id, $user->email, array_values(array_filter(explode(',', $user->groups))), $user->self_registered, $user->privileged, $user->role === 'admin',
            $user->emergency, $user->lock_reason !== null, $user->totp !== null ? $user->getAttribute('code_since') ?? $user->getAttribute('created_at') : null, $user->getAttribute('own_address_at'),
            $user->getAttribute('created_at'), $user->getAttribute('duty_since'), $user->getAttribute('privileged_since'), $user->getAttribute('unlocked_at'));
    }
}

/** Kontomodell ohne Notfallkonten über den Core: Es nennt nur, wie viele bereit sind. */
final class PrResolver implements AccountResolver, PasskeyEnforcementAccounts
{
    public static int $ready = 2;

    public function readyEmergencyAccounts(): int
    {
        return self::$ready;
    }

    public function emergencyAccountsReady(): bool
    {
        return self::$ready >= 2;
    }

    public function isEmergency(Authenticatable $account): bool
    {
        return $account instanceof PrUser && $account->emergency;
    }

    public function isExternal(Authenticatable $account): bool
    {
        return false;
    }

    public function revokeLocalSessions(Authenticatable $except): void {}

    public function activeAccountIds(): iterable
    {
        return [];
    }

    public function deactivate(string $accountId): void {}

    public function find(string $accountId): ?Authenticatable
    {
        return PrUser::query()->find($accountId);
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        return null;
    }

    public function isLocked(Authenticatable $account): bool
    {
        return false;
    }

    public function isPrivileged(Authenticatable $account): bool
    {
        return $account instanceof PrUser && $account->privileged;
    }

    public function verifyPassword(Authenticatable $account, string $password): bool
    {
        return false;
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
        return new Response;
    }
}
