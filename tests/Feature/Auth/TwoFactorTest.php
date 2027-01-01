<?php

namespace EduKSX\Core\Tests\Feature\Auth;

use EduKSX\Core\Auth\PurposeConfirmation;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Auth\Totp;
use EduKSX\Core\Auth\TwoFactor;
use EduKSX\Core\Auth\TwoFactorThrottle;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Ablauf des zweiten Faktors für lokale Konten (#594). Nur erfundene Daten. */
final class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'passkeys'] as $area) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$area);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        $this->freezeTime();
        Schema::create('tf_users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->text('two_factor_secret')->nullable();
            $t->timestamp('two_factor_confirmed_at')->nullable();
            $t->unsignedBigInteger('two_factor_last_step')->nullable();
            $t->text('two_factor_recovery_codes')->nullable();
        });
    }

    private function user(int $n = 1): TwoFactorUser
    {
        $user = new TwoFactorUser;
        $user->forceFill(['id' => sprintf('0193a1b2-0000-7000-8000-%012d', $n)])->save();

        return $user->refresh();
    }

    private function request(?TwoFactorUser $user = null, string $ip = '192.0.2.1'): Request
    {
        $request = Request::create('/', 'POST', server: ['REMOTE_ADDR' => $ip]);
        $request->setLaravelSession(app('session')->driver('array'));
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    /** @return array{0: TwoFactorUser, 1: string, 2: list<string>, 3: Request} */
    private function ready(): array
    {
        $user = $this->user();
        $request = $this->request($user);
        $secret = TwoFactor::begin($request, $user, 'person@schule.example')['secret'];
        $codes = TwoFactor::confirm($request, $user, $this->code($secret));
        $this->travel(2)->minutes();

        return [$user, $secret, $codes, $request];
    }

    private function code(string $secret): string
    {
        return Totp::code($secret);
    }

    private function wrong(string $secret): string
    {
        $valid = array_map(fn (int $shift): string => Totp::code($secret, now()->getTimestamp() + $shift), [-60, -30, 0, 30, 60]);

        return (string) collect(['000000', '111111', '222222', '333333', '444444', '555555'])->first(fn (string $code): bool => ! in_array($code, $valid, true));
    }

    private function refused(callable $step, string $key): void
    {
        try {
            $step();
        } catch (ValidationException $e) {
            $this->assertSame(explode(':', (string) __('eduksx::auth.'.$key))[0], substr((string) $e->errors()['code'][0], 0, strlen(explode(':', (string) __('eduksx::auth.'.$key))[0])));

            return;
        }
        $this->fail('Erwartet: '.$key);
    }

    /** @return list<string> */
    private function actions(): array
    {
        return DB::table('security_events')->orderBy('id')->pluck('action')->all();
    }

    public function test_einrichten_speichert_erst_nach_der_bestaetigung(): void
    {
        $user = $this->user();
        $request = $this->request($user);
        ['secret' => $secret, 'uri' => $uri] = TwoFactor::begin($request, $user, 'person@schule.example');

        $this->assertStringStartsWith('otpauth://totp/', $uri);
        $this->assertStringNotContainsString($secret, (string) json_encode($request->session()->all()));
        $this->assertFalse(TwoFactor::enabled($user->refresh()));
        $this->refused(fn () => TwoFactor::confirm($request, $user, $this->wrong($secret)), 'step_up_wrong_code');

        $codes = TwoFactor::confirm($request, $user, $this->code($secret));
        $this->assertCount(8, $codes);
        $this->assertTrue(TwoFactor::enabled($user));
        $this->assertTrue(StepUp::isFresh($request));
        $raw = (string) json_encode(DB::table('tf_users')->first());
        $this->assertStringNotContainsString($secret, $raw);
        $this->assertStringNotContainsString($codes[0], $raw);
        $this->assertSame(['login.failed', 'mfa.enabled'], $this->actions());
        $this->refused(fn () => TwoFactor::confirm($request, $user, $this->code($secret)), 'two_factor_setup_expired');
    }

    public function test_einrichtung_verfaellt_und_gilt_nur_fuer_das_eigene_konto(): void
    {
        $user = $this->user();
        $request = $this->request($user);
        $secret = TwoFactor::begin($request, $user, 'a')['secret'];
        $this->refused(fn () => TwoFactor::confirm($request, $this->user(2), $this->code($secret)), 'two_factor_setup_expired');

        $secret = TwoFactor::begin($request, $user, 'a')['secret'];
        $this->travel(16)->minutes();
        $this->refused(fn () => TwoFactor::confirm($request, $user, $this->code($secret)), 'two_factor_setup_expired');
    }

    public function test_anmelden_mit_code_und_mit_wiederherstellungscode_je_einmal(): void
    {
        [$user, $secret, $codes] = $this->ready();
        $request = $this->request();
        $stale = TwoFactorUser::query()->findOrFail($user->id);   // wie eine gleichzeitige Anfrage: vor dem Verbrauch gelesen
        $code = $this->code($secret);

        $this->assertSame(TwoFactor::CODE, TwoFactor::challenge($request, $user, $code));
        $this->refused(fn () => TwoFactor::challenge($request, $stale, $code), 'step_up_wrong_code');
        $this->assertFalse(StepUp::verify($stale, $code));

        $stale = TwoFactorUser::query()->findOrFail($user->id);
        $this->assertSame(TwoFactor::RECOVERY_CODE, TwoFactor::challenge($request, $user, strtolower($codes[2])));
        $this->refused(fn () => TwoFactor::challenge($request, $stale, $codes[2]), 'step_up_wrong_code');
        $this->assertSame(7, TwoFactor::recoveryCodesLeft($user->refresh()));
    }

    public function test_fehlversuche_je_adresse_und_je_konto(): void
    {
        [$user, $secret] = $this->ready();
        for ($i = 0; $i < 5; $i++) {
            $this->refused(fn () => TwoFactor::challenge($this->request(), $user, $this->wrong($secret)), 'step_up_wrong_code');
        }
        $this->refused(fn () => TwoFactor::challenge($this->request(), $user, $this->code($secret)), 'step_up_locked');
        $this->assertSame('login.locked', collect($this->actions())->last());

        // von einer anderen Adresse geht es weiter, bis das Konto insgesamt zehn Fehlversuche hat
        for ($i = 0; $i < 5; $i++) {
            $this->refused(fn () => TwoFactor::challenge($this->request(ip: '192.0.2.2'), $user, $this->wrong($secret)), 'step_up_wrong_code');
        }
        $this->refused(fn () => TwoFactor::challenge($this->request(ip: '192.0.2.3'), $user, $this->code($secret)), 'step_up_locked');
        $this->assertSame(0, TwoFactorThrottle::blockedFor('anderes Konto', '192.0.2.1'));

        $this->travel(16)->minutes();
        $this->assertSame(TwoFactor::CODE, TwoFactor::challenge($this->request(), $user, $this->code($secret)));
    }

    public function test_richtige_codes_zaehlen_nicht_als_fehlversuche(): void
    {
        [$user, $secret] = $this->ready();
        for ($i = 0; $i < 12; $i++) {
            $this->assertSame(TwoFactor::CODE, TwoFactor::challenge($this->request(), $user, $this->code($secret)));
            $this->travel(30)->seconds();
        }
    }

    public function test_bestehender_faktor_laesst_sich_nur_frisch_bestaetigt_aendern(): void
    {
        [$user, $secret, $codes, $request] = $this->ready();
        $this->travel(11)->minutes();
        foreach ([fn () => TwoFactor::begin($request, $user, 'a'), fn () => TwoFactor::renewRecoveryCodes($request, $user), fn () => TwoFactor::disable($request, $user, false)] as $step) {
            $this->refused($step, 'two_factor_confirm_first');
        }

        TwoFactor::challenge($request, $user, $this->code($secret));
        $new = TwoFactor::renewRecoveryCodes($request, $user);
        $this->refused(fn () => TwoFactor::challenge($request, $user, $codes[0]), 'step_up_wrong_code');
        $this->assertSame(TwoFactor::RECOVERY_CODE, TwoFactor::challenge($request, $user, $new[0]));

        $this->refused(fn () => TwoFactor::disable($request, $user, true), 'two_factor_required');
        TwoFactor::disable($request, $user, false);
        $this->assertFalse(TwoFactor::enabled($user->refresh()));
        $this->assertFalse(StepUp::isFresh($request));
        $this->refused(fn () => TwoFactor::renewRecoveryCodes($request, $user), 'two_factor_missing');
        $this->refused(fn () => TwoFactor::challenge($request, $user, $new[1]), 'step_up_wrong_code');
        $this->assertSame('mfa.disabled', collect($this->actions())->reject(fn (string $a): bool => str_starts_with($a, 'login.'))->last());
    }

    public function test_geheimnis_ohne_verschluesselung_wird_abgewiesen(): void
    {
        $this->user();
        $plain = (new class extends User
        {
            protected $table = 'tf_users';

            protected $keyType = 'string';
        })->newQuery()->firstOrFail();

        $this->expectException(LogicException::class);
        TwoFactor::begin($this->request(), $plain, 'a');
    }

    public function test_bestaetigung_fuer_genau_einen_abruf(): void
    {
        $user = $this->user();
        $request = $this->request($user);
        PurposeConfirmation::confirmed($request, 'students.export', 'auftrag-1');
        $before = $request->session()->all();

        $this->assertFalse(PurposeConfirmation::take($request, 'students.export', 'auftrag-2'));
        $this->assertFalse(PurposeConfirmation::take($request, 'students.delete', 'auftrag-1'));
        $request->setUserResolver(fn () => $this->user(2));
        $this->assertFalse(PurposeConfirmation::take($request, 'students.export', 'auftrag-1'));
        $request->setUserResolver(fn () => $user);
        $this->assertTrue(PurposeConfirmation::take($request, 'students.export', 'auftrag-1'));
        $this->assertFalse(PurposeConfirmation::take($request, 'students.export', 'auftrag-1'));
        $request->session()->replace($before);   // gleichzeitige Anfrage mit dem früheren Stand der Sitzung
        $this->assertFalse(PurposeConfirmation::take($request, 'students.export', 'auftrag-1'));
        $this->assertFalse(StepUp::isFresh($request));

        PurposeConfirmation::confirmed($request, 'students.export', 'auftrag-1');
        $this->travel(3)->minutes();
        $this->assertFalse(PurposeConfirmation::take($request, 'students.export', 'auftrag-1'));
        $this->assertSame(['mfa.purpose_confirmed', 'mfa.purpose_confirmed'], $this->actions());
    }
}

/** @property string $id */
final class TwoFactorUser extends User
{
    protected $table = 'tf_users';

    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $casts = ['two_factor_secret' => 'encrypted', 'two_factor_confirmed_at' => 'datetime', 'two_factor_recovery_codes' => 'array'];

    /** #662: Was im Protokoll steht, ist Teil der Zusage: Schritt, Art des Faktors und Anzahl, sonst nichts. */
    public function test_log_names_step_method_and_number_of_factors(): void
    {
        $details = fn (): array => DB::table('security_events')->orderBy('id')->get(['action', 'details'])->map(fn ($row): array => [$row->action, json_decode((string) $row->details, true)])->all();
        $user = $this->user();
        $request = $this->request($user);
        $secret = TwoFactor::begin($request, $user, 'a')['secret'];
        $this->refused(fn () => TwoFactor::confirm($request, $user, $this->wrong($secret)), 'step_up_wrong_code');
        $codes = TwoFactor::confirm($request, $user, $this->code($secret));
        $this->assertEquals([['login.failed', ['step' => 'setup', 'method' => TwoFactor::CODE]], ['mfa.enabled', ['step' => 'setup', 'method' => TwoFactor::CODE]]], $details());

        $this->travel(2)->minutes();
        $this->refused(fn () => TwoFactor::challenge($this->request(), $user, $this->wrong($secret)), 'step_up_wrong_code');
        TwoFactor::challenge($this->request(), $user, $this->code($secret));
        TwoFactor::challenge($this->request(), $user, $codes[0]);
        $this->assertEquals([['login.failed', ['step' => 'second_factor']], ['login.succeeded', ['step' => 'second_factor', 'method' => TwoFactor::CODE, 'factors' => 2]],
            ['login.succeeded', ['step' => 'second_factor', 'method' => TwoFactor::RECOVERY_CODE, 'factors' => 2]]], array_slice($details(), 2));

        $this->travel(1)->minutes();
        TwoFactor::renewRecoveryCodes($request, $user);
        $this->assertEquals(['mfa.recovery_codes_renewed', ['step' => 'setup']], $details()[5]);
        for ($i = 0; $i < 5; $i++) {
            $this->refused(fn () => TwoFactor::challenge($this->request(), $user, $this->wrong($secret)), 'step_up_wrong_code');
        }
        try {
            TwoFactor::challenge($this->request(), $user, $this->code($secret));
            $this->fail('Nach fünf Fehlversuchen gesperrt.');
        } catch (ValidationException $e) {
            $this->assertSame((string) __('eduksx::auth.step_up_locked', ['seconds' => TwoFactorThrottle::ADDRESS_SECONDS]), $e->errors()['code'][0], 'mit Wartezeit');
        }
        $this->assertEquals(['login.locked', ['step' => 'second_factor']], collect($details())->last());
    }

    public function test_setup_is_valid_for_exactly_fifteen_minutes(): void
    {
        $user = $this->user();
        $request = $this->request($user);
        $secret = TwoFactor::begin($request, $user, 'a')['secret'];
        $this->travel(15)->minutes();
        $this->refused(fn () => TwoFactor::confirm($request, $user, $this->wrong($secret)), 'step_up_wrong_code');   // noch gültig
        $this->travel(1)->seconds();
        $this->refused(fn () => TwoFactor::confirm($request, $user, $this->code($secret)), 'two_factor_setup_expired');
    }
}
