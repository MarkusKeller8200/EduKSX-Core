<?php

namespace EduKSX\Core\Tests\Feature\Auth;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\SignInEnvironment;
use EduKSX\Core\Auth\SignInNoticeMail;
use EduKSX\Core\Auth\SignInNotices;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Data\Descriptions;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/** Anmeldung aus einer ungewohnten Umgebung (#385, Rollenkonzept F140 i). Nur erfundene Konten und Adressen. */
final class SignInEnvironmentTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = '0193a1b2-0000-7000-8000-00000000f001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000f002';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/sign-in-environment');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.alerts.enabled', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-31T10:00:00Z');
        Mail::fake();
        SignInNotices::addressUsing(fn (string $account): string => 'konto-'.substr($account, -1).'@schule.example');
    }

    protected function tearDown(): void
    {
        SignInNotices::addressUsing(null);
        SignInEnvironment::countryUsing(null);
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** Anmelden und den Wert des Cookies danach zurückgeben. */
    private function signIn(?string $cookie = null, string $account = self::PERSON, array $server = []): string
    {
        $request = Request::create('/anmelden', 'POST', cookies: $cookie === null ? [] : [SignInEnvironment::COOKIE => $cookie], server: $server);
        SignInEnvironment::succeeded($request, $account);
        SignInEnvironment::succeeded($request, $account);   // doppelt gemeldet: derselbe Browser

        return (string) Cookie::queued(SignInEnvironment::COOKIE)?->getValue();
    }

    private function mails(int $count): void
    {
        Mail::assertQueued(SignInNoticeMail::class, $count);
    }

    public function test_first_sign_in_is_silent_and_a_new_browser_is_told_once_a_day(): void
    {
        $first = $this->signIn();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $first);
        $this->assertSame($first, $this->signIn($first));
        $this->mails(0);

        $second = $this->signIn();
        $this->assertNotSame($first, $second);
        $this->mails(1);
        Mail::assertQueued(SignInNoticeMail::class, fn (SignInNoticeMail $mail): bool => $mail->hasTo('konto-1@schule.example') && $mail->kind === 'unfamiliar');
        $this->signIn();
        $this->mails(1);

        CarbonImmutable::setTestNow('2027-01-01T10:00:01Z');
        $this->signIn($second);
        $this->mails(1);
        $this->signIn('ungültig');
        $this->mails(2);
    }

    public function test_the_server_stores_no_link_between_accounts_and_no_plain_value(): void
    {
        $value = $this->signIn();
        $this->signIn($value, self::OTHER);
        $rows = DB::table(SignInEnvironment::TABLE)->get();
        $this->assertCount(2, $rows);
        $this->assertCount(2, $rows->pluck('mark')->unique(), 'je Konto ein eigener Prüfwert');
        $this->assertSame(['2026-12'], $rows->pluck('last_seen_month')->unique()->all());
        $this->assertStringNotContainsString($value, (string) $rows->toJson());

        $cookie = Cookie::queued(SignInEnvironment::COOKIE);
        $this->assertTrue($cookie !== null && $cookie->isHttpOnly() && $cookie->getSameSite() === 'lax');
    }

    public function test_country_counts_only_from_a_trusted_source(): void
    {
        config(['eduksx.alerts.country_header' => 'X-Country']);
        $value = $this->signIn(null, self::PERSON, ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_COUNTRY' => 'CH']);
        $this->assertSame(0, DB::table(SignInEnvironment::TABLE)->where('kind', 'country')->count(), 'die Kopfzeile kann jede Person senden');

        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR);
        $proxy = fn (string $country): array => ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_COUNTRY' => $country];
        foreach (['ch', 'XX', 'T1', '<script>'] as $country) {
            $this->signIn($value, self::PERSON, $proxy($country));
        }
        $this->assertSame(['CH'], DB::table(SignInEnvironment::TABLE)->where('kind', 'country')->pluck('mark')->all());
        $this->mails(0);
        $this->signIn($value, self::PERSON, $proxy('NZ'));
        $this->mails(1);

        SignInEnvironment::countryUsing(fn (Request $request): string => 'IS');
        $this->signIn($value);
        $this->assertSame(['CH', 'IS', 'NZ'], DB::table(SignInEnvironment::TABLE)->where('kind', 'country')->orderBy('mark')->pluck('mark')->all());
        $this->assertStringNotContainsString('198.51.100.7', (string) DB::table(SignInEnvironment::TABLE)->get()->toJson());
    }

    public function test_marks_expire_are_limited_and_end_with_the_account(): void
    {
        $value = $this->signIn();
        foreach (range(1, 25) as $i) {
            $this->signIn();
        }
        $this->assertSame(SignInEnvironment::MAX, DB::table(SignInEnvironment::TABLE)->count());
        $this->signIn($value, self::OTHER);
        SecurityLog::forget(self::PERSON);
        $this->assertSame([self::OTHER], DB::table(SignInEnvironment::TABLE)->pluck('account_id')->all());

        CarbonImmutable::setTestNow('2027-05-30T00:00:00Z');   // 180 Tage nach dem 1. Dezember
        $this->assertSame(0, SignInEnvironment::prune());
        CarbonImmutable::setTestNow('2027-05-31T00:00:00Z');
        $this->assertSame(1, SignInEnvironment::prune());
    }

    public function test_a_person_can_be_told_what_is_stored(): void
    {
        $this->assertSame([], SignInEnvironment::describe(self::PERSON));
        $this->signIn();
        $this->assertSame([['kind' => 'browser', 'country' => null, 'last_seen_month' => '2026-12']], SignInEnvironment::describe(strtoupper(self::PERSON)));
    }

    public function test_key_change_keeps_known_browsers(): void
    {
        $value = $this->signIn();
        config(['app.previous_keys' => [config('app.key')], 'app.key' => 'base64:'.base64_encode(str_repeat('n', 32))]);
        $this->signIn($value);
        $this->assertSame(1, DB::table(SignInEnvironment::TABLE)->count());
        $this->mails(0);
    }

    public function test_switched_off_leaves_no_trace(): void
    {
        config(['eduksx.alerts.new_environment' => false]);
        $this->assertSame('', $this->signIn());
        config(['eduksx.alerts.new_environment' => true, 'eduksx.alerts.enabled' => false]);
        $this->assertSame('', $this->signIn());
        $this->assertSame(0, DB::table(SignInEnvironment::TABLE)->count());
    }

    public function test_mail_follows_the_response_and_names_time_and_module_only(): void
    {
        $this->signIn();
        Route::post('/probe', function (Request $request): string {
            SignInEnvironment::succeeded($request, self::PERSON);

            return Mail::queued(SignInNoticeMail::class)->isEmpty() ? 'noch keine Mail' : 'zu früh';
        });
        $this->post('/probe')->assertSee('noch keine Mail');
        $this->mails(1);

        foreach (['unfamiliar', 'locked'] as $kind) {
            $text = (new SignInNoticeMail($kind, '2026-12-31T10:00:00Z', 15))->render();
            $this->assertStringContainsString('31.12.2026, 11:00 Uhr', $text);
            $this->assertDoesNotMatchRegularExpression('/@|https?:|\d+\.\d+\.\d+\.\d+/', $text);
        }
    }

    public function test_table_is_classified_and_described(): void
    {
        $this->assertSame([], TableKinds::problems(SignInEnvironment::TABLE));
        $this->assertSame(array_keys(DataClasses::CORE[SignInEnvironment::TABLE]), Schema::getColumnListing(SignInEnvironment::TABLE));
        $this->assertNotNull(Descriptions::comment(SignInEnvironment::TABLE));
    }
}
