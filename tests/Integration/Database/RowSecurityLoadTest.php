<?php

namespace EduKSX\Core\Tests\Integration\Database;

use EduKSX\Core\Database\DatabaseRoles;
use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\Integration\IntegrationTestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Lasttest der Trennung in PostgreSQL (#619, offen aus #566): gleichzeitige Anfragen mit und ohne Richtlinie, lesend und mit
 * Eintrag im Sicherheitsprotokoll. Läuft nur mit `EDUKSX_TEST_LAST=1` und PostgreSQL, rund 40 Sekunden; Ergebnis und Ablauf in
 * docs/ANLEITUNG-MANDANTENTRENNUNG.md. Alle Daten erfunden.
 */
final class RowSecurityLoadTest extends IntegrationTestCase
{
    private const PREFIX = 'rlslast';

    private const ORGANIZATIONS = 50;

    private const ROWS = 400;   // je Organisation

    private const SECONDS = 2.5;

    /** So lange arbeitet eine Anfrage nach dem Eintrag weiter, ohne Datenbank. */
    private const REST_MS = 20;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('EDUKSX_TEST_LAST') !== '1' || DB::connection()->getDriverName() !== 'pgsql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Nur mit EDUKSX_TEST_LAST=1, PostgreSQL und pcntl.');
        }
        self::cleanUp();
        foreach (DatabaseRoles::statements(self::PREFIX, (string) DB::connection()->getDatabaseName(), self::PREFIX) as $statement) {
            DB::statement($statement);
        }
        foreach (['runtime', 'migrate', 'platform_migrate'] as $role) {
            DB::statement('alter role '.self::PREFIX.'_'.$role." password 'pruefwert'");
            $config = (array) config('database.connections.pgsql');
            unset($config['search_path']);
            config(["database.connections.{$role}" => ['username' => self::PREFIX.'_'.$role, 'password' => 'pruefwert'] + $config]);
        }
        config(['database.default' => 'migrate']);
        foreach (glob(__DIR__.'/../../../database/migrations/security/*.php') ?: [] as $migration) {
            (require $migration)->up();   // ohne Zurückrollen am Schluss: Das Schema fällt als Ganzes weg
        }
        foreach (['notes_open', 'notes_protected'] as $table) {
            Schema::create($table, function (Blueprint $t): void {
                $t->id();
                $t->uuid('organization_id')->index();
                $t->string('title');
            });
            DB::statement("insert into {$table} (organization_id, title) select ('0f1e2d3c-0000-4000-8000-' || lpad((n % ".self::ORGANIZATIONS.")::text, 12, '0'))::uuid, 'Eintrag ' || n from generate_series(1, ".(self::ORGANIZATIONS * self::ROWS).') n');
        }
        RowSecurity::protect('notes_protected');
        DB::statement('analyze');
        config(['database.default' => 'runtime']);
    }

    protected function tearDown(): void
    {
        if (in_array(config('database.default'), ['runtime', 'migrate'], true)) {
            foreach (['runtime', 'migrate', 'platform_migrate'] as $role) {
                DB::purge($role);
            }
            config(['database.default' => 'pgsql']);
            self::cleanUp();
        }
        parent::tearDown();
    }

    public function test_concurrent_requests_with_and_without_policies(): void
    {
        $lines = [];
        $failed = $foreign = 0;
        foreach ([[false, false], [true, false], [false, true], [true, true]] as [$policy, $logs]) {
            foreach ([1, 8, 16] as $clients) {
                [$times, $bad, $errors] = $this->measure($clients, $policy, $logs);
                sort($times);
                $lines[] = sprintf('%-8s %-10s %3d gleichzeitig: %7.0f/s, Median %6.1f ms, 95 %% unter %6.1f ms', $policy ? 'mit' : 'ohne', $logs ? 'Protokoll' : 'lesend', $clients,
                    count($times) / self::SECONDS, $times[intdiv(count($times), 2)] ?? 0, $times[(int) (count($times) * 0.95)] ?? 0);
                $failed += $errors;
                $foreign += $bad;
            }
        }
        fwrite(STDERR, "\nRichtlinie, Art, Anfragen\n".implode("\n", $lines)."\n");
        $this->assertSame([0, 0], [$foreign, $failed], 'Fremde Zeilen oder Fehler unter Last.');
        $this->assertNull(SecurityLog::verify()['broken_at'] ?? null, 'Die Kette des Protokolls ist unter Last gerissen.');
    }

    /** @return array{0: list<float>, 1: int, 2: int} Dauer je Anfrage in ms, Anfragen mit fremden oder fehlenden Zeilen, Fehler */
    private function measure(int $clients, bool $policy, bool $logs): array
    {
        DB::disconnect('runtime');   // kein Kind erbt eine Verbindung
        DB::disconnect('migrate');
        $file = tempnam(sys_get_temp_dir(), 'last');
        $children = [];
        for ($client = 0; $client < $clients; $client++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $this->client($client, $policy, $logs, $file);
                posix_kill(posix_getpid(), SIGKILL);   // ohne den Abschluss von PHPUnit
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $times = [];
        $bad = $errors = 0;
        foreach (array_filter(explode("\n", (string) file_get_contents($file))) as $line) {
            [$one, $foreign, $error] = json_decode($line, true);
            array_push($times, ...$one);
            $bad += $foreign;
            $errors += $error;
        }
        unlink($file);

        return [$times, $bad, $errors];
    }

    private function client(int $client, bool $policy, bool $logs, string $file): void
    {
        $times = [];
        $bad = $errors = 0;
        $end = microtime(true) + self::SECONDS;
        for ($n = $client; microtime(true) < $end; $n++) {
            $organization = sprintf('0f1e2d3c-0000-4000-8000-%012d', $n % self::ORGANIZATIONS);
            $request = function () use ($organization, $policy, $logs): int {
                $rows = DB::table($policy ? 'notes_protected' : 'notes_open')->when(! $policy, fn ($query) => $query->where('organization_id', $organization))->pluck('organization_id');
                if ($logs) {
                    SecurityLog::record('test.last', $organization, ['count' => $rows->count()]);
                    usleep(self::REST_MS * 1000);
                }

                return $rows->filter(fn ($id): bool => $id !== $organization)->count() + abs($rows->count() - self::ROWS);
            };
            $start = hrtime(true);
            try {
                $bad += $policy ? RowSecurity::run($organization, $request) : $request();
            } catch (Throwable) {
                $errors++;
            }
            $times[] = (hrtime(true) - $start) / 1e6;
        }
        file_put_contents($file, json_encode([$times, $bad, $errors])."\n", FILE_APPEND | LOCK_EX);
    }

    private static function cleanUp(): void
    {
        DB::statement('drop schema if exists '.self::PREFIX.' cascade');
        DB::statement('grant connect, temporary on database '.DB::connection()->getDatabaseName().' to public');
        foreach (array_keys(DatabaseRoles::ROLES) as $suffix) {
            $role = self::PREFIX.'_'.$suffix;
            if (DB::table('pg_roles')->where('rolname', $role)->exists()) {
                DB::statement('drop owned by '.$role);
                DB::statement('drop role '.$role);
            }
        }
    }
}
