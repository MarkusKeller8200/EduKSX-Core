<?php

namespace EduKSX\Core\Tests\Feature\Backup;

use Carbon\CarbonImmutable;
use EduKSX\Core\Backup\BackupCipher;
use EduKSX\Core\Backup\BackupEntry;
use EduKSX\Core\Backup\BackupFeatures;
use EduKSX\Core\Backup\BackupHealth;
use EduKSX\Core\Backup\BackupStore;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Liste der Sicherungen, Schalter je Modul, Systemprüfung (KONZEPT-DATENSICHERUNG SI7–SI9, SI14; #277). */
final class BackupListTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->root = sys_get_temp_dir().'/eduksx-sicherungen-'.bin2hex(random_bytes(4));
        $app['config']->set('eduksx.backups.path', $this->root.'/core');
        $app['config']->set('eduksx.backups.work_path', $this->root.'/arbeit');
        $app['config']->set('eduksx.backups.operation_path', $this->root.'/betrieb');
        $app['config']->set('eduksx.backups.routes', true);
        $app['config']->set('eduksx.backups.middleware', []);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->root.'/betrieb', 0700, true);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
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

    /** Sicherung des Core vortäuschen: Manifest und Datei. */
    private function fakeBackup(string $createdAt, int $days = 30): string
    {
        $id = (string) Str::uuid7();
        $created = CarbonImmutable::parse($createdAt, 'UTC');
        BackupStore::saveManifest([
            'format' => BackupStore::FORMAT, 'format_version' => 1, 'id' => $id, 'created_at' => $created->toIso8601ZuluString(),
            'size' => 1234, 'trigger' => 'manual', 'state' => BackupEntry::PRESENT, 'expires_at' => $created->addDays($days)->toIso8601ZuluString(),
        ]);
        file_put_contents($this->root.'/core/'.$id.BackupStore::EXTENSION, str_repeat('x', 1234));

        return $id;
    }

    public function test_switches_default_to_list_only(): void
    {
        $this->assertSame(['list' => true, 'create' => false, 'download' => false, 'restore_command' => false], BackupFeatures::all());
        $this->expectException(InvalidArgumentException::class);
        BackupFeatures::enabled('upload');
    }

    public function test_download_needs_second_switch_for_sensitive_modules_and_stays_off_when_self_hosted(): void
    {
        config(['eduksx.backups.features.download' => true]);
        $this->assertTrue(BackupFeatures::enabled(BackupFeatures::DOWNLOAD));

        config(['eduksx.backups.sensitive' => true]);
        $this->assertFalse(BackupFeatures::enabled(BackupFeatures::DOWNLOAD));
        config(['eduksx.backups.download_sensitive' => true]);
        $this->assertTrue(BackupFeatures::enabled(BackupFeatures::DOWNLOAD));

        config(['eduksx.backups.self_hosted' => true]);
        $this->assertFalse(BackupFeatures::enabled(BackupFeatures::DOWNLOAD));
    }

    public function test_list_shows_date_size_origin_and_state_without_paths(): void
    {
        $id = $this->fakeBackup('2026-12-18 02:00:00');
        file_put_contents($this->root.'/betrieb/restic-host-a-20261218.tar', str_repeat('y', 10));
        touch($this->root.'/betrieb/restic-host-a-20261218.tar', CarbonImmutable::parse('2026-12-18 03:00:00', 'UTC')->getTimestamp());
        touch($this->root.'/betrieb/leer.tar', CarbonImmutable::parse('2026-12-17 03:00:00', 'UTC')->getTimestamp());
        file_put_contents($this->root.'/betrieb/.versteckt', 'z');

        $response = $this->getJson('/admin/sicherungen')->assertOk();

        $items = $response->json('items');
        $this->assertCount(3, $items);
        $this->assertSame(['operation', 'core', 'operation'], array_column($items, 'origin'));
        $this->assertSame(['present', 'present', 'empty'], array_column($items, 'state'));
        $this->assertSame([10, 1234, 0], array_column($items, 'size'));
        $this->assertSame($id, $items[1]['id']);
        $this->assertSame('2026-12-18T02:00:00Z', $items[1]['created_at']);
        $body = (string) $response->getContent();
        foreach (['restic', 'host-a', $this->root, BackupStore::EXTENSION, 'manifest'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $this->assertSame(['list' => true, 'create' => false, 'download' => false, 'restore_command' => false], $response->json('features'));
    }

    public function test_page_shows_the_list(): void
    {
        $this->fakeBackup('2026-12-18 02:00:00');
        app()->setLocale('de');

        $this->get('/admin/sicherungen')->assertOk()->assertSee('Sicherungen')->assertSee('Anwendung')->assertDontSee($this->root);
    }

    public function test_list_switch_off_answers_404(): void
    {
        config(['eduksx.backups.features.list' => false]);

        $this->getJson('/admin/sicherungen')->assertNotFound();
        $this->assertSame([], BackupHealth::checks());
    }

    public function test_missing_file_shows_as_deleted(): void
    {
        $id = $this->fakeBackup('2026-12-18 02:00:00');
        unlink($this->root.'/core/'.$id.BackupStore::EXTENSION);

        $this->assertSame(BackupEntry::DELETED, BackupStore::entries()[0]->state);
        $this->assertNull(BackupStore::latest());
    }

    public function test_prune_deletes_after_30_days_and_forgets_manifest_after_a_year(): void
    {
        CarbonImmutable::setTestNow('2026-12-18 12:00:00');
        $old = $this->fakeBackup('2026-11-17 02:00:00');
        $fresh = $this->fakeBackup('2026-12-17 02:00:00');

        $this->assertSame(['deleted' => 1, 'manifests' => 0], BackupStore::prune());
        $this->assertNull(BackupStore::file($old));
        $this->assertSame(BackupEntry::DELETED, BackupStore::manifest($old)['state'] ?? null);
        $this->assertNotNull(BackupStore::file($fresh));
        $entry = DB::table(SecurityLog::table())->where('action', 'backup.deleted')->first();
        $this->assertNotNull($entry);
        $this->assertStringNotContainsString($this->root, (string) json_encode($entry));

        CarbonImmutable::setTestNow('2027-12-19 12:00:00');
        $result = BackupStore::prune();
        $this->assertSame(1, $result['manifests']);
        $this->assertNull(BackupStore::manifest($old));

        $this->artisan('eduksx:sicherungen', ['--prune' => true])->assertSuccessful();
    }

    public function test_prune_removes_plaintext_left_after_a_hard_abort(): void
    {
        mkdir($this->root.'/arbeit/0193a1b2-0000-7000-8000-000000000abc', 0700, true);
        file_put_contents($this->root.'/arbeit/0193a1b2-0000-7000-8000-000000000abc/snapshot.sqlite', 'Klartext');
        $this->assertSame(1, BackupStore::leftovers());

        BackupStore::prune();
        $this->assertSame(1, BackupStore::leftovers(), 'eine laufende Sicherung bleibt unangetastet');

        touch($this->root.'/arbeit/0193a1b2-0000-7000-8000-000000000abc', time() - 7200);
        BackupStore::prune();
        $this->assertSame(0, BackupStore::leftovers());
    }

    public function test_retention_is_capped(): void
    {
        config(['eduksx.backups.retention_days' => 400, 'eduksx.backups.manifest_retention_days' => 4000]);

        $this->assertSame(30, BackupStore::retentionDays());
        $this->assertSame(365, BackupStore::manifestRetentionDays());
    }

    public function test_system_check_reports_age_key_location_and_leftovers(): void
    {
        CarbonImmutable::setTestNow('2026-12-18 12:00:00');
        $checks = fn (): array => array_column(BackupHealth::checks(), 'status', 'name');

        $this->assertSame('warning', $checks()['Letzte Sicherung'], 'keine Sicherung');
        $this->fakeBackup('2026-12-16 02:00:00');
        $this->assertSame('warning', $checks()['Letzte Sicherung'], 'älter als 26 Stunden');
        $this->fakeBackup('2026-12-18 02:00:00');
        $this->assertSame('ok', $checks()['Letzte Sicherung']);

        $this->assertSame('ok', $checks()['Öffentlicher Schlüssel'], 'nicht nötig, solange Erstellen und Download aus sind');
        config(['eduksx.backups.features.create' => true]);
        $this->assertSame('error', $checks()['Öffentlicher Schlüssel']);
        config(['eduksx.backups.public_key' => 'kein-schluessel']);
        $this->assertSame('error', $checks()['Öffentlicher Schlüssel']);
        config(['eduksx.backups.public_key' => BackupCipher::generateKeypair()['public_key']]);
        $this->assertSame('ok', $checks()['Öffentlicher Schlüssel']);

        $this->assertSame('ok', $checks()['Zwischenstände']);
        mkdir($this->root.'/arbeit', 0700, true);
        file_put_contents($this->root.'/arbeit/rest.sqlite', 'x');
        $this->assertSame('warning', $checks()['Zwischenstände']);

        $this->assertSame('ok', $checks()['Ablage']);
        config(['eduksx.backups.path' => public_path('sicherungen')]);
        $this->assertSame('error', $checks()['Ablage']);

        // auf der Systemseite als eingebaute Prüfung «backup»
        config(['eduksx.system.checks' => ['backup']]);
        $this->assertSame('Sicherung', SystemChecks::run()[0]->area);
    }

    public function test_command_lists_without_paths(): void
    {
        $id = $this->fakeBackup('2026-12-18 02:00:00');

        $this->artisan('eduksx:sicherungen')->expectsOutputToContain($id)->doesntExpectOutputToContain($this->root)->assertSuccessful();
    }
}
