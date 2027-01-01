<?php

namespace EduKSX\Core\Tests\Feature\Accounts;

use EduKSX\Core\Accounts\AllSessions;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\Recaller;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Notfall: alle Sitzungen beenden (#596). Alle Daten erfunden. */
final class AllSessionsTest extends TestCase
{
    use RefreshDatabase;

    private const ORGANIZATION = '0f1e2d3c-0000-4000-8000-00000000000a';

    private const PROOF = ['--ausfuehren' => true, '--auftrag' => 'V-2027-1', '--kuerzel' => 'ab'];

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'guest-access', 'account-management', 'account-passkeys', 'account-requests', 'student-passkeys'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('session.driver', 'database');
        $app['config']->set('auth.providers.users', ['driver' => 'eloquent', 'model' => SessionUser::class]);
        $app['config']->set('eduksx.commands.contact', 'betrieb@schule.example');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('sessions', function (Blueprint $t): void {
            $t->string('id')->primary();
            $t->string('user_id')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity');
        });
        Schema::create('session_users', function (Blueprint $t): void {
            $t->id();
            $t->string('password');
            $t->rememberToken();
        });
        Schema::create('password_reset_tokens', function (Blueprint $t): void {
            $t->string('email')->primary();
            $t->string('token');
        });
    }

    protected function tearDown(): void
    {
        AllSessions::reset();
        foreach (['sessions', 'session_users', 'password_reset_tokens'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function fill(): void
    {
        $later = now()->addHour();
        foreach (['a', 'b', 'c'] as $id) {
            DB::table('sessions')->insert(['id' => $id, 'payload' => '', 'last_activity' => time()]);
        }
        DB::table('session_users')->insert([['password' => 'x', 'remember_token' => 'merk-dir'], ['password' => 'x', 'remember_token' => null]]);
        DB::table('password_reset_tokens')->insert(['email' => 'lea@schule.example', 'token' => 'geheim']);
        $access = (string) Str::uuid7();
        $stamps = ['created_at' => now(), 'updated_at' => now()];
        DB::table('guest_accesses')->insert(['id' => $access, 'organization_id' => self::ORGANIZATION, 'purpose' => 'talk', 'link_channel' => 'letter', 'token_hash' => str_repeat('a', 64), 'expires_at' => $later] + $stamps);
        DB::table('guest_access_codes')->insert(['id' => (string) Str::uuid7(), 'organization_id' => self::ORGANIZATION, 'guest_access_id' => $access, 'code_hash' => str_repeat('b', 64), 'channel' => 'sms', 'expires_at' => $later] + $stamps);
        DB::table('guest_access_sessions')->insert(['id' => (string) Str::uuid7(), 'organization_id' => self::ORGANIZATION, 'guest_access_id' => $access, 'session_version' => 1, 'started_at' => now(), 'last_seen_at' => now(), 'expires_at' => $later] + $stamps);
        DB::table('account_requests')->insert(['id' => (string) Str::uuid7(), 'kind' => 'invitation', 'status' => 'invited', 'email' => 'x', 'email_hash' => str_repeat('f', 64), 'role' => 'viewer', 'token_hash' => str_repeat('c', 64), 'expires_at' => $later] + $stamps);
        DB::table('account_factor_resets')->insert(['id' => (string) Str::uuid7(), 'account_id' => '1', 'status' => 'issued', 'reset_at' => now(), 'token_hash' => str_repeat('d', 64), 'expires_at' => $later] + $stamps);
        DB::table('account_passkey_links')->insert(['id' => (string) Str::uuid7(), 'account_id' => '1', 'purpose' => 'setup', 'token_hash' => str_repeat('e', 64), 'expires_at' => $later, 'created_at' => now()]);
    }

    public function test_preview_changes_nothing(): void
    {
        $this->fill();
        $this->artisan('eduksx:sitzungen-beenden')->expectsOutputToContain('Vorschau, nichts geändert')->doesntExpectOutputToContain('lea@')->assertSuccessful()->run();

        $counts = array_filter(array_column(AllSessions::preview(), 'count', 'name'));
        $this->assertEquals(['sessions' => 3, 'remember_tokens' => 1, 'guest_sessions' => 1, 'guest_codes' => 1, 'account_links' => 1, 'factor_resets' => 1, 'passkey_links' => 1, 'password_resets' => 1], $counts);
        $this->assertSame(0, DB::table('security_events')->count());
    }

    public function test_everything_ends_with_an_order_and_only_counts_are_logged(): void
    {
        $this->fill();
        $this->artisan('eduksx:sitzungen-beenden', ['--ausfuehren' => true])->expectsOutputToContain('--auftrag')->assertFailed()->run();
        $this->assertSame(3, DB::table('sessions')->count(), 'ohne Auftrag endet nichts');

        $this->artisan('eduksx:sitzungen-beenden', self::PROOF)->expectsOutputToContain('Alle müssen sich neu anmelden')->assertSuccessful()->run();

        $this->assertSame([], array_filter(array_column(AllSessions::preview(), 'count', 'name')));
        $entry = DB::table('security_events')->where('action', 'system.sessions_ended')->sole();
        $this->assertSame(['sessions' => 3, 'remember_tokens' => 1], array_slice(json_decode((string) $entry->details, true), 0, 2));
        $this->assertSame(1, DB::table('security_events')->where('action', 'accounts.command.executed')->count());
        $all = (string) json_encode(DB::table('security_events')->get());
        foreach (['lea@', 'merk-dir', 'geheim', self::ORGANIZATION] as $content) {
            $this->assertStringNotContainsString($content, $all);
        }
    }

    public function test_guest_sessions_end_in_any_time_zone_and_accounts_without_a_model(): void
    {
        config(['app.timezone' => 'Europe/Zurich', 'auth.providers.users' => ['driver' => 'database', 'table' => 'session_users']]);
        $zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Zurich');
        try {
            $this->fill();
            foreach (['guest_access_codes', 'guest_access_sessions'] as $table) {
                DB::table($table)->update(['expires_at' => now('UTC')->addMinutes(10)->format('Y-m-d H:i:s')]);   // so schreibt GuestAccess
            }
            $ended = array_column(AllSessions::end(), 'count', 'name');
            $this->assertSame([1, 1, 1], [$ended['guest_codes'], $ended['guest_sessions'], $ended['remember_tokens']]);
            $this->assertSame(now('UTC')->format('Y-m-d H'), substr((string) DB::table('guest_access_sessions')->value('ended_at'), 0, 13));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    /** Weder die Sitzung noch «Angemeldet bleiben» führt danach noch hinein. */
    public function test_everyone_signs_in_again(): void
    {
        Route::middleware(['web', 'auth'])->get('intern', fn (): string => 'drin');
        Route::get('anmelden', fn (): string => 'Anmeldung')->name('login');
        $user = SessionUser::query()->forceCreate(['password' => 'x', 'remember_token' => 'merk-dir-gut']);
        $cookie = [Auth::guard('web')->getRecallerName() => $user->getKey().'|merk-dir-gut|'.Auth::guard('web')->hashPasswordForCookie('x')];
        $this->assertTrue((new Recaller($cookie[array_key_first($cookie)]))->valid());
        $this->withCookies($cookie)->get('intern')->assertSee('drin');
        $this->assertSame(1, DB::table('sessions')->where('user_id', $user->getKey())->count());
        AllSessions::end();
        $this->app['auth']->forgetGuards();   // neuer Aufruf: nichts aus dem Speicher
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');

        $this->withCookies($cookie)->get('intern')->assertRedirect('anmelden');
    }

    public function test_module_adds_its_own_ways(): void
    {
        $open = 4;
        AllSessions::alsoEnd('calendars', 'Kalenderabos', function () use (&$open): int {
            return $open;
        }, function () use (&$open): int {
            [$ended, $open] = [$open, 0];

            return $ended;
        });
        $this->artisan('eduksx:sitzungen-beenden')->expectsOutputToContain('Kalenderabos');
        $this->assertSame(4, array_column(AllSessions::end(), 'count', 'name')['calendars']);
        $this->assertSame(0, $open);
        $this->expectException(InvalidArgumentException::class);
        AllSessions::alsoEnd('sessions', 'x', fn (): int => 0, fn (): int => 0);
    }

    public function test_one_failure_does_not_keep_the_rest_open(): void
    {
        $this->fill();
        AllSessions::alsoEnd('broken', 'Defekt', fn (): int => throw new RuntimeException('lea@schule.example'), fn (): int => DB::table('gibt_es_nicht')->delete());

        $this->artisan('eduksx:sitzungen-beenden')->expectsOutputToContain('nicht zählbar')->assertSuccessful()->run();
        $this->artisan('eduksx:sitzungen-beenden', self::PROOF)->expectsOutputToContain('Nicht alles ist beendet')->doesntExpectOutputToContain('lea@')->assertFailed()->run();

        $this->assertSame(0, DB::table('sessions')->count());
        $this->assertSame(['broken'], json_decode((string) DB::table('security_events')->where('action', 'system.sessions_ended')->value('details'), true)['failed']);
    }

    /** @return array<string, array{string, int|null}> */
    public static function drivers(): array
    {
        return ['Dateien' => ['file', 2], 'nur im Speicher' => ['array', 0], 'Cookie' => ['cookie', null], 'Redis' => ['redis', null]];
    }

    #[DataProvider('drivers')]
    public function test_other_session_stores(string $driver, ?int $count): void
    {
        $folder = sys_get_temp_dir().'/sitzungen-'.bin2hex(random_bytes(4));
        mkdir($folder);
        config(['session.driver' => $driver, 'session.files' => $folder]);
        foreach ([str_repeat('a', 40), str_repeat('B', 40), '.gitignore'] as $file) {
            touch($folder.'/'.$file);
        }
        try {
            $this->assertSame($count, AllSessions::preview()[0]['count']);
            $this->assertSame($count, AllSessions::end()[0]['count']);
            $this->assertFileExists($folder.'/.gitignore');
            $this->assertSame($driver === 'file' ? 0 : 2, count(glob($folder.'/*') ?: []));
        } finally {
            array_map('unlink', [...(glob($folder.'/*') ?: []), $folder.'/.gitignore']);
            rmdir($folder);
        }
    }

    public function test_runs_without_the_security_log(): void
    {
        $this->fill();
        Schema::drop('security_events');
        $this->artisan('eduksx:sitzungen-beenden', self::PROOF)->assertSuccessful()->run();
        $this->assertSame(0, DB::table('sessions')->count());
    }
}

final class SessionUser extends User
{
    protected $table = 'session_users';

    public $timestamps = false;
}
