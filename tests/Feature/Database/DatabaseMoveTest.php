<?php

namespace EduKSX\Core\Tests\Feature\Database;

use EduKSX\Core\Database\DatabaseMove;
use EduKSX\Core\Database\MoveAborted;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Umzug von SQLite nach PostgreSQL (#596). Ohne RefreshDatabase: Der Umzug prüft selbst, ob eine Transaktion zurückläuft. Mit SQLite als
 * Ziel läuft nur das Kopieren; den Befehl mit Rechten, Zählern und binären Werten prüft PostgreSQL. Alle Daten erfunden.
 */
final class DatabaseMoveTest extends TestCase
{
    private string $file;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->file = sys_get_temp_dir().'/umzug-'.bin2hex(random_bytes(4)).'.sqlite';
        touch($this->file);
        $app['config']->set('database.connections.alt', ['driver' => 'sqlite', 'database' => $this->file, 'prefix' => '', 'foreign_key_constraints' => true]);
        $app['config']->set('session.driver', 'array');
        $app['config']->set('eduksx.commands.contact', 'betrieb@schule.example');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropAllTables();
        foreach (['alt', null] as $connection) {
            foreach (['security', 'settings', 'history'] as $folder) {
                Artisan::call('migrate', ['--path' => dirname(__DIR__, 3).'/database/migrations/'.$folder, '--realpath' => true, '--force' => true] + ($connection !== null ? ['--database' => $connection] : []));
            }
            Schema::connection($connection)->create('users', function (Blueprint $t): void {
                $t->id();
                $t->string('name');
                $t->boolean('active');
                $t->unsignedBigInteger('parent_id')->nullable();
                $t->binary('photo')->nullable();
                $t->rememberToken();
                $t->timestamp('created_at')->nullable();
                $t->foreign('parent_id')->references('id')->on('users');
            });
            Schema::connection($connection)->create('cache', function (Blueprint $t): void {
                $t->string('key')->primary();
            });
        }
        $old = DB::connection('alt');
        foreach (range(1, 60) as $n) {   // mehr als ein Stapel; die erste Zeile verweist auf eine spätere
            $old->table('users')->insert(['id' => $n, 'name' => 'Lea Muster '.$n, 'active' => $n % 2 === 0, 'parent_id' => null, 'photo' => $n === 1 ? "\x00\xff'\\" : null, 'created_at' => '2026-12-01 08:00:00']);
        }
        $old->table('users')->where('id', 1)->update(['parent_id' => 60, 'remember_token' => 'merk-dir']);
        $old->table('settings')->insert(['key' => 'mcp.enabled', 'value' => 'true', 'updated_at' => '2026-12-01 08:00:00']);
        $old->table('cache')->insert(['key' => 'flüchtig']);
        DB::table('cache')->insert(['key' => 'ziel']);
    }

    protected function tearDown(): void
    {
        DB::purge('alt');
        DB::purge('eduksx_move_source');
        @unlink($this->file);
        Schema::dropAllTables();
        parent::tearDown();
    }

    private function move(): DatabaseMove
    {
        return new DatabaseMove(DatabaseMove::source($this->file), DB::connection());
    }

    public function test_all_counts_match_and_the_source_stays(): void
    {
        $before = hash_file('sha256', $this->file);
        $expected = ['settings' => 1, 'users' => 60];
        $this->assertSame($expected, array_filter($this->move()->check()));
        $this->assertSame(0, DB::table('users')->count(), 'Die Prüfung schreibt nichts.');

        $counts = $this->move()->run();

        $this->assertSame($expected, array_filter($counts));
        foreach ($counts as $table => $rows) {
            $this->assertSame($rows, DB::table($table)->count(), $table);
        }
        $this->assertArrayNotHasKey('migrations', $counts);
        $this->assertSame(0, DB::table('cache')->count(), 'Flüchtiges ist weg.');
        $this->assertSame(60, (int) DB::table('users')->where('id', 1)->value('parent_id'));
        $this->assertSame([false, true], array_map(fn ($value): bool => (bool) $value, DB::table('users')->orderBy('id')->limit(2)->pluck('active')->all()));
        $photo = DB::table('users')->where('id', 1)->value('photo');
        $this->assertSame("\x00\xff'\\", is_resource($photo) ? stream_get_contents($photo) : $photo);
        $this->assertSame(61, (int) DB::table('users')->insertGetId(['name' => 'Neu', 'active' => true]), 'Der Zähler geht weiter.');
        $this->assertSame($before, hash_file('sha256', $this->file));
        try {
            DatabaseMove::source($this->file)->table('users')->delete();
            $this->fail('Die Quelle lässt sich ändern.');
        } catch (\Throwable) {
            $this->assertSame(60, DB::connection('alt')->table('users')->count());
        }
    }

    public function test_a_failed_move_leaves_the_target_unchanged(): void
    {
        DB::table('users')->insert(['id' => 7, 'name' => 'Im Ziel', 'active' => true]);
        Schema::create('zz_extra', fn (Blueprint $t) => $t->string('note')->unique());
        Schema::connection('alt')->create('zz_extra', fn (Blueprint $t) => $t->string('note')->nullable());
        DB::connection('alt')->table('zz_extra')->insert([['note' => 'Lea Muster'], ['note' => 'Lea Muster']]);

        try {
            $this->move()->run();
            $this->fail('Der Umzug scheitert nicht.');
        } catch (MoveAborted $e) {
            $this->assertStringContainsString('«zz_extra»', $e->getMessage());
            $this->assertStringContainsString('SQLSTATE 23', $e->getMessage());
            $this->assertStringNotContainsString('Lea', $e->getMessage());
        }
        $this->assertSame(['Im Ziel'], DB::table('users')->pluck('name')->all());
        $this->assertSame(1, DB::table('cache')->count());
    }

    /** Wer während des Umzugs noch in die bisherige Instanz schreibt, verlöre seine Daten still. */
    public function test_a_write_to_the_source_during_the_move_stops_it(): void
    {
        $source = DatabaseMove::source($this->file);
        $source->statement('PRAGMA data_version');
        $done = false;
        DB::connection()->listen(function ($query) use (&$done): void {
            if (! $done && str_contains($query->sql, 'settings')) {
                $done = true;
                DB::connection('alt')->table('users')->insert(['id' => 61, 'name' => 'Spät', 'active' => true]);
            }
        });
        DB::connection('alt')->statement('PRAGMA journal_mode = WAL');
        try {
            (new DatabaseMove($source, DB::connection()))->run();
            $this->fail('Der Umzug merkt es nicht.');
        } catch (MoveAborted $e) {
            $this->assertStringContainsString('geschrieben', $e->getMessage());
        }
        $this->assertSame(0, DB::table('users')->count());
    }

    public function test_stops_when_source_and_target_differ(): void
    {
        $fails = function (string $part): void {
            try {
                $this->move()->check();
                $this->fail('läuft trotz Unterschied: '.$part);
            } catch (MoveAborted $e) {
                $this->assertStringContainsString($part, $e->getMessage());
            }
        };
        $last = DB::table('migrations')->orderByDesc('migration')->first();
        DB::table('migrations')->where('id', $last->id)->delete();
        $fails('Stand der Migrationen');
        DB::table('migrations')->insert((array) $last);

        Schema::connection('alt')->table('users', fn (Blueprint $t) => $t->string('extra')->nullable());
        $fails('Spalten fehlen im Ziel (extra)');
        Schema::connection('alt')->create('nur_alt', fn (Blueprint $t) => $t->string('x'));
        $fails('«nur_alt» fehlt');
        Schema::connection('alt')->drop('migrations');
        $fails('Stand der Migrationen');
    }

    public function test_command_refuses_without_source_or_postgres(): void
    {
        $this->artisan('eduksx:datenbank-umziehen', ['quelle' => '/gibt/es/nicht.sqlite'])->expectsOutputToContain('nicht gefunden')->assertFailed();
        $this->artisan('eduksx:datenbank-umziehen', ['quelle' => $this->file, '--verbindung' => 'alt'])->expectsOutputToContain('nicht PostgreSQL')->assertFailed();
        $this->artisan('eduksx:datenbank-umziehen', ['quelle' => $this->file, '--verbindung' => 'gibtesnicht'])->expectsOutputToContain('nicht PostgreSQL')->assertFailed();
    }

    public function test_command_on_postgres(): void
    {
        $this->needsPostgres();
        $arguments = ['quelle' => $this->file, '--auftrag' => 'G-2027-1'];
        $this->artisan('eduksx:datenbank-umziehen', ['quelle' => $this->file, '--probelauf' => true])->expectsOutputToContain('Probelauf: 61 Zeilen')->doesntExpectOutputToContain('Lea')->assertSuccessful();
        $this->artisan('eduksx:datenbank-umziehen', ['quelle' => $this->file])->expectsOutputToContain('--auftrag')->assertFailed();
        $this->assertSame(0, DB::table('users')->count());

        $this->artisan('eduksx:datenbank-umziehen', $arguments + ['--kuerzel' => 'ab'])->expectsOutputToContain('alle Anzahlen stimmen')->assertSuccessful()->run();
        $this->assertSame(60, DB::table('users')->count());
        $moved = DB::table('security_events')->where('action', 'database.moved')->sole();
        $this->assertSame(61, json_decode((string) $moved->details, true)['rows']);
        $this->assertStringNotContainsString('Lea', (string) json_encode(DB::table('security_events')->get()));
        $this->assertSame([], SecurityLog::verify()['broken'] ?? []);

        $this->artisan('eduksx:datenbank-umziehen', $arguments + ['--kuerzel' => 'ab'])->expectsOutputToContain('bestehen schon Daten')->assertFailed()->run();
        $this->assertSame(0, DB::table('users')->whereNotNull('remember_token')->count(), 'Alle melden sich neu an.');
        DB::table('users')->where('id', 1)->update(['name' => 'geändert']);
        $copy = $this->file.'-kopie';
        copy($this->file, $copy);
        $this->artisan('eduksx:datenbank-umziehen', ['--ersetzen' => true, '--kuerzel' => 'ab'] + $arguments)->assertSuccessful()->run();
        $this->artisan('eduksx:datenbank-umziehen', ['quelle' => $copy, '--ersetzen' => true, '--kuerzel' => 'cd', '--bestaetigen' => true] + $arguments)->assertFailed()->run();
        unlink($copy);
        $this->assertSame('geändert', DB::table('users')->where('id', 1)->value('name'), 'bestätigt ist nur dieselbe Datei');
        DB::table('command_requests')->delete();
        $this->twoPeople('eduksx:datenbank-umziehen', $arguments + ['--ersetzen' => true])->assertSuccessful()->run();
        $this->assertSame('Lea Muster 1', DB::table('users')->where('id', 1)->value('name'));
    }

    /** Auch ohne Konten: Einstellungen im Ziel gehen nicht still verloren. */
    public function test_settings_in_the_target_count_as_data(): void
    {
        $this->needsPostgres();
        DB::table('settings')->insert(['key' => 'mcp.enabled', 'value' => 'false', 'updated_at' => now()]);
        $this->artisan('eduksx:datenbank-umziehen', ['quelle' => $this->file, '--auftrag' => 'G-1', '--kuerzel' => 'ab'])->expectsOutputToContain('--ersetzen')->assertFailed()->run();
        $this->assertSame(1, DB::table('settings')->count());
        config(['database.connections.ziel' => config('database.connections.pgsql'), 'database.default' => 'alt']);
        $this->artisan('eduksx:datenbank-umziehen', ['quelle' => $this->file, '--verbindung' => 'ziel'])->expectsOutputToContain('Die Anwendung selbst')->assertFailed()->run();
        config(['database.default' => 'pgsql']);
        DB::purge('ziel');
    }

    public function test_role_needs_the_right_to_move(): void
    {
        $this->needsPostgres();
        DB::statement('drop role if exists core_move_test');
        DB::statement('create role core_move_test nosuperuser nobypassrls');
        try {
            DB::statement('grant usage on schema public to core_move_test');
            DB::statement('grant all on all tables in schema public to core_move_test');
            DB::statement('set role core_move_test');
            $this->artisan('eduksx:datenbank-umziehen', ['quelle' => $this->file, '--probelauf' => true])->expectsOutputToContain('GRANT SET ON PARAMETER')->assertFailed()->run();
            DB::statement('reset role');
            DB::statement('grant set on parameter session_replication_role to core_move_test');
            DB::statement('alter table users enable row level security');
            DB::statement('set role core_move_test');
            $this->artisan('eduksx:datenbank-umziehen', ['quelle' => $this->file, '--probelauf' => true])->expectsOutputToContain('_platform_migrate')->assertFailed()->run();
        } finally {
            DB::statement('reset role');
            DB::statement('drop owned by core_move_test');
            DB::statement('drop role core_move_test');
        }
    }

    private function needsPostgres(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Nur mit PostgreSQL.');
        }
    }
}
