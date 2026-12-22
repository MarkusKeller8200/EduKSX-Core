<?php

namespace EduKSX\Core\Tests\Feature\Access;

use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AllowedRepeats;
use EduKSX\Core\Events\IdentAccountEvents;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityLogReader;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Erlaubte Zugriffe mit fachlichen Plattformrechten zusammenfassen (Core #379, E105). Ohne RefreshDatabase: Der Test
 * liefe sonst in einer Transaktion, und dort öffnet kein Zeitfenster. Nur erfundene Referenzen.
 */
final class AllowedRepeatsTest extends TestCase
{
    private const PERSON = '0193a1b2-0000-7000-8000-00000000b017';

    private const START = '2026-12-18 02:00:00';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse(self::START, 'UTC'));
        AccessAudit::toSecurityLog();
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $override */
    private function allowed(array $override = []): bool
    {
        return AccessAudit::write([...[
            'ability' => 'terms.update', 'allowed' => true, 'reason' => 'allowed', 'assignments' => ['a-1'], 'actor' => 'person',
            'subject' => self::PERSON, 'organization_id' => null, 'configuration_version' => '3', 'context' => 'platform', 'combine' => true,
        ], ...$override]);
    }

    /** @return list<array<string, mixed>> Angaben der Einträge */
    private function entries(string $action = 'access.decision.allowed'): array
    {
        return array_map(fn (mixed $d): array => (array) json_decode((string) $d, true), DB::table('security_events')->where('action', $action)->orderBy('id')->pluck('details')->all());
    }

    private function minutes(int $minutes): void
    {
        $this->travelTo(Carbon::parse(self::START, 'UTC')->addMinutes($minutes));
    }

    public function test_repeated_access_is_one_entry_per_window_with_a_summary(): void
    {
        $this->assertTrue($this->allowed());
        $this->minutes(10);
        $this->assertTrue($this->allowed());
        $this->minutes(59);
        $this->assertTrue($this->allowed());
        $this->assertCount(1, $this->entries());

        $this->minutes(60);
        $this->assertTrue($this->allowed());
        $entries = $this->entries();
        $this->assertCount(3, $entries, 'erster Zugriff, Zusammenfassung, erster Zugriff des neuen Fensters');
        $this->assertSame(2, $entries[1]['repeated']);
        $this->assertSame('2026-12-18T02:00:00Z', $entries[1]['window_from']);
        $this->assertSame('2026-12-18T02:59:00Z', $entries[1]['last_at']);
        $this->assertSame('terms.update', $entries[1]['ability']);
        $this->assertArrayNotHasKey('repeated', $entries[2]);
        $this->assertSame(['ok'], DB::table('security_events')->distinct()->pluck('result')->all());
        $this->assertSame([self::PERSON], DB::table('security_events')->distinct()->pluck('actor_id')->all());
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    public function test_other_account_right_assignment_or_configuration_is_a_new_entry(): void
    {
        $this->allowed();
        foreach ([['subject' => '0193a1b2-0000-7000-8000-00000000b018'], ['ability' => 'proposals.review'], ['assignments' => ['a-2']], ['configuration_version' => '4'], ['subject' => 'lokal-17']] as $i => $other) {
            $this->allowed($other);
            $this->allowed($other);
            $this->assertCount($i + 2, $this->entries());
        }
    }

    public function test_without_the_mark_or_with_window_zero_every_access_is_written(): void
    {
        $this->allowed(['combine' => false]);
        $this->allowed(['combine' => false]);
        $this->assertCount(2, $this->entries());
        config(['eduksx.security_log.allowed_window_minutes' => 0]);
        $this->allowed();
        $this->allowed();
        $this->assertCount(4, $this->entries());
    }

    public function test_window_is_clamped(): void
    {
        foreach ([[1441, 1440], [1440, 1440], [1, 1], [0, 0], [-1, 0], ['30', 60], [null, 60]] as [$configured, $expected]) {
            config(['eduksx.security_log.allowed_window_minutes' => $configured]);
            $this->assertSame($expected, AllowedRepeats::window());
        }
    }

    public function test_denials_keep_their_own_window(): void
    {
        $this->allowed();
        $this->allowed(['allowed' => false, 'reason' => 'step_up']);
        $this->allowed(['allowed' => false, 'reason' => 'step_up']);
        $this->allowed();
        $this->assertCount(1, $this->entries());
        $this->assertCount(1, $this->entries('access.decision.denied'));
    }

    public function test_flush_closes_finished_windows_only(): void
    {
        $this->allowed();
        $this->allowed();
        $this->allowed(['ability' => 'proposals.review']);
        $this->assertSame(0, AllowedRepeats::flush());
        $this->minutes(60);
        $this->assertSame(1, AllowedRepeats::flush(), 'nur das Fenster mit Wiederholung hinterlässt einen Eintrag');
        $this->assertCount(3, $this->entries());
        $this->assertSame(0, AllowedRepeats::flush());
        $this->assertSame([], Cache::get('eduksx.access.allowed.open'));
    }

    public function test_daily_command_closes_the_windows(): void
    {
        $this->allowed();
        $this->allowed();
        $this->minutes(61);
        $this->artisan('eduksx:sicherheitsprotokoll')->assertSuccessful();
        $this->assertSame(1, $this->entries()[1]['repeated']);
    }

    /** E68: Was zurückgerollt werden kann, öffnet kein Fenster. */
    public function test_entry_in_a_rolled_back_transaction_opens_no_window(): void
    {
        try {
            DB::transaction(function (): void {
                $this->allowed();
                $this->allowed();
                $this->assertCount(2, $this->entries());
                throw new RuntimeException('zurückgerollt');
            });
        } catch (RuntimeException) {
        }
        $this->assertCount(0, $this->entries());
        $this->allowed();
        $this->assertCount(1, $this->entries());
    }

    /** Ein abgelaufenes Fenster wird in einer Transaktion nicht abgeschlossen: Die Anzahl bliebe sonst auf der Strecke. */
    public function test_expired_window_survives_a_rolled_back_transaction(): void
    {
        $this->allowed();
        $this->allowed();
        $this->minutes(60);
        try {
            DB::transaction(function (): void {
                $this->allowed();
                throw new RuntimeException('zurückgerollt');
            });
        } catch (RuntimeException) {
        }
        $this->allowed();
        $this->assertSame([null, 1, null], array_map(fn (array $e): mixed => $e['repeated'] ?? null, $this->entries()));
    }

    /** E68: Ohne Protokoll wird auch im laufenden Fenster verweigert, und ein gescheiterter Eintrag öffnet keines. */
    public function test_missing_log_refuses_access_inside_the_window_too(): void
    {
        $this->allowed();
        Schema::rename('security_events', 'security_events_weg');
        $this->assertFalse($this->allowed());
        $this->assertFalse($this->allowed(['ability' => 'proposals.review']));
        Schema::rename('security_events_weg', 'security_events');
        $this->allowed(['ability' => 'proposals.review']);
        $this->assertCount(2, $this->entries());
    }

    public function test_failed_summary_keeps_the_counter_and_refuses_access(): void
    {
        $this->allowed();
        $this->allowed();
        $this->minutes(60);
        Schema::table('security_events', fn (Blueprint $table) => $table->renameColumn('request_id', 'request_id_weg'));
        $this->assertFalse($this->allowed());
        Schema::table('security_events', fn (Blueprint $table) => $table->renameColumn('request_id_weg', 'request_id'));
        $this->assertTrue($this->allowed());
        $this->assertSame([null, 1, null], array_map(fn (array $e): mixed => $e['repeated'] ?? null, $this->entries()));
    }

    public function test_access_that_cannot_be_counted_is_written(): void
    {
        $this->allowed();
        Cache::shouldReceive('getStore')->andThrow(new RuntimeException('Cache weg'));
        $this->assertTrue($this->allowed());
        $this->assertCount(2, $this->entries());
    }

    public function test_full_index_writes_every_access(): void
    {
        Cache::put('eduksx.access.allowed.open', array_fill_keys(array_map(fn (int $i): string => "k{$i}", range(1, 5000)), true), 600);
        $this->allowed();
        $this->allowed();
        $this->assertCount(2, $this->entries());
    }

    /** Ein vergessenes Konto erscheint nicht über einen offenen Zähler wieder im Protokoll. */
    public function test_forgotten_account_leaves_no_counter(): void
    {
        $this->allowed();
        $this->allowed();
        SecurityLog::forget(self::PERSON);
        $this->minutes(61);
        $this->assertSame(0, AllowedRepeats::flush());
        $this->assertSame(0, DB::table('security_events')->where('actor_id', self::PERSON)->count());
    }

    /** Zählt eine gleichzeitige Anfrage den Zähler zurück, bleibt die vergessene Kennung trotzdem draussen. */
    public function test_counter_written_back_after_forgetting_is_not_closed(): void
    {
        $this->allowed();
        $this->allowed();
        $index = Cache::get('eduksx.access.allowed.open');
        $key = (string) array_key_first($index);
        $state = Cache::get($key);
        SecurityLog::forget(self::PERSON);
        Cache::put('eduksx.access.allowed.open', $index, 600);
        Cache::put($key, [...$state, 'from' => $state['from'] - 3600], 600);
        $this->assertSame(0, AllowedRepeats::flush());
        $this->assertSame(0, DB::table('security_events')->where('actor_id', self::PERSON)->count());
    }

    public function test_forgotten_subject_of_ident_leaves_no_counter_of_either_kind(): void
    {
        $subject = 'Kennung-17';
        $this->allowed(['subject' => $subject]);
        $this->allowed(['subject' => $subject]);
        $this->allowed(['subject' => $subject, 'allowed' => false, 'reason' => 'step_up']);
        $this->allowed(['subject' => $subject, 'allowed' => false, 'reason' => 'step_up']);
        $this->allowed(['subject' => 'kennung-17']);
        $this->allowed(['subject' => 'kennung-17']);
        IdentAccountEvents::forgetSubject($subject);
        $this->minutes(61);
        $this->assertSame(0, AccessAudit::flushDenied());
        $this->assertSame(1, AllowedRepeats::flush(), 'andere Schreibweise ist ein anderes Konto');
        $this->assertStringNotContainsString('"Kennung-17"', DB::table('security_events')->pluck('details')->implode('|'));
    }

    /** IDG § 20: Die Auskunft kennzeichnet eine Zusammenfassung, statt einen Zugriff zur Abschlusszeit zu zeigen. */
    public function test_disclosure_names_repetitions(): void
    {
        $this->allowed();
        $this->minutes(5);
        $this->allowed();
        $this->minutes(300);
        AllowedRepeats::flush();
        $entries = SecurityLogReader::platformSubject(self::PERSON)['entries'];
        $this->assertSame(['repeated' => 1, 'window_from' => '2026-12-18T02:00:00Z', 'last_at' => '2026-12-18T02:05:00Z'], array_slice($entries[0], 4));
        $this->assertArrayNotHasKey('repeated', $entries[1]);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string, 2: string, 3: bool}> */
    public static function rights(): iterable
    {
        yield 'fachlich' => [[], 'terms.update', 'person', true];
        yield 'Servicekonto' => [[], 'terms.update', 'service', false];
        yield 'Organisation' => [['context' => 'organization'], 'terms.update', 'person', false];
        yield 'Rechteverwaltung' => [['category' => 'access'], 'terms.update', 'person', false];
        yield 'Technik' => [['category' => 'technical'], 'terms.update', 'person', false];
        yield 'Kontrolle' => [['category' => 'governance'], 'terms.update', 'person', false];
        yield 'System' => [['protection' => 'system'], 'terms.update', 'person', false];
        yield 'besonders schützenswert' => [['sensitive' => true], 'terms.update', 'person', false];
        yield 'erhöhter Schutz' => [['elevated' => true], 'terms.update', 'person', false];
        yield 'mit Freigabe' => [['approval' => true], 'terms.update', 'person', false];
        yield 'Export' => [[], 'terms.export_all', 'person', false];
        yield 'Datensicherung' => [[], 'backups.create', 'person', false];
        yield 'unlesbar' => [['sensitive' => 'nein'], 'terms.update', 'person', false];
    }

    /** @param  array<string, mixed>  $override */
    #[DataProvider('rights')]
    public function test_only_functional_platform_rights_of_persons_are_combined(array $override, string $ability, string $actor, bool $expected): void
    {
        $manifest = ['schema' => 2, 'mode' => 'hybrid', 'abilities' => [$ability => [...[
            'context' => 'platform', 'category' => 'functional', 'protection' => 'privileged', 'sensitive' => false, 'approval' => false,
        ], ...$override]]];
        $this->assertSame($expected, AllowedRepeats::combinable($manifest, $ability, $actor));
        $this->assertFalse(AllowedRepeats::combinable($manifest, 'unknown.right', $actor));
        $this->assertFalse(AllowedRepeats::combinable([], $ability, $actor));
    }
}
