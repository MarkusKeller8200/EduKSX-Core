<?php

namespace EduKSX\Core\Tests\Feature\Auth;

use EduKSX\Core\Auth\AllowedDomains;
use EduKSX\Core\Auth\LocalLogin;
use EduKSX\Core\Auth\LoginThrottle;
use EduKSX\Core\Auth\PasswordRules;
use EduKSX\Core\Auth\RecoveryCodes;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Auth\Totp;
use EduKSX\Core\Auth\TwoFactorThrottle;
use EduKSX\Core\Security\AlertCounter;
use EduKSX\Core\Settings\Settings;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

/** Grenzwerte und Regeln der Anmeldung genau an der Grenze (#662, Mutationstests). */
final class LimitsAndRulesTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNT = '0193a1b2-0000-7000-8000-00000000000A';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/settings');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        $this->freezeSecond();
    }

    protected function tearDown(): void
    {
        PasswordRules::flush();
        parent::tearDown();
    }

    public function test_recovery_code_has_exactly_ten_characters(): void
    {
        $hashes = array_map(fn (string $code): string => Hash::make($code), ['AAAAABBBBB', 'CCCCCDDDDD', 'EEEEEFFFFF', 'AAAAABBBBB1']);
        foreach (['AAAAABBBBB1', '1AAAAABBBBB', 'AAAAABBBB', '', 'AAAAA_BBBBB'] as $code) {
            $this->assertNull(RecoveryCodes::use($code, $hashes), $code);
        }
        $this->assertNull(RecoveryCodes::use('GGGGGHHHHH', $hashes));
        $this->assertSame([$hashes[1], $hashes[2], $hashes[3]], RecoveryCodes::use("\taaaaa-bbbbb\n", $hashes), 'verbraucht, der Rest neu gezählt');
    }

    public function test_password_rules_at_the_limits(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'liste');
        file_put_contents($file, "# Kommentar zur Liste\n\n  ÄPFEL-und-birnen-2027 \nzweite-zeile-der-liste\n");
        config(['eduksx.auth.password_blocklist' => $file]);
        $valid = fn (string $password, bool $second = false): bool => Validator::make(['p' => $password], ['p' => $second ? PasswordRules::rule(true) : PasswordRules::rule()])->passes();
        $this->assertSame([false, true, false, true], [$valid(str_repeat('a', 14)), $valid(str_repeat('a', 15)), $valid(str_repeat('a', 11), true), $valid(str_repeat('a', 12), true)]);
        $this->assertSame([true, false], [$valid(str_repeat('a', 128)), $valid(str_repeat('a', 129))]);
        $this->assertSame([true, true, false, false], [PasswordRules::isBlocked('äpfel-UND-birnen-2027'), PasswordRules::isBlocked('zweite-zeile-der-liste'), PasswordRules::isBlocked('# kommentar zur liste'), PasswordRules::isBlocked('')]);
        $this->assertFalse($valid('Äpfel-und-Birnen-2027'));

        // dieselbe Datei liest der Prozess nur einmal; flush() und eine andere Datei lesen neu
        file_put_contents($file, "ganz-neue-liste-2027\n");
        $this->assertFalse(PasswordRules::isBlocked('ganz-neue-liste-2027'));
        PasswordRules::flush();
        $this->assertTrue(PasswordRules::isBlocked('ganz-neue-liste-2027'));
        unlink($file);
    }

    public function test_external_breach_check_only_when_switched_on(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $check = fn () => Validator::make(['p' => 'ein-langes-passwort-2027'], ['p' => PasswordRules::rule()])->passes();
        $check();
        Http::assertNothingSent();   // ohne Einstellung im Modul
        $settings = app(Settings::class);
        foreach (LocalLogin::definitions() as $key => $definition) {
            $settings->define($key, $definition);
        }
        $check();
        Http::assertNothingSent();   // Vorgabe aus (AN5)
        $settings->set(['auth.password_breach_check' => true]);
        $check();
        Http::assertSentCount(1);
    }

    public function test_allowed_domains_are_read_exactly(): void
    {
        $this->assertSame(['schule.example', 'ksx.example'], AllowedDomains::parse(' Schule.example ,, ksx.example, schule.EXAMPLE,'));
        $settings = app(Settings::class);
        AllowedDomains::register($settings);
        $settings->set([AllowedDomains::SETTING => 'schule.example, ksx.example']);
        foreach ([' anna@schule.example ' => true, 'anna@KSX.example' => true, 'anna@sub.schule.example' => false, 'schule.example' => false, 'anna@fremd.example' => false] as $email => $expected) {
            $this->assertSame($expected, AllowedDomains::allows($email), $email);
        }
        $this->assertStringContainsString('schule.example, ksx.example', AllowedDomains::message());
    }

    public function test_second_factor_limits_count_down(): void
    {
        for ($i = 0; $i < TwoFactorThrottle::PER_ADDRESS; $i++) {
            $this->assertSame(0, TwoFactorThrottle::attempt(self::ACCOUNT, '192.0.2.1'));
        }
        $this->assertSame(TwoFactorThrottle::ADDRESS_SECONDS, TwoFactorThrottle::attempt(strtolower(self::ACCOUNT), '192.0.2.1'), 'Schreibweise der ID zählt nicht');
        $this->travel(TwoFactorThrottle::ADDRESS_SECONDS - 1)->seconds();
        $this->assertSame(1, TwoFactorThrottle::blockedFor(self::ACCOUNT, '192.0.2.1'));
        $this->travel(1)->seconds();
        $this->assertSame(0, TwoFactorThrottle::blockedFor(self::ACCOUNT, '192.0.2.1'));
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(0, TwoFactorThrottle::attempt(self::ACCOUNT, '192.0.2.'.(10 + $i)));
        }
        $this->assertSame(TwoFactorThrottle::ACCOUNT_SECONDS - TwoFactorThrottle::ADDRESS_SECONDS, TwoFactorThrottle::attempt(self::ACCOUNT, '192.0.2.99'), 'zehn je Konto');
    }

    public function test_account_lock_is_logged_and_counts_anew(): void
    {
        config(['eduksx.auth.lock' => ['failures' => 3, 'window' => 15, 'minutes' => 2]]);
        foreach ([1, 2, 3] as $n) {
            $this->assertSame(0, LoginThrottle::blockedFor('anna@schule.example', '192.0.2.'.$n));
            LoginThrottle::hit('anna@schule.example', '192.0.2.'.$n, self::ACCOUNT);
        }
        $this->assertSame(120, LoginThrottle::blockedFor(' Anna@schule.example', '192.0.2.9'));
        $row = DB::table('security_events')->where('action', 'login.locked')->first();
        $this->assertNotNull($row);
        $this->assertEquals(['failures' => 3, 'minutes' => 2], json_decode((string) $row->details, true));
        $this->travel(2)->minutes();
        $this->assertSame(0, LoginThrottle::blockedFor('anna@schule.example', '192.0.2.9'));
        LoginThrottle::hit('anna@schule.example', '192.0.2.4', self::ACCOUNT);
        $this->assertSame(0, LoginThrottle::blockedFor('anna@schule.example', '192.0.2.9'), 'nach der Sperre beginnt die Zählung neu');
    }

    public function test_lock_settings_outside_the_range_fall_back(): void
    {
        foreach ([[0, 60], [1, 60], [2, 120], [1440, 86400], [1441, 86400], [-5, 900], ['30', 900]] as $i => [$minutes, $seconds]) {
            config(['eduksx.auth.lock' => ['failures' => 1, 'window' => 15, 'minutes' => $minutes]]);
            LoginThrottle::hit("konto{$i}@schule.example", "192.0.2.{$i}", null);
            $this->assertSame($seconds, LoginThrottle::blockedFor("konto{$i}@schule.example", '192.0.2.99'), json_encode($minutes, JSON_THROW_ON_ERROR));
        }
        $this->assertSame(900, AlertCounter::remaining('login:konto5@schule.example', 'lock'), 'eigener Vorsatz, getrennt von anderen Zählern');
    }

    public function test_step_up_lasts_to_the_second(): void
    {
        foreach ([0 => 60, 1 => 60, 5 => 300, 10 => 600, 99 => 600] as $minutes => $seconds) {
            config(['eduksx.auth.step_up_minutes' => $minutes]);
            $request = Request::create('/');
            $request->setLaravelSession(app('session')->driver('array'));
            $request->session()->put(StepUp::SESSION, now()->getTimestamp() - $seconds);
            $this->assertTrue(StepUp::isFresh($request), "{$minutes} Minuten, letzte Sekunde");
            $request->session()->put(StepUp::SESSION, now()->getTimestamp() - $seconds - 1);
            $this->assertFalse(StepUp::isFresh($request), "{$minutes} Minuten, danach");
        }
    }

    public function test_issuer_of_the_app_entry_comes_from_the_module(): void
    {
        config(['eduksx.manifest.name' => null, 'eduksx.module' => 'glossary']);
        $this->assertStringStartsWith('otpauth://totp/EduKSX-Glossary%3Aanna?', Totp::uri('ABC', 'anna'));
        config(['eduksx.manifest.name' => 'Mein Modul']);
        $this->assertStringStartsWith('otpauth://totp/Mein%20Modul%3Aanna?', Totp::uri('ABC', 'anna'));
    }
}
