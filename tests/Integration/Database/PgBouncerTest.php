<?php

namespace EduKSX\Core\Tests\Integration\Database;

use EduKSX\Core\Backup\BackupCipher;
use EduKSX\Core\Backup\BackupRefused;
use EduKSX\Core\Backup\BackupRestore;
use EduKSX\Core\Backup\BackupStore;
use EduKSX\Core\Backup\BackupWriter;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\DatabaseRoles;
use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\Tests\Integration\IntegrationTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Trennung der Organisationen mit den Zugängen nach B5 und hinter PgBouncer im Transaktionsmodus (#566; Architektur PRUEFAUFTRAG-RLS
 * R3). Braucht PostgreSQL und PgBouncer: `docker compose -f compose.test.yaml --profile pgbouncer up -d --wait`, dann
 * `DB_CONNECTION=pgsql EDUKSX_TEST_PGBOUNCER=127.0.0.1:6432`. Ohne die Angabe übersprungen. Alle Daten erfunden.
 */
final class PgBouncerTest extends IntegrationTestCase
{
    private const A = '0f1e2d3c-0000-4000-8000-00000000000a';

    private const B = '0f1e2d3c-0000-4000-8000-00000000000b';

    private const PREFIX = 'rlstest';

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Nur mit PostgreSQL.');
        }
        self::cleanUp();
        foreach (DatabaseRoles::statements(self::PREFIX, (string) DB::connection()->getDatabaseName(), self::PREFIX) as $statement) {
            DB::statement($statement);
        }
        foreach (array_keys(DatabaseRoles::ROLES) as $role) {
            DB::statement('alter role '.self::PREFIX.'_'.$role." password 'pruefwert'");
            $this->connection($role);
        }
        // wie im Betrieb: Migrationen laufen mit dem Zugang «migrate», der Suchpfad kommt von der Rolle
        config(['database.default' => 'migrate']);
        Schema::create('notes', function (Blueprint $t): void {
            $t->id();
            $t->uuid('organization_id')->index();
            $t->string('title');
        });
        RowSecurity::protect('notes');
        DB::connection('platform_migrate')->table('notes')->insert([
            ['organization_id' => self::A, 'title' => 'a'], ['organization_id' => self::A, 'title' => 'a'], ['organization_id' => self::B, 'title' => 'b'],
        ]);
    }

    protected function tearDown(): void
    {
        if (config('database.default') === 'migrate') {
            foreach (array_keys(DatabaseRoles::ROLES) as $role) {
                DB::purge($role);
            }
            config(['database.default' => 'pgsql']);
            self::cleanUp();
        }
        parent::tearDown();
    }

    /** B5: wer was darf; ein vergessener Filter zeigt mit den Zugängen der Anwendung nichts Fremdes. */
    public function test_roles(): void
    {
        $count = fn (string $role): int => DB::connection($role)->table('notes')->count();
        $this->assertSame([0, 0, 0], array_map($count, ['runtime', 'migrate', 'readonly']));
        $this->assertSame([3, 3, 3], array_map($count, ['platform_backup', 'platform_migrate', 'platform_admin']));
        $this->assertSame([2, 1], [RowSecurity::run(self::A, fn () => $count('runtime'), 'runtime'), RowSecurity::run(self::B, fn () => $count('readonly'), 'readonly')]);
        foreach (['readonly' => '25006', 'platform_backup' => '25006'] as $role => $state) {
            $this->assertSame($state, self::state(fn () => RowSecurity::run(self::A, fn () => DB::connection($role)->table('notes')->insert(['organization_id' => self::A, 'title' => 'x']), $role)));
            DB::connection($role)->statement('set default_transaction_read_only = off');   // auch dann fehlt das Recht
            $this->assertSame('42501', self::state(fn () => RowSecurity::run(self::A, fn () => DB::connection($role)->table('notes')->insert(['organization_id' => self::A, 'title' => 'x']), $role)));
        }
        $this->assertSame('42501', self::state(fn () => DB::connection('runtime')->statement('alter table notes disable row level security')));
        $this->assertSame('42501', self::state(fn () => DB::connection('runtime')->statement('create table fremd (id int)')));
    }

    /** Datenmigration und Sicherung mit FORCE: laut scheitern statt still zu wenig, und mit dem eigenen Zugang vollständig. */
    public function test_migration_and_backup(): void
    {
        $change = fn (string $role): int => RowSecurity::unfiltered(fn (): int => DB::connection($role)->table('notes')->update(['title' => 'neu']), $role);
        $this->assertSame('42501', self::state(fn () => $change('migrate')));
        $this->assertSame(3, $change('platform_migrate'));
        $this->assertTrue(RowSecurity::restricted('runtime'));
        $this->assertFalse(RowSecurity::restricted('platform_backup'));

        config(['database.default' => 'pgsql']);
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        config(['eduksx.backups.path' => $root = sys_get_temp_dir().'/rls-'.bin2hex(random_bytes(4)), 'eduksx.backups.work_path' => $root.'-arbeit',
            'eduksx.backups.public_key' => BackupCipher::generateKeypair()['public_key'], 'eduksx.backups.connection' => 'runtime']);
        try {
            BackupWriter::create('manual', Actor::console());
            $this->fail('Sicherung mit dem Zugang der Anwendung.');
        } catch (BackupRefused $e) {
            $this->assertSame('row_security', $e->rule);
        }
        config(['eduksx.backups.features.restore_command' => true, 'eduksx.backups.restore_connection' => 'runtime']);
        try {
            BackupRestore::run('0f1e2d3c-0000-4000-8000-000000000001', 'x', true, Actor::console());
            $this->fail('Zurückspielen mit dem Zugang der Anwendung.');
        } catch (BackupRefused $e) {
            $this->assertSame('row_security', $e->rule);
        }
        config(['eduksx.backups.connection' => 'platform_backup']);
        try {
            $this->assertSame(3, ((array) BackupWriter::create('manual', Actor::console())['tables'])['notes']);
        } finally {
            BackupStore::remove($root);
            BackupStore::remove($root.'-arbeit');
            config(['database.default' => 'migrate']);
        }
    }

    /** R3: Zwei Organisationen teilen sich dieselbe Verbindung. Die Gegenprobe zeigt, dass der Test ein Übersprechen bemerkt. */
    public function test_no_foreign_rows_through_pgbouncer(): void
    {
        $address = self::setting('EDUKSX_TEST_PGBOUNCER', '');
        if ($address === '') {
            $this->markTestSkipped('EDUKSX_TEST_PGBOUNCER fehlt (docs/TESTEN.md).');
        }
        $this->requireService('pgbouncer', 'tcp://'.$address);
        [$host, $port] = explode(':', $address);
        for ($i = 0; $i < 6; $i++) {
            config(["database.connections.pool{$i}" => ['host' => $host, 'port' => $port] + (array) config('database.connections.runtime')]);
        }
        $titles = fn (string $name): array => DB::connection($name)->table('notes')->orderBy('id')->pluck('title')->all();
        $foreign = $outside = 0;
        $backends = [];
        for ($round = 0; $round < 300; $round++) {
            $name = 'pool'.($round % 6);
            $own = $round % 2 === 0;
            $rows = RowSecurity::run($own ? self::A : self::B, function () use ($titles, $name, &$backends): array {
                $backends[(string) DB::connection($name)->scalar('select pg_backend_pid()')] = true;

                return $titles($name);
            }, $name);
            $foreign += $rows === ($own ? ['a', 'a'] : ['b']) ? 0 : 1;
            $outside += count($titles('pool'.(($round + 1) % 6)));
        }
        $this->assertSame([0, 0, 1], [$foreign, $outside, count($backends)]);

        // Gegenprobe: je Sitzung gesetzt, wäre der Kontext bei der nächsten Anfrage noch da
        DB::connection('pool0')->select("select set_config('".RowSecurity::SETTING."', ?, false)", [self::A]);
        $this->assertSame(['a', 'a'], $titles('pool1'));
        DB::connection('pool0')->select("select set_config('".RowSecurity::SETTING."', '', false)");
        for ($i = 0; $i < 6; $i++) {
            DB::purge('pool'.$i);
        }
        usleep(200_000);   // PgBouncer hält seine Verbindung, bis die Datenbank sie beendet
        DB::connection('pgsql')->select('select pg_terminate_backend(pid) from pg_stat_activity where usename = ?', [self::PREFIX.'_runtime']);
    }

    private function connection(string $role): void
    {
        $config = (array) config('database.connections.pgsql');
        unset($config['search_path']);   // hängt an der Rolle, sonst trifft er hinter PgBouncer eine fremde Verbindung
        config(["database.connections.{$role}" => ['username' => self::PREFIX.'_'.$role, 'password' => 'pruefwert'] + $config]);
    }

    private static function state(callable $step): string
    {
        try {
            $step();
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return 'ok';
    }

    private static function cleanUp(): void
    {
        DB::statement('drop schema if exists '.self::PREFIX.' cascade');
        DB::statement('grant connect, temporary on database '.DB::connection()->getDatabaseName().' to public');   // wie vor dem Test
        foreach (array_keys(DatabaseRoles::ROLES) as $suffix) {
            $role = self::PREFIX.'_'.$suffix;
            if (DB::table('pg_roles')->where('rolname', $role)->exists()) {
                DB::statement('drop owned by '.$role);
                DB::statement('drop role '.$role);
            }
        }
    }
}
