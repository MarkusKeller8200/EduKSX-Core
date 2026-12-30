<?php

namespace EduKSX\Core\Tests\Feature\Security;

use EduKSX\Core\Security\AcrossOrganizations;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

/** Abfragen über alle Organisationen: eigener, protokollierter Weg (DB-Standard B1 Regel 2, #566). */
final class AcrossOrganizationsTest extends TestCase
{
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    public function test_logged_before_the_query(): void
    {
        $seen = AcrossOrganizations::run('GS-2026-17', 'terms_count', fn (Connection $db): int => $db->table(SecurityLog::table())->where('action', 'access.across_organizations')->count());
        $this->assertSame(1, $seen);
        $row = (array) DB::table(SecurityLog::table())->where('action', 'access.across_organizations')->first();
        $this->assertSame(['ok', 'GS-2026-17', 'console'], [$row['result'], $row['reason'], $row['actor_type']]);
        $this->assertStringContainsString('terms_count', (string) $row['details']);
    }

    public function test_refused(): void
    {
        $never = fn () => $this->fail('Abfrage ohne Voraussetzung.');
        foreach ([['', 'terms_count'], ['a@schule.example', 'terms_count'], ['GS-1', 'Alle Personen']] as [$reference, $purpose]) {
            try {
                AcrossOrganizations::run($reference, $purpose, $never);
                $this->fail('Angaben ungültig.');
            } catch (InvalidArgumentException) {
                $this->assertSame(0, DB::table(SecurityLog::table())->where('action', 'access.across_organizations')->count());
            }
        }
        config(['eduksx.security_log.table' => 'gibt_es_nicht']);
        $this->expectException(RuntimeException::class);
        AcrossOrganizations::run('GS-1', 'terms_count', $never);
    }

    public function test_access_without_bypass_is_denied(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Nur mit PostgreSQL.');
        }
        DB::statement('drop role if exists core_across_test');
        DB::statement("create role core_across_test login password 'pruefwert'");
        config(['database.connections.einfach' => ['username' => 'core_across_test', 'password' => 'pruefwert'] + (array) config('database.connections.pgsql'), 'eduksx.database.platform_connection' => 'einfach']);
        try {
            AcrossOrganizations::run('GS-1', 'terms_count', fn () => $this->fail('Zugang ohne BYPASSRLS.'));
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('EDUKSX_PLATFORM_CONNECTION', $e->getMessage());
        } finally {
            DB::purge('einfach');
            DB::statement('drop role core_across_test');
        }
        $this->assertSame('denied', DB::table(SecurityLog::table())->where('action', 'access.across_organizations')->value('result'));
        $this->assertTrue(Schema::hasTable(SecurityLog::table()));
    }
}
