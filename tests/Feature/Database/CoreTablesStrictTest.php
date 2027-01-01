<?php

namespace EduKSX\Core\Tests\Feature\Database;

use EduKSX\Core\Database\StrictSchema;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Tabellen des Core auf SQLite als STRICT (DB-Standard A4; #666). */
final class CoreTablesStrictTest extends TestCase
{
    use RefreshDatabase;

    private const HOLDS = 'service_account_audit_holds';

    protected function defineDatabaseMigrations(): void
    {
        foreach (glob(__DIR__.'/../../../database/migrations/*', GLOB_ONLYDIR) ?: [] as $group) {
            $this->loadMigrationsFrom($group);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('STRICT gibt es nur auf SQLite.');
        }
    }

    private static function definition(string $table): string
    {
        return (string) DB::scalar("select sql from sqlite_master where type = 'table' and name = ?", [$table]);
    }

    public function test_every_core_migration_creates_strict_tables(): void
    {
        $tables = [];
        foreach (glob(__DIR__.'/../../../database/migrations/*/*.php') ?: [] as $file) {
            preg_match_all("/Schema::create\('([a-z_]+)'/", (string) file_get_contents($file), $found);
            array_push($tables, ...$found[1]);
        }
        $this->assertContains(self::HOLDS, $tables);
        foreach ($tables as $table) {
            $this->assertMatchesRegularExpression('/\)\s*strict\s*$/i', self::definition($table), $table);
        }
    }

    /** Bis 0.20.0 entstand die Tabelle ohne STRICT: Einträge, Indizes und der Fremdschlüssel bleiben. */
    public function test_existing_holds_survive(): void
    {
        $audit = DB::table('service_account_audit')->insertGetId(['event_id' => '0193a1b2-0000-7000-8000-000000000009', 'action' => 'test', 'created_at' => '2026-12-31 08:00:00']);
        $strict = self::definition(self::HOLDS);
        $indexes = fn (): array => DB::table('sqlite_master')->where('type', 'index')->where('tbl_name', self::HOLDS)->whereNotNull('sql')->orderBy('name')->pluck('sql')->all();
        $before = $indexes();
        DB::statement('drop table '.self::HOLDS);
        DB::statement((string) preg_replace('/\)\s*strict\s*$/i', ')', $strict));
        foreach ($before as $sql) {
            DB::statement((string) $sql);
        }
        $row = ['id' => '0193a1b2-0000-7000-8000-000000000001', 'organization_id' => '0193a1b2-0000-7000-8000-000000000002', 'security_hold_id' => '0193a1b2-0000-7000-8000-000000000003',
            'service_account_audit_id' => $audit, 'created_at' => '2026-12-31 08:00:00', 'updated_at' => '2026-12-31 08:00:00'];
        DB::table(self::HOLDS)->insert($row);

        $migration = require __DIR__.'/../../../database/migrations/service-accounts/2027_01_01_000700_make_service_account_audit_holds_strict.php';
        $this->assertInstanceOf(Migration::class, $migration);
        foreach ([1, 2] as $run) {   // ein zweiter Lauf ändert nichts
            $migration->up();   // @phpstan-ignore method.notFound
            $this->assertMatchesRegularExpression('/\)\s*strict\s*$/i', self::definition(self::HOLDS));
            $this->assertSame([$row], DB::table(self::HOLDS)->get()->map(fn (object $r): array => (array) $r)->all());
            $this->assertSame($before, $indexes());
        }
        $this->assertSame('service_account_audit', DB::select('select "table" from pragma_foreign_key_list(?)', [self::HOLDS])[0]->table);
    }

    public function test_table_with_references_is_refused(): void
    {
        DB::statement('create table eltern (id integer primary key)');
        DB::statement('create table kinder (id integer primary key, eltern_id integer references eltern(id))');
        try {
            StrictSchema::makeStrict('eltern');
            $this->fail('Ein Fremdschlüssel zeigt auf die Tabelle.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('kinder', $e->getMessage());
        }
        $this->assertTrue(Schema::hasTable('eltern'));
    }
}
