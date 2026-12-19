<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\Carbon;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Zusammenfassung gleicher Ablehnungen: Fenster, Schlüssel, Grenzen, Kontolöschung (Core #377, Mutationstests). Nur erfundene Referenzen. */
final class AccessAuditDeniedTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000a002';

    private const PERSON = '0193a1b2-0000-7000-8000-00000000b017';

    private const OTHER_PERSON = '0193a1b2-0000-7000-8000-00000000b018';

    private const INDEX = 'eduksx.access.denied.open';

    private int $writes = 0;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('eduksx.security_log.denied_window_minutes', 1);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-18 02:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        parent::tearDown();
    }

    private function base(): Carbon
    {
        return Carbon::parse('2026-12-18 02:00:00', 'UTC');
    }

    /**
     * @param  array{0: string, 1: string|null}  $actor
     * @param  array<string, mixed>  $details
     */
    private function denied(array $actor = ['user', self::PERSON], array $details = ['ability' => 'pupils.read', 'reason' => 'no_path'], ?string $organization = self::ORG, string $action = 'access.page.denied'): void
    {
        AccessAudit::deniedOnce($action, $organization, $actor, $details, function (): void {
            $this->writes++;
        });
    }

    /** @return list<string> */
    private function openKeys(): array
    {
        $open = Cache::get(self::INDEX, []);

        return array_map(strval(...), array_keys(is_array($open) ? $open : []));
    }

    public function test_window_is_clamped_to_zero_and_a_day(): void
    {
        foreach ([5000 => 1440, 1441 => 1440, 1440 => 1440, 1439 => 1439, 61 => 61, 60 => 60, 59 => 59, 1 => 1, 0 => 0, -1 => 0, -5 => 0] as $configured => $expected) {
            config(['eduksx.security_log.denied_window_minutes' => $configured]);
            $this->assertSame($expected, AccessAudit::deniedWindow(), "konfiguriert {$configured}");
        }
        foreach (['30', 1.5, 'abc', null, true] as $notAnInteger) {
            config(['eduksx.security_log.denied_window_minutes' => $notAnInteger]);
            $this->assertSame(60, AccessAudit::deniedWindow());
        }
    }

    public function test_same_denial_is_written_once_per_window_and_the_window_ends_exactly_on_time(): void
    {
        $this->denied();
        $this->assertSame(1, $this->writes);

        $this->travelTo($this->base()->addSeconds(59));
        $this->denied();
        $this->assertSame(1, $this->writes, 'noch im Fenster: nur gezählt');

        $this->travelTo($this->base()->addSeconds(60));
        $this->denied();
        $this->assertSame(2, $this->writes, 'ab der vollen Minute beginnt ein neues Fenster');

        $summary = DB::table('security_events')->where('action', 'access.page.denied')->sole();
        $details = json_decode((string) $summary->details, true);
        $this->assertSame(1, $details['repeated']);
        $this->assertSame('2026-12-18T02:00:00Z', $details['window_from']);
        $this->assertSame('no_path', $details['reason']);
        $this->assertSame('pupils.read', $details['ability']);
        $this->assertSame('denied', $summary->result);
        $this->assertSame(self::ORG, $summary->organization_id);
        $this->assertSame(self::PERSON, $summary->actor_id);
        $this->assertSame('user', $summary->actor_type);
    }

    public function test_every_repetition_is_counted(): void
    {
        foreach (range(1, 4) as $i) {
            $this->denied();
        }
        $this->assertSame(1, $this->writes);

        $this->travelTo($this->base()->addSeconds(61));
        $this->denied();

        $details = json_decode((string) DB::table('security_events')->where('action', 'access.page.denied')->sole()->details, true);
        $this->assertSame(3, $details['repeated']);
    }

    public function test_window_without_repetitions_leaves_no_summary(): void
    {
        $this->denied();
        $this->travelTo($this->base()->addSeconds(61));
        $this->denied();

        $this->assertSame(2, $this->writes);
        $this->assertSame(0, DB::table('security_events')->where('action', 'access.page.denied')->count());
    }

    public function test_key_depends_on_action_organisation_actor_and_the_named_details_only(): void
    {
        $this->denied();
        $this->denied(details: ['reason' => 'no_path', 'ability' => 'pupils.read']);
        $this->denied(details: ['ability' => 'pupils.read', 'reason' => 'no_path', 'records' => ['r-1']]);
        $this->denied(details: ['ability' => 'pupils.read', 'reason' => 'no_path', 'records' => ['r-2']]);
        $this->assertSame(1, $this->writes, 'Reihenfolge und fremde Angaben ändern den Schlüssel nicht');

        $this->denied(action: 'access.page.refused');
        $this->denied(organization: self::OTHER);
        $this->denied(actor: ['user', self::OTHER_PERSON]);
        $this->denied(actor: ['service', self::PERSON]);
        $this->denied(details: ['ability' => 'pupils.write', 'reason' => 'no_path']);
        $this->denied(details: ['ability' => 'pupils.read', 'reason' => 'other']);
        $this->denied(details: ['ability' => 'pupils.read', 'reason' => 'no_path', 'context' => 'platform']);
        $this->assertSame(8, $this->writes, 'jede Abweichung ist eine eigene Ablehnung');

        $this->assertCount(8, $this->openKeys());
        foreach ($this->openKeys() as $key) {
            $this->assertMatchesRegularExpression('/^eduksx\.access\.denied\.[0-9a-f]{64}$/', $key);
        }
    }

    public function test_without_a_window_every_denial_is_written_and_nothing_is_counted(): void
    {
        config(['eduksx.security_log.denied_window_minutes' => 0]);

        $this->denied();
        $this->denied();

        $this->assertSame(2, $this->writes);
        $this->assertSame([], $this->openKeys());
    }

    public function test_flush_closes_only_finished_windows_and_clears_the_index(): void
    {
        $this->denied();
        $this->denied();
        $this->assertCount(1, $this->openKeys());

        $this->travelTo($this->base()->addSeconds(59));
        $this->assertSame(0, AccessAudit::flushDenied(), 'das Fenster läuft noch');
        $this->assertCount(1, $this->openKeys());

        $this->travelTo($this->base()->addSeconds(60));
        $this->assertSame(1, AccessAudit::flushDenied(), 'genau am Ende des Fensters');
        $this->assertSame([], $this->openKeys());
        $this->assertSame(0, AccessAudit::flushDenied());

        $details = json_decode((string) DB::table('security_events')->where('action', 'access.page.denied')->sole()->details, true);
        $this->assertSame(1, $details['repeated']);
    }

    public function test_flush_without_repetitions_writes_nothing_but_clears_the_index(): void
    {
        $this->denied();
        $this->travelTo($this->base()->addMinutes(2));

        $this->assertSame(0, AccessAudit::flushDenied());
        $this->assertSame([], $this->openKeys());
    }

    public function test_dropping_an_account_ignores_case_and_looks_at_actor_and_details(): void
    {
        $this->denied();
        $this->denied(['guest', null], ['ability' => 'pupils.read', 'reason' => 'no_path', 'session' => 'Sess-ABC']);
        $this->denied(['unknown', null], ['ability' => 'pupils.read', 'reason' => 'no_path', 'by' => 'Lokal-17']);
        $this->denied(['user', self::OTHER_PERSON]);
        $this->assertCount(4, $this->openKeys());

        $this->assertSame(0, AccessAudit::dropDenied(''), 'ohne Kennung nichts');
        $this->assertSame(0, AccessAudit::dropDenied('unbekannt'));
        $this->assertSame(1, AccessAudit::dropDenied(strtoupper(self::PERSON)));
        $this->assertSame(1, AccessAudit::dropDenied('sess-abc'));
        $this->assertSame(1, AccessAudit::dropDenied('LOKAL-17'));
        $this->assertCount(1, $this->openKeys(), 'nur das andere Konto bleibt');

        $this->travelTo($this->base()->addMinutes(2));
        $this->assertSame(0, AccessAudit::flushDenied());
    }

    public function test_at_the_maximum_of_open_counters_every_denial_is_written_alone(): void
    {
        $open = [];
        foreach (range(1, 5000) as $i) {
            $open['eduksx.access.denied.'.str_pad((string) $i, 64, '0', STR_PAD_LEFT)] = true;
        }
        Cache::put(self::INDEX, $open, 3600);

        $this->denied();
        $this->denied();

        $this->assertSame(2, $this->writes, 'bei 5000 offenen Zählern keine Zusammenfassung mehr');
        $this->assertCount(5000, $this->openKeys());
    }

    public function test_just_below_the_maximum_a_counter_is_still_opened(): void
    {
        $open = [];
        foreach (range(1, 4999) as $i) {
            $open['eduksx.access.denied.'.str_pad((string) $i, 64, '0', STR_PAD_LEFT)] = true;
        }
        Cache::put(self::INDEX, $open, 3600);

        $this->denied();
        $this->denied();

        $this->assertSame(1, $this->writes);
        $this->assertCount(5000, $this->openKeys());
    }

    public function test_failing_write_leaves_no_window_behind(): void
    {
        try {
            AccessAudit::deniedOnce('access.page.denied', self::ORG, ['user', self::PERSON], ['reason' => 'x'], function (): void {
                throw new \RuntimeException('Protokoll nicht bereit');
            });
            $this->fail('nicht weitergegeben');
        } catch (\RuntimeException $e) {
            $this->assertSame('Protokoll nicht bereit', $e->getMessage());
        }

        $this->denied(details: ['reason' => 'x']);
        $this->assertSame(1, $this->writes, 'die nächste Ablehnung wird wieder geschrieben');
    }
}
