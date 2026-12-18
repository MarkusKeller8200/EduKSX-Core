<?php

namespace EduKSX\Core\Tests\Feature\Backup;

use EduKSX\Core\Backup\BackupArchive;
use EduKSX\Core\Backup\BackupCipher;
use EduKSX\Core\Backup\BackupStore;
use EduKSX\Core\Backup\BackupWriter;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Schnappschuss ohne offene Transaktion wie im Betrieb (SI6, #278): SQLite als Datei über VACUUM INTO in den
 * Arbeitsordner, PostgreSQL in einer eigenen Lesetransaktion REPEATABLE READ. Keine Klartext-Reste danach.
 */
final class BackupSnapshotTest extends TestCase
{
    /** @var array{public_key: string, keypair: string} */
    private static array $keys;

    private string $root;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        self::$keys ??= BackupCipher::generateKeypair();
        $this->root = sys_get_temp_dir().'/eduksx-schnappschuss-'.bin2hex(random_bytes(4));
        mkdir($this->root, 0700, true);
        if (env('DB_CONNECTION', 'sqlite') !== 'pgsql') {
            touch($this->root.'/modul.sqlite');
            $app['config']->set('database.connections.sqlite.database', $this->root.'/modul.sqlite');
        }
        $app['config']->set('eduksx.backups.path', $this->root.'/core');
        $app['config']->set('eduksx.backups.work_path', $this->root.'/arbeit');
        $app['config']->set('eduksx.backups.public_key', self::$keys['public_key']);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('snapshot_people', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('display_name');
        });
        DB::table('snapshot_people')->insert(['id' => '0193a1b2-0000-7000-8000-0000000e0101', 'display_name' => 'Testperson C']);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('snapshot_people');
        Schema::dropIfExists('snapshot_broken');
        $root = $this->root;
        // erst zurückrollen, dann den Ordner samt Datenbankdatei entfernen
        parent::tearDown();
        BackupStore::remove($root);
    }

    public function test_snapshot_without_open_transaction_leaves_no_plaintext(): void
    {
        $this->assertSame(0, DB::transactionLevel());

        $manifest = BackupWriter::create('scheduled', Actor::console());

        $rows = [];
        BackupArchive::read((string) BackupStore::file($manifest['id']), self::$keys['keypair'], function (string $table, array $row) use (&$rows): void {
            $rows[$table][] = $row;
        });
        $this->assertSame('Testperson C', $rows['snapshot_people'][0]['display_name']);
        $this->assertSame([], array_values(array_diff(scandir($this->root.'/arbeit') ?: [], ['.', '..'])), 'Kopie der Datenbank gelöscht');
        $this->assertSame(0, DB::transactionLevel(), 'Lesetransaktion beendet');
    }

    public function test_failure_removes_the_plaintext_copy(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('den Abbruch löst ein Wert aus, den nur SQLite so liefert');
        }
        Schema::create('snapshot_broken', fn (Blueprint $table) => $table->float('wert'));
        DB::statement('insert into snapshot_broken (wert) values (9e999)');

        try {
            BackupWriter::create('manual', Actor::console());
            $this->fail('die Sicherung hätte abbrechen müssen');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame([], array_values(array_diff(scandir($this->root.'/arbeit') ?: [], ['.', '..'])));
        $this->assertSame([], glob($this->root.'/core/*') ?: []);
        $this->assertSame('failed', DB::table(SecurityLog::table())->where('action', 'backup.created')->value('result'));
    }
}
