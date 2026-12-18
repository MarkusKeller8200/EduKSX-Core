<?php

namespace EduKSX\Core\Tests\Feature\Backup;

use EduKSX\Core\Backup\BackupArchive;
use EduKSX\Core\Backup\BackupCipher;
use EduKSX\Core\Backup\BackupRefused;
use EduKSX\Core\Backup\BackupStore;
use EduKSX\Core\Backup\BackupWriter;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Verschlüsselter Dump mit dem öffentlichen Schlüssel des Betriebs (KONZEPT-DATENSICHERUNG SI3, SI6, SI18, SI19; #278). */
final class BackupWriterTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '0193a1b2-0000-7000-8000-00000000b001';

    /** @var array{public_key: string, keypair: string} */
    private static array $keys;

    private string $root;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        self::$keys ??= BackupCipher::generateKeypair();
        $this->root = sys_get_temp_dir().'/eduksx-dump-'.bin2hex(random_bytes(4));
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
        Schema::create('people', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('display_name');
            $table->binary('photo')->nullable();
            $table->decimal('score', 5, 2)->nullable();
        });
        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->text('payload');
        });
        DB::table('people')->insert([
            ['id' => '0193a1b2-0000-7000-8000-0000000e0001', 'display_name' => 'Testperson A', 'photo' => DB::getDriverName() === 'sqlite' ? "\xff\xd8\x00binär" : null, 'score' => '4.50'],
            ['id' => '0193a1b2-0000-7000-8000-0000000e0002', 'display_name' => 'Testperson B', 'photo' => null, 'score' => null],
        ]);
        DB::table('sessions')->insert(['id' => 's1', 'payload' => 'Sitzung von Testperson A']);
    }

    protected function tearDown(): void
    {
        self::remove($this->root);
        parent::tearDown();
    }

    private static function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $name) {
                self::remove($path.'/'.$name);
            }
            rmdir($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function open(string $file, string $keypair): array
    {
        $rows = [];
        BackupArchive::read($file, $keypair, function (string $table, array $row) use (&$rows): void {
            $rows[$table][] = $row;
        });

        return $rows;
    }

    public function test_dump_opens_only_with_the_private_key(): void
    {
        $manifest = BackupWriter::create('manual', new Actor('user', self::ADMIN), 'Umzug 2026-17');

        $file = BackupStore::file($manifest['id']);
        $this->assertNotNull($file);
        $this->assertSame(0600, fileperms($file) & 0777);
        $this->assertStringNotContainsString('Testperson', (string) file_get_contents($file), 'kein Klartext in der Datei');

        $rows = self::open($file, self::$keys['keypair']);
        $this->assertSame(['Testperson A', 'Testperson B'], array_column($rows['people'], 'display_name'));
        if (DB::getDriverName() === 'sqlite') {
            $this->assertSame("\xff\xd8\x00binär", $rows['people'][0]['photo'], 'Binärdaten bleiben erhalten');
        }
        $this->assertArrayNotHasKey('sessions', $rows, 'flüchtige Tabellen gehören nicht in den Dump');
        $tables = BackupArchive::read($file, self::$keys['keypair'], fn () => null)['tables'];
        $this->assertArrayHasKey(SecurityLog::table(), $tables, 'das Sicherheitsprotokoll ist für einen Umzug im Dump (SI15)');

        $this->expectException(RuntimeException::class);
        self::open($file, BackupCipher::generateKeypair()['keypair']);
    }

    public function test_manifest_has_checksum_and_row_counts_but_no_actor_or_reason(): void
    {
        $manifest = BackupWriter::create('pre_update', Actor::console(), 'Update 0.9.0');

        $file = (string) BackupStore::file($manifest['id']);
        $this->assertSame(hash_file('sha256', $file), $manifest['sha256']);
        $this->assertSame(filesize($file), $manifest['size']);
        $this->assertSame(2, ((array) $manifest['tables'])['people']);
        $this->assertSame(BackupCipher::keyId((string) base64_decode(self::$keys['public_key'], true)), $manifest['key_id']);
        $this->assertTrue($manifest['without_files']);
        $this->assertFalse($manifest['anonymized']);
        $this->assertSame('test', $manifest['environment']);
        $this->assertSame('pre_update', $manifest['trigger']);
        $this->assertSame(DB::getDriverName(), $manifest['database']);
        $this->assertGreaterThan(0, $manifest['migrations']['count']);

        $stored = (string) file_get_contents($this->root.'/core/'.$manifest['id'].BackupStore::MANIFEST);
        foreach (['Update 0.9.0', 'console', 'Testperson', $this->root] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $stored);
        }
        $this->assertSame($manifest['id'], BackupStore::entries()[0]->id);

        $read = BackupArchive::read($file, self::$keys['keypair'], fn () => null);
        $this->assertSame((array) $manifest['tables'], $read['tables']);
    }

    public function test_creation_is_in_the_security_log_without_paths(): void
    {
        $manifest = BackupWriter::create('manual', new Actor('user', self::ADMIN));

        $entry = DB::table(SecurityLog::table())->where('action', 'backup.created')->first();
        $this->assertNotNull($entry);
        $this->assertSame($manifest['id'], $entry->target_id);
        $this->assertSame('ok', $entry->result);
        $this->assertStringNotContainsString($this->root, (string) json_encode($entry));
    }

    public function test_without_key_nothing_is_written_and_the_attempt_is_logged(): void
    {
        config(['eduksx.backups.public_key' => null]);

        try {
            BackupWriter::create('manual', Actor::console());
            $this->fail('ohne Schlüssel entstand eine Sicherung');
        } catch (BackupRefused $e) {
            $this->assertSame('key', $e->rule);
        }
        $this->assertDirectoryDoesNotExist($this->root.'/core');
        $this->assertSame('denied', DB::table(SecurityLog::table())->where('action', 'backup.created')->value('result'));

        config(['eduksx.backups.public_key' => base64_encode('zu kurz')]);
        $this->expectException(BackupRefused::class);
        BackupWriter::create('manual', Actor::console());
    }

    public function test_staging_is_its_own_stage(): void
    {
        config(['app.env' => 'staging']);
        $this->assertSame('staging', BackupWriter::create('manual', Actor::console())['environment']);
    }

    public function test_reason_must_be_a_short_reference(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        BackupWriter::create('manual', Actor::console(), "Anna Muster\nwohnt in …");
    }

    public function test_environment_outside_the_allow_list_is_refused(): void
    {
        config(['eduksx.backups.environments' => ['prod']]);

        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage('Umgebung');
        BackupWriter::create('manual', Actor::console());
    }

    public function test_no_plaintext_leftovers_after_success_and_after_failure(): void
    {
        BackupWriter::create('manual', Actor::console());
        $this->assertSame(0, BackupStore::leftovers());
        $this->assertSame([], array_values(array_diff(scandir($this->root.'/arbeit') ?: [], ['.', '..'])));

        if (DB::getDriverName() !== 'sqlite') {
            return; // den Abbruch löst ein Wert aus, den nur SQLite so liefert
        }
        // ein Wert, der sich nicht als JSON schreiben lässt (unendlich), bricht die Sicherung mitten im Schreiben ab
        Schema::create('kaputt', fn (Blueprint $table) => $table->float('wert'));
        DB::statement('insert into kaputt (wert) values (9e999)');
        $before = glob($this->root.'/core/*') ?: [];

        try {
            BackupWriter::create('manual', Actor::console());
            $this->fail('die Sicherung hätte abbrechen müssen');
        } catch (RuntimeException $e) {
            $this->assertSame('Sicherung fehlgeschlagen; Einzelheiten im Protokoll.', $e->getMessage());
        }
        $this->assertSame($before, glob($this->root.'/core/*') ?: [], 'keine Teildatei, keine Datei, kein Manifest');
        $this->assertSame(0, BackupStore::leftovers());
        $this->assertSame(1, DB::table(SecurityLog::table())->where('action', 'backup.created')->where('result', 'failed')->count());
    }

    public function test_command_creates_and_generates_keys(): void
    {
        $this->artisan('eduksx:sicherung', ['--ausloeser' => 'manual'])->expectsOutputToContain('Sicherung erstellt')->assertSuccessful();
        $this->artisan('eduksx:sicherung', ['--ausloeser' => 'irgendwann'])->assertExitCode(2);
        $this->artisan('eduksx:sicherung', ['--grund' => 'anna@schule.example'])->assertExitCode(2);
        $this->artisan('eduksx:sicherung', ['--schluesselpaar' => true])->assertFailed();   // nie auf einem Server (hier «test»)
        config(['app.env' => 'local']);
        $this->artisan('eduksx:sicherung', ['--schluesselpaar' => true])->expectsOutputToContain('EDUKSX_BACKUP_PUBLIC_KEY=')->assertSuccessful();

        config(['eduksx.backups.public_key' => null]);
        $this->artisan('eduksx:sicherung')->expectsOutputToContain('EDUKSX_BACKUP_PUBLIC_KEY')->assertFailed();
    }
}
