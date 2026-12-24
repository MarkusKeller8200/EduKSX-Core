<?php

namespace EduKSX\Core\Tests\Feature\Backup;

use EduKSX\Core\Backup\BackupCipher;
use EduKSX\Core\Backup\BackupRefused;
use EduKSX\Core\Backup\BackupRestore;
use EduKSX\Core\Backup\BackupStore;
use EduKSX\Core\Backup\BackupWriter;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Zurückspielen per Befehl (KONZEPT-DATENSICHERUNG SI15–SI18, DB-Standard B3; #281). */
final class BackupRestoreTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '0193a1b2-0000-7000-8000-00000000b001';

    private const A = '0193a1b2-0000-7000-8000-0000000e0001';

    private const B = '0193a1b2-0000-7000-8000-0000000e0002';

    private const C = '0193a1b2-0000-7000-8000-0000000e0003';

    /** @var array{public_key: string, keypair: string} */
    private static array $keys;

    private static string $erasureKey;

    private string $root;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        self::$keys ??= BackupCipher::generateKeypair();
        self::$erasureKey ??= ErasureRegister::generateKey();
        $this->root = sys_get_temp_dir().'/eduksx-zurueck-'.bin2hex(random_bytes(4));
        $app['config']->set('eduksx.backups.path', $this->root.'/core');
        $app['config']->set('eduksx.backups.work_path', $this->root.'/arbeit');
        $app['config']->set('eduksx.backups.public_key', self::$keys['public_key']);
        $app['config']->set('eduksx.backups.features.restore_command', true);
        $app['config']->set('eduksx.erasure.key', self::$erasureKey);
        $app['config']->set('eduksx.erasure.path', $this->root.'/loeschregister');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('z_parents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('display_name');
        });
        // Kind vor dem Elternteil im Alphabet: Reihenfolge beim Füllen folgt den Fremdschlüsseln
        Schema::create('a_children', function (Blueprint $table): void {
            $table->id();
            $table->uuid('parent_id');
            $table->foreign('parent_id')->references('id')->on('z_parents');
        });
        DB::table('z_parents')->insert([
            ['id' => self::A, 'display_name' => 'Testperson A'],
            ['id' => self::B, 'display_name' => 'Testperson B'],
        ]);
        DB::table('a_children')->insert([['parent_id' => self::A], ['parent_id' => self::B]]);
        ErasureRegister::initialize();
        ErasureRegister::targets('person', ['a_children.parent_id', 'z_parents.id']);
    }

    protected function tearDown(): void
    {
        ErasureRegister::forget();
        BackupRestore::forget();
        if (app()->maintenanceMode()->active()) {
            app()->maintenanceMode()->deactivate();
        }
        Schema::dropIfExists('a_children');
        Schema::dropIfExists('z_parents');
        $root = $this->root;
        parent::tearDown();
        BackupStore::remove($root);
    }

    /** @return array<string, mixed> */
    private function backup(): array
    {
        return BackupWriter::create('manual', new Actor('user', self::ADMIN));
    }

    private function refusedWith(string $rule, callable $call): void
    {
        try {
            $call();
            $this->fail("Zurückspielen hätte abgewiesen werden müssen ({$rule}).");
        } catch (BackupRefused $e) {
            $this->assertSame($rule, $e->rule);
        }
        $this->assertTrue(DB::table('security_events')->where('action', 'backup.restored')->where('result', 'denied')->exists());
    }

    public function test_dry_run_checks_everything_and_changes_nothing(): void
    {
        $manifest = $this->backup();
        DB::table('z_parents')->where('id', self::B)->update(['display_name' => 'Geändert']);

        $result = BackupRestore::run($manifest['id'], self::$keys['keypair'], true, Actor::console());

        $this->assertTrue($result['dry_run']);
        $this->assertContains('z_parents', $result['restored']);
        $this->assertContains('security_events', $result['kept']);
        $this->assertSame('Geändert', DB::table('z_parents')->where('id', self::B)->value('display_name'));
        $this->assertCount(1, BackupStore::entries(), 'keine Vorher-Sicherung im Probelauf');
    }

    public function test_restore_replaces_data_and_keeps_the_security_log(): void
    {
        $manifest = $this->backup();
        DB::table('z_parents')->where('id', self::B)->update(['display_name' => 'Geändert']);
        DB::table('z_parents')->insert(['id' => self::C, 'display_name' => 'Testperson C']);
        $eventsBefore = DB::table('security_events')->count();

        $result = BackupRestore::run($manifest['id'], self::$keys['keypair'], false, Actor::console());

        $this->assertSame('Testperson B', DB::table('z_parents')->where('id', self::B)->value('display_name'));
        $this->assertFalse(DB::table('z_parents')->where('id', self::C)->exists(), 'Stand der Sicherung');
        $this->assertSame(2, DB::table('a_children')->count());
        $this->assertNotNull($result['pre_backup']);
        $this->assertNotNull(BackupStore::manifest((string) $result['pre_backup']), 'Vorher-Sicherung vorhanden');
        $this->assertGreaterThan($eventsBefore, DB::table('security_events')->count(), 'Protokoll geht nicht zurück');
        $this->assertTrue(DB::table('security_events')->where('action', 'backup.restored')->where('result', 'ok')->exists());
        $this->assertFalse(app()->maintenanceMode()->active(), 'Wartungsmodus wieder aus');
        $this->assertTrue(SecurityLog::verify()['valid'], 'Kette intakt');
    }

    /** KONZEPT-ANMELDUNG §4c AB10, #460: Sitzungen und Cache stehen in keiner Sicherung, danach melden sich alle neu an. */
    public function test_sessions_are_never_restored_and_end(): void
    {
        config(['session.driver' => 'database', 'session.table' => 'anmeldungen', 'cache.stores.eigen' => ['driver' => 'database', 'table' => 'zwischenspeicher', 'lock_table' => null]]);
        foreach (['anmeldungen', 'zwischenspeicher', 'cache_locks'] as $table) {
            Schema::create($table, fn (Blueprint $t) => $t->string('id'));
            DB::table($table)->insert(['id' => 'vorher']);
        }
        try {
            $manifest = $this->backup();
            $this->assertArrayHasKey('z_parents', (array) $manifest['tables']);
            $this->assertSame([], array_intersect(['anmeldungen', 'zwischenspeicher', 'cache_locks'], array_keys((array) $manifest['tables'])));
            $result = BackupRestore::run((string) $manifest['id'], self::$keys['keypair'], false, Actor::console());
            $this->assertSame('ended', $result['sessions']);
            $this->assertSame(0, DB::table('anmeldungen')->count());
            $this->assertSame(1, DB::table('zwischenspeicher')->count(), 'der Cache des laufenden Systems bleibt');

            // ältere Sicherung, in der die Tabelle noch steht
            config(['session.table' => 'sessions', 'eduksx.backups.skip_tables' => []]);
            DB::table('anmeldungen')->insert(['id' => 'alte-sitzung']);
            $manifest = $this->backup();
            $this->assertArrayHasKey('anmeldungen', (array) $manifest['tables']);
            DB::table('anmeldungen')->delete();
            config(['session.table' => 'anmeldungen']);
            $result = BackupRestore::run((string) $manifest['id'], self::$keys['keypair'], false, Actor::console());
            $this->assertContains('anmeldungen', $result['kept']);
            $this->assertSame(0, DB::table('anmeldungen')->count());
        } finally {
            foreach (['anmeldungen', 'zwischenspeicher', 'cache_locks'] as $table) {
                Schema::dropIfExists($table);
            }
        }
    }

    public function test_sessions_in_files_end_and_others_are_reported(): void
    {
        $manifest = $this->backup();
        $path = $this->root.'/sitzungen';
        mkdir($path, 0700, true);
        file_put_contents($path.'/'.str_repeat('a', 40), 'x');
        file_put_contents($path.'/.gitignore', '*');
        config(['session.driver' => 'file', 'session.files' => $path]);
        $this->assertSame('ended', BackupRestore::run((string) $manifest['id'], self::$keys['keypair'], false, Actor::console())['sessions']);
        $this->assertSame(['.gitignore'], array_values(array_diff((array) scandir($path), ['.', '..'])));

        config(['session.driver' => 'redis']);
        $this->assertSame('manual', BackupRestore::run((string) $manifest['id'], self::$keys['keypair'], false, Actor::console())['sessions']);
        $this->assertStringContainsString('"sessions":"manual"', (string) DB::table('security_events')->where('action', 'backup.restored')->orderByDesc('id')->value('details'));
    }

    /** #524: Sitzungen enden vor Löschregister und Schritten des Moduls, die Meldung nennt den Stand. */
    public function test_sessions_end_even_when_a_later_step_fails(): void
    {
        config(['session.driver' => 'database', 'session.table' => 'anmeldungen']);
        Schema::create('anmeldungen', fn (Blueprint $t) => $t->string('id'));
        try {
            $manifest = $this->backup();
            DB::table('anmeldungen')->insert(['id' => 'vorher']);
            ErasureRegister::record('person', self::A, 'request');
            $broken = true;
            DB::connection()->beforeExecuting(function (string $query) use (&$broken): void {
                if ($broken && preg_match('/^delete from "a_children" where/', $query) === 1) {
                    throw new \RuntimeException('Löschregister gestört');
                }
            });
            try {
                BackupRestore::run((string) $manifest['id'], self::$keys['keypair'], false, Actor::console());
                $this->fail('Der Fehler des Löschregisters muss durchschlagen.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Alle Sitzungen sind beendet.', $e->getMessage());
            } finally {
                $broken = false;
            }
            $this->assertSame(0, DB::table('anmeldungen')->count());
            $this->assertTrue(app()->maintenanceMode()->active());
            $this->assertStringContainsString('"sessions":"ended"', (string) DB::table('security_events')->where('action', 'backup.restored')->where('result', 'failed')->value('details'));

            config(['session.driver' => 'redis']);
            BackupRestore::after('kaputt', fn () => throw new \RuntimeException('Schritt gescheitert'));
            try {
                BackupRestore::run((string) $manifest['id'], self::$keys['keypair'], false, Actor::console());
                $this->fail('Der Fehler des Schritts muss durchschlagen.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('noch nicht beendet', $e->getMessage());
                $this->assertStringContainsString('APP_KEY dafür nicht wechseln', $e->getMessage());
            }
        } finally {
            Schema::dropIfExists('anmeldungen');
        }
    }

    /** #524: Eine gestörte Ablage der Sitzungen hält das Löschregister nicht auf. */
    public function test_broken_session_store_does_not_stop_the_erasure_register(): void
    {
        config(['session.driver' => 'database', 'session.table' => 'gestoert']);
        $manifest = $this->backup();
        ErasureRegister::record('person', self::A, 'request');
        // Störung vor der Datenbank: Ein echter Fehler bräche unter PostgreSQL die Transaktion des Tests ab
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, 'delete from "gestoert"')) {
                throw new \RuntimeException('Ablage der Sitzungen gestört');
            }
        });

        $result = BackupRestore::run((string) $manifest['id'], self::$keys['keypair'], false, Actor::console());

        $this->assertSame('manual', $result['sessions']);
        $this->assertFalse(DB::table('z_parents')->where('id', self::A)->exists());
        $this->assertFalse(app()->maintenanceMode()->active());
    }

    public function test_deleted_people_stay_deleted(): void
    {
        $manifest = $this->backup();
        $steps = [];
        BackupRestore::after('suchindex', function () use (&$steps): void {
            $steps[] = 'suchindex';
        });
        ErasureRegister::record('person', self::A, 'request');
        DB::table('a_children')->where('parent_id', self::A)->delete();
        DB::table('z_parents')->where('id', self::A)->delete();

        $result = BackupRestore::run($manifest['id'], self::$keys['keypair'], false, Actor::console());

        $this->assertFalse(DB::table('z_parents')->where('id', self::A)->exists());
        $this->assertFalse(DB::table('a_children')->where('parent_id', self::A)->exists());
        $this->assertTrue(DB::table('z_parents')->where('id', self::B)->exists());
        $this->assertSame(2, $result['erased']);
        $this->assertSame(['suchindex'], $steps);
    }

    public function test_switched_off_wrong_key_and_tampered_file_are_refused(): void
    {
        $manifest = $this->backup();
        $id = $manifest['id'];

        config(['eduksx.backups.features.restore_command' => false]);
        $this->refusedWith('feature', fn () => BackupRestore::run($id, self::$keys['keypair'], true, Actor::console()));
        config(['eduksx.backups.features.restore_command' => true]);

        $other = BackupCipher::generateKeypair();
        $this->refusedWith('key', fn () => BackupRestore::run($id, $other['keypair'], true, Actor::console()));

        $this->refusedWith('missing', fn () => BackupRestore::run('0193a1b2-0000-7000-8000-00000000ffff', self::$keys['keypair'], true, Actor::console()));

        $file = (string) BackupStore::file($id);
        file_put_contents($file, 'x', FILE_APPEND);
        $this->refusedWith('checksum', fn () => BackupRestore::run($id, self::$keys['keypair'], true, Actor::console()));
    }

    public function test_other_migrations_environment_or_missing_register_are_refused(): void
    {
        $manifest = $this->backup();
        $id = $manifest['id'];

        BackupStore::saveManifest(['migrations' => ['count' => 99, 'last' => 'x', 'sha256' => 'y']] + $manifest);
        $this->refusedWith('migrations', fn () => BackupRestore::run($id, self::$keys['keypair'], true, Actor::console()));

        BackupStore::saveManifest(['environment' => 'prod', 'anonymized' => false] + $manifest);
        $this->refusedWith('environment', fn () => BackupRestore::run($id, self::$keys['keypair'], true, Actor::console()));

        $without = $manifest;
        unset($without['anonymized']);
        BackupStore::saveManifest($without);
        $this->refusedWith('environment', fn () => BackupRestore::run($id, self::$keys['keypair'], true, Actor::console()));

        BackupStore::saveManifest($manifest);
        config(['eduksx.erasure.key' => null]);
        $this->refusedWith('erasure', fn () => BackupRestore::run($id, self::$keys['keypair'], true, Actor::console()));
    }

    public function test_command_needs_confirmation_and_reads_the_key_hidden(): void
    {
        $manifest = $this->backup();
        $id = $manifest['id'];

        $this->artisan('eduksx:wiederherstellen', ['id' => $id])->assertExitCode(2);

        $this->artisan('eduksx:wiederherstellen', ['id' => $id, '--probelauf' => true])
            ->expectsQuestion('Schlüsselpaar des Betriebs (wird nicht angezeigt)', self::$keys['keypair'])
            ->expectsOutputToContain('Probelauf in Ordnung')
            ->assertExitCode(0);

        $this->artisan('eduksx:wiederherstellen', ['id' => $id, '--bestaetigen' => $id])
            ->expectsQuestion('Schlüsselpaar des Betriebs (wird nicht angezeigt)', self::$keys['keypair'])
            ->expectsOutputToContain('Zurückgespielt')
            ->assertExitCode(0);

        $this->artisan('eduksx:wiederherstellen', ['id' => $id, '--probelauf' => true])
            ->expectsQuestion('Schlüsselpaar des Betriebs (wird nicht angezeigt)', BackupCipher::generateKeypair()['keypair'])
            ->assertExitCode(1);
    }

    public function test_maintenance_stays_on_when_a_later_step_fails(): void
    {
        $manifest = $this->backup();
        BackupRestore::after('kaputt', function (): void {
            throw new \RuntimeException('Schritt gescheitert');
        });

        try {
            BackupRestore::run($manifest['id'], self::$keys['keypair'], false, Actor::console());
            $this->fail('Der Fehler des Schritts muss durchschlagen.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Wartungsmodus bleibt an', $e->getMessage());
        }
        $this->assertTrue(app()->maintenanceMode()->active());
        $this->assertTrue(DB::table('security_events')->where('action', 'backup.restored')->where('result', 'failed')->exists());
    }

    public function test_move_only_into_an_empty_system(): void
    {
        $manifest = $this->backup();

        $result = BackupRestore::run($manifest['id'], self::$keys['keypair'], false, Actor::console(), null, true);

        $this->assertContains('security_events', $result['restored']);
        $this->assertNull($result['pre_backup']);
        $this->assertTrue(SecurityLog::verify()['valid'], 'Kette aus der Sicherung, Eintrag angehängt');
        $this->assertTrue(DB::table('security_events')->where('action', 'backup.restored')->where('result', 'ok')->exists());

        SecurityLog::record('access.test');
        $this->refusedWith('move', fn () => BackupRestore::run($manifest['id'], self::$keys['keypair'], true, Actor::console(), null, true));
    }

    public function test_manifest_without_time_is_refused(): void
    {
        $manifest = $this->backup();
        $without = $manifest;
        unset($without['created_at']);
        BackupStore::saveManifest($without);

        $this->refusedWith('manifest', fn () => BackupRestore::run($manifest['id'], self::$keys['keypair'], true, Actor::console()));
    }
}
