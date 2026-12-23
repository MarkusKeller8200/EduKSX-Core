<?php

namespace EduKSX\Core\Tests\Feature\Data;

use EduKSX\Core\Data\CoreDescriptions;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

/** Jede Spalte aus den Migrationen des Core ist eingestuft und beschrieben (DB-Standard A7, A8; #475). */
final class CoreColumnsTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations(): void
    {
        foreach (glob(__DIR__.'/../../../database/migrations/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $this->loadMigrationsFrom($directory);
        }
    }

    public function test_every_migrated_column_is_classified_and_described(): void
    {
        $tables = array_values(array_intersect(array_map(strval(...), array_column(Schema::getTables(), 'name')), array_keys(DataClasses::CORE)));
        $this->assertGreaterThan(30, count($tables));
        $unclassified = [];
        foreach ($tables as $table) {
            foreach (array_diff(Schema::getColumnListing($table), array_keys(DataClasses::CORE[$table])) as $column) {
                $unclassified[] = "{$table}.{$column}";
            }
        }
        $this->assertSame([], $unclassified, 'Spalte ohne Einstufung in DataClasses');
        $foreign = ['migrations', 'users', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sqlite_sequence'];
        $this->assertSame([], array_values(array_diff(array_column(Schema::getTables(), 'name'), $tables, $foreign)), 'Tabelle ohne Einstufung');
        $this->assertSame([], array_values(array_diff($tables, array_keys(CoreDescriptions::TABLES))), 'Tabelle ohne Beschreibung');
    }
}
