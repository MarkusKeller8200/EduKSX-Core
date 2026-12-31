<?php

namespace EduKSX\Core\Tests\Feature\Security;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Auth\LoginThrottle;
use EduKSX\Core\Auth\SignInNoticeMail;
use EduKSX\Core\Auth\SignInNotices;
use EduKSX\Core\Security\AlertCounter;
use EduKSX\Core\Security\AlertMail;
use EduKSX\Core\Security\Alerts;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Auffällige Zugriffe und Angriffe melden (#298, #385, Rollenkonzept F141 g, h). Nur erfundene Konten, Schulen und Adressen. */
final class AlertsTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = '0193a1b2-0000-7000-8000-00000000f001';

    private const SCHOOL = '0193a1b2-0000-7000-8000-00000000a001';

    private const LOGIN = 'konto-eins@schule.example';

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'access-state', 'access-assignments'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.name', 'Demomodul');
        $app['config']->set('eduksx.alerts.enabled', true);
        $app['config']->set('eduksx.alerts.contacts', 'betrieb@verwaltung.example');
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-31T10:00:00Z');
        Mail::fake();
        AccessAudit::toSecurityLog();
        Alerts::schoolUsing(fn (string $organization): ?string => $organization === self::SCHOOL ? 'sicherheit@schule.example' : null);
        SignInNotices::addressUsing(fn (string $account): ?string => $account === self::PERSON ? self::LOGIN : null);
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        Alerts::schoolUsing(null);
        SignInNotices::addressUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $entry */
    private static function decided(array $entry): void
    {
        AccessAudit::write([...['ability' => 'pupils.read_protected', 'allowed' => true, 'reason' => 'allowed', 'actor' => 'person', 'subject' => self::PERSON,
            'organization_id' => self::SCHOOL, 'context' => 'organization'], ...$entry]);
    }

    /** @return list<object> */
    private static function alerts(string $pattern): array
    {
        return array_values(DB::table('security_events')->where('action', 'alert.'.$pattern)->get()->all());
    }

    /** @return list<string> */
    private static function records(int $count, int $from = 1): array
    {
        return array_map(fn (int $n): string => sprintf('0193a1b2-0000-7000-8000-%012d', $n), range($from, $from + $count - 1));
    }

    private static function open(int $count, int $from = 1, string $kind = 'elevated'): void
    {
        foreach (array_chunk(self::records($count, $from), 100) as $records) {
            self::decided([$kind => true, 'records' => $records]);
        }
    }

    public function test_many_protected_records_are_reported_once_an_hour_to_the_school(): void
    {
        self::open(199);
        self::open(199);   // dieselben Datensätze zählen nicht nochmals
        $this->assertSame([], self::alerts('protected_records'));

        self::open(5, 200);
        $entry = self::alerts('protected_records');
        $this->assertCount(1, $entry);
        $this->assertSame(self::SCHOOL, $entry[0]->organization_id);
        $this->assertSame(self::PERSON, $entry[0]->target_id);
        $this->assertSame('system', $entry[0]->actor_type);
        $this->assertSame(['scope' => 'elevated', 'count' => 204, 'threshold' => 200, 'minutes' => 60, 'recipients' => 1], json_decode($entry[0]->details, true));
        $this->assertSame(365, SecurityRetention::days(SecurityRetention::category('alert.protected_records')));
        Mail::assertQueued(AlertMail::class, 1);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('sicherheit@schule.example'));

        self::open(5, 300);
        $this->assertCount(1, self::alerts('protected_records'), 'höchstens einmal je Stunde');
        CarbonImmutable::setTestNow('2026-12-31T11:00:01Z');
        self::open(100, 400);
        $this->assertCount(1, self::alerts('protected_records'), 'das Zeitfenster ist vorbei');
        self::open(100, 500);
        $this->assertCount(2, self::alerts('protected_records'));
    }

    public function test_sensitive_records_have_a_lower_threshold_and_exports_do_not_count(): void
    {
        self::open(49, 1, 'sensitive');
        self::decided(['sensitive' => true, 'records' => self::records(100, 200), 'export' => true]);
        self::decided(['sensitive' => true, 'ability' => 'pupils.export_all', 'records' => self::records(100, 300)]);
        self::decided(['sensitive' => true, 'records' => self::records(100, 400), 'actor' => 'service']);
        $this->assertSame([], self::alerts('protected_records'));
        self::open(1, 50, 'sensitive');
        $this->assertCount(1, self::alerts('protected_records'));
    }

    /** Speichern ohne Referenz ist kein Öffnen eines Datensatzes. */
    public function test_saving_without_reference_is_not_opening(): void
    {
        foreach (['POST' => 0, 'GET' => 1] as $method => $expected) {
            for ($i = 0; $i < 50; $i++) {
                $this->app->instance('request', Request::create('/', $method));
                self::decided(['sensitive' => true]);
            }
            $this->assertCount($expected, self::alerts('protected_records'), $method);
        }
    }

    /** Scheitert der Eintrag, geht die Meldung trotzdem hinaus. */
    public function test_mail_goes_out_when_the_entry_fails(): void
    {
        DB::listen(fn (QueryExecuted $query) => throw_if(str_contains($query->sql, 'insert into "security_events"'), new RuntimeException('Protokoll gestört')));
        Alerts::report(Alerts::PROTECTED_RECORDS, 'sensitive', self::PERSON, 50, self::SCHOOL, self::PERSON);
        Mail::assertQueued(AlertMail::class, 1);
    }

    /** Ein Zähler, der tagelang nie leer wird, bleibt für die Löschung des Kontos auffindbar. */
    public function test_a_lasting_counter_is_still_found(): void
    {
        for ($hour = 0; $hour < 60; $hour++) {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-31T10:00:00Z')->addMinutes($hour * 30));
            $count = AlertCounter::add(self::PERSON, 'dauer', 60);
        }
        $this->assertGreaterThan(1, $count);
        $this->assertSame(1, AlertCounter::forget(self::PERSON));
    }

    /** Was nur bei einem bestehenden Konto geschieht, läuft nach der Antwort: Ihre Dauer verrät sonst, dass es das Konto gibt. */
    public function test_lock_entry_follows_the_response(): void
    {
        $during = null;
        Route::post('/anmelden', function () use (&$during): string {
            for ($i = 1; $i <= 10; $i++) {
                LoginThrottle::hit(self::LOGIN, '192.0.2.'.$i, self::PERSON);
            }
            $during = DB::table('security_events')->where('action', 'login.locked')->count();

            return 'nein';
        });
        $this->post('/anmelden')->assertOk();
        $this->assertSame([0, 1], [$during, DB::table('security_events')->where('action', 'login.locked')->count()]);
        $this->app->terminate();
        $this->assertSame(1, DB::table('security_events')->where('action', 'login.locked')->count());
    }

    public function test_repeated_and_scattered_denials_are_reported(): void
    {
        $denied = ['allowed' => false, 'reason' => AccessDecision::NO_PATH];
        for ($i = 0; $i < 19; $i++) {
            self::decided($denied);
            self::decided([...$denied, 'reason' => AccessDecision::STEP_UP]);   // nur eine Bestätigung nötig
            self::decided([...$denied, 'reason' => AccessDecision::STALE]);
        }
        $this->assertSame([], self::alerts('denials'));
        self::decided($denied);
        $this->assertSame('same', json_decode(self::alerts('denials')[0]->details, true)['scope']);

        $other = (string) Str::uuid();
        foreach (self::records(10) as $record) {
            self::decided([...$denied, 'subject' => $other, 'elevated' => true, 'records' => [$record]]);
        }
        $entries = self::alerts('denials');
        $this->assertCount(2, $entries);
        $this->assertSame(['records', $other], [json_decode($entries[1]->details, true)['scope'], $entries[1]->target_id]);
    }

    public function test_denials_at_the_platform_go_to_the_operator(): void
    {
        for ($i = 0; $i < 20; $i++) {
            self::decided(['allowed' => false, 'reason' => AccessDecision::NO_PATH, 'organization_id' => null, 'context' => 'platform']);
        }
        $this->assertNull(self::alerts('denials')[0]->organization_id);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('betrieb@verwaltung.example'));
        Mail::assertQueuedCount(1);
    }

    public function test_combined_denials_name_the_number_of_records(): void
    {
        config(['eduksx.alerts.enabled' => false]);
        foreach (array_chunk(self::records(130), 10) as $records) {
            self::decided(['allowed' => false, 'reason' => AccessDecision::NO_PATH, 'elevated' => true, 'records' => $records]);
        }
        CarbonImmutable::setTestNow('2026-12-31T11:00:01Z');
        $this->assertSame(1, AccessAudit::flushDenied());
        $details = json_decode((string) DB::table('security_events')->where('action', 'access.decision.denied')->orderByDesc('occurred_at')->orderByDesc('id')->value('details'), true);
        $this->assertSame([12, 130], [$details['repeated'], $details['records_distinct']]);
        $this->assertSame(self::records(100), $details['records']);
        $this->assertSame(0, DB::table('security_events')->where('action', 'like', 'alert.%')->count());
    }

    public function test_every_new_platform_role_is_reported_to_the_operator(): void
    {
        config(['eduksx.module' => 'glossary', 'eduksx.access_state.enabled' => true, 'eduksx.access_state.local' => true, 'eduksx.access_state.ident_url' => null,
            'eduksx.access_platform.operator_role' => 'platform_admin', 'eduksx.access' => ['schema' => 2, 'mode' => 'hybrid', 'abilities' => ['platform.manage' => [
                'inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'category' => 'technical', 'actors' => ['person'], 'sensitive' => false, 'approval' => false,
                'step_up' => true, 'expiry_required' => true, 'audit' => true, 'scope_types' => [], 'label' => 'Plattform verwalten', 'context' => 'platform']],
                'roles' => ['platform_admin' => ['platform.manage']], 'function_roles' => []]]);
        PlatformAssignments::installOperator(self::PERSON, 'GS-2026-17');
        $entry = self::alerts('elevated_rights');
        $this->assertCount(1, $entry);
        $this->assertSame([null, self::PERSON], [$entry[0]->organization_id, $entry[0]->target_id]);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('betrieb@verwaltung.example') && $mail->pattern === Alerts::ELEVATED_RIGHTS);
    }

    public function test_new_organization_admin_is_reported_to_the_school(): void
    {
        config(['eduksx.module' => 'glossary', 'eduksx.access_state.enabled' => true, 'eduksx.access_state.local' => true, 'eduksx.access_state.ident_url' => null,
            'eduksx.access' => ['schema' => 2, 'mode' => 'organization', 'abilities' => ['terms.read' => [
                'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional', 'actors' => ['person'], 'sensitive' => false, 'approval' => false,
                'step_up' => false, 'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization'], 'label' => 'Begriffe lesen']],
                'roles' => ['reader' => ['terms.read']], 'function_roles' => ['org_admin' => ['reader']]]]);
        Assignments::installFirstAdmin(self::SCHOOL, self::PERSON, 'GS-2026-18');
        $entry = self::alerts('elevated_rights');
        $this->assertCount(1, $entry);
        $this->assertSame([self::SCHOOL, self::PERSON], [$entry[0]->organization_id, $entry[0]->target_id]);
        Mail::assertQueued(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('sicherheit@schule.example'));
    }

    public function test_failed_sign_ins_lock_the_password_and_are_reported(): void
    {
        for ($i = 1; $i < 10; $i++) {
            LoginThrottle::hit(self::LOGIN, '192.0.2.'.$i, self::PERSON);
        }
        $this->assertSame(0, LoginThrottle::blockedFor(self::LOGIN, '192.0.2.99'));
        LoginThrottle::hit(' '.strtoupper(self::LOGIN), '192.0.2.10', self::PERSON);

        $this->assertSame(900, LoginThrottle::blockedFor(self::LOGIN, '192.0.2.99'), 'von jeder Adresse');
        $this->assertSame(0, LoginThrottle::blockedFor('konto-zwei@schule.example', '192.0.2.99'));
        $locked = DB::table('security_events')->where('action', 'login.locked')->sole();
        $this->assertSame([self::PERSON, 'denied'], [$locked->target_id, $locked->result]);
        $this->assertSame('account', json_decode(self::alerts('sign_in_failures')[0]->details, true)['scope']);
        Mail::assertQueued(AlertMail::class, 1);
        Mail::assertQueued(SignInNoticeMail::class, fn (SignInNoticeMail $mail): bool => $mail->hasTo(self::LOGIN) && $mail->kind === 'locked');
        $this->assertStringNotContainsString('192.0.2', (string) json_encode(DB::table('security_events')->get()));
        $this->assertStringNotContainsString(self::LOGIN, (string) json_encode(DB::table('security_events')->get()));

        CarbonImmutable::setTestNow('2026-12-31T10:15:01Z');
        $this->assertSame(0, LoginThrottle::blockedFor(self::LOGIN, '192.0.2.99'), 'endet von selbst');
        LoginThrottle::hit(self::LOGIN, '192.0.2.50', self::PERSON);
        $this->assertSame(0, LoginThrottle::blockedFor(self::LOGIN, '192.0.2.99'), 'die Zählung beginnt neu');
    }

    public function test_unknown_input_is_locked_without_entry_and_emergency_accounts_never(): void
    {
        for ($i = 0; $i < 12; $i++) {
            LoginThrottle::hit('niemand@schule.example', '192.0.2.'.$i);
            LoginThrottle::hit('notfall-1-abcdefghij@notfall.invalid', '198.51.100.'.$i, self::PERSON);
        }
        $this->assertGreaterThan(0, LoginThrottle::blockedFor('niemand@schule.example', '192.0.2.99'));
        $this->assertSame(0, LoginThrottle::blockedFor('notfall-1-abcdefghij@notfall.invalid', '198.51.100.99'));
        $this->assertSame(0, DB::table('security_events')->where('action', 'login.locked')->count());
        Mail::assertNotQueued(SignInNoticeMail::class);
    }

    public function test_the_lock_works_without_reports_and_can_be_switched_off(): void
    {
        config(['eduksx.alerts.enabled' => false]);
        foreach (range(1, 10) as $i) {
            LoginThrottle::hit(self::LOGIN, '192.0.2.'.$i, self::PERSON);
        }
        $this->assertSame(900, LoginThrottle::blockedFor(self::LOGIN, null));
        Mail::assertNothingQueued();

        config(['eduksx.auth.lock.failures' => 0]);
        foreach (range(1, 20) as $i) {
            LoginThrottle::hit('konto-zwei@schule.example', '192.0.2.'.$i);
        }
        $this->assertSame(0, LoginThrottle::blockedFor('konto-zwei@schule.example', '203.0.113.1'));
    }

    public function test_attack_from_one_address_and_on_the_whole_module(): void
    {
        foreach (range(1, 100) as $i) {
            LoginThrottle::hit("konto-{$i}@schule.example", $i <= 30 ? '192.0.2.1' : '198.51.100.'.$i);
        }
        $scopes = array_map(fn (object $row): string => json_decode($row->details, true)['scope'], self::alerts('sign_in_failures'));
        $this->assertSame(['address', 'module'], $scopes);
        $this->assertNull(self::alerts('sign_in_failures')[0]->target_id);
    }

    public function test_counters_hold_no_plain_values_and_end_with_the_account(): void
    {
        LoginThrottle::hit(self::LOGIN, '192.0.2.1', self::PERSON);
        self::open(150);
        foreach (range(2, 10) as $i) {
            LoginThrottle::hit(self::LOGIN, '192.0.2.'.$i, self::PERSON);
        }
        $store = (string) json_encode((fn (): array => $this->storage)->call(Cache::getStore()));
        foreach ([self::LOGIN, '192.0.2.1"', self::PERSON, self::records(1)[0]] as $value) {
            $this->assertStringNotContainsString($value, $store);
        }

        SecurityLog::forget(self::PERSON);
        $this->assertSame(0, LoginThrottle::blockedFor(self::LOGIN, '192.0.2.99'));
        self::open(100, 151);
        $this->assertSame([], self::alerts('protected_records'), 'die 150 Datensätze von vorher zählen nicht mehr');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function mails(): array
    {
        return ['Konto' => ['sign_in_failures', 'account'], 'Adresse' => ['sign_in_failures', 'address'], 'Modul' => ['sign_in_failures', 'module'], 'erhöht' => ['protected_records', 'elevated'],
            'besonders' => ['protected_records', 'sensitive'], 'gleich' => ['denials', 'same'], 'verschieden' => ['denials', 'records'], 'Rechte' => ['elevated_rights', 'each']];
    }

    #[DataProvider('mails')]
    public function test_mail_names_pattern_module_and_threshold_only(string $pattern, string $scope): void
    {
        $mail = new AlertMail($pattern, $scope, 60, 20, '2026-12-31T10:00:00Z', self::SCHOOL);
        $text = $mail->render();
        $this->assertStringContainsString('Demomodul', $text);
        $this->assertStringContainsString('31.12.2026, 11:00 Uhr', $text);
        $this->assertSame($pattern !== 'elevated_rights', str_contains($text, '20 in 60 Minuten'));
        $this->assertStringNotContainsString(self::SCHOOL, $text);
        $this->assertDoesNotMatchRegularExpression('/@|https?:|\d+\.\d+\.\d+\.\d+/', $text);
    }

    public function test_without_contact_only_the_entry_remains_and_errors_never_stop_a_sign_in(): void
    {
        Alerts::schoolUsing(function (): never {
            throw new RuntimeException('Modul gestört');
        });
        self::open(200);
        $this->assertSame(0, json_decode(self::alerts('protected_records')[0]->details, true)['recipients']);
        Mail::assertNothingQueued();

        config(['app.key' => '']);
        self::open(200);
        $this->assertTrue(AccessAudit::write(['ability' => 'x.read', 'allowed' => true, 'actor' => 'person', 'subject' => self::PERSON]));
    }

    public function test_system_page_names_what_is_missing(): void
    {
        config(['eduksx.system.checks' => ['alerts'], 'eduksx.alerts.contacts' => null]);
        $hints = array_map(fn ($check): string => $check->hint, SystemChecks::run());
        $this->assertStringContainsString('EDUKSX_ALERT_CONTACTS', $hints[0]);
        $this->assertStringContainsString('auth_sign_in_marks', $hints[1]);
        config(['eduksx.alerts.enabled' => false]);
        $this->assertSame([], SystemChecks::run());
    }
}
