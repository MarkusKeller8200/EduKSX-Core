<?php

namespace EduKSX\Core\Tests\Feature\Backup;

use EduKSX\Core\Backup\BackupCipher;
use EduKSX\Core\Backup\BackupDownload;
use EduKSX\Core\Backup\BackupStore;
use EduKSX\Core\Backup\BackupWriter;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/** Download nur für den Umzug, einmaliger Link, Kopie nach dem Versand gelöscht (KONZEPT-DATENSICHERUNG SI10–SI14; #280). */
final class BackupDownloadTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '0193a1b2-0000-7000-8000-00000000b001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000b002';

    /** @var array{public_key: string, keypair: string} */
    private static array $keys;

    private string $root;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        self::$keys ??= BackupCipher::generateKeypair();
        $this->root = sys_get_temp_dir().'/eduksx-download-'.bin2hex(random_bytes(4));
        $app['config']->set('eduksx.backups.path', $this->root.'/core');
        $app['config']->set('eduksx.backups.work_path', $this->root.'/arbeit');
        $app['config']->set('eduksx.backups.public_key', self::$keys['public_key']);
        $app['config']->set('eduksx.backups.routes', true);
        $app['config']->set('eduksx.backups.middleware', []);
        $app['config']->set('eduksx.backups.download_middleware', []);
        $app['config']->set('eduksx.backups.features.download', $this->name() !== 'test_switched_off_answers_404');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
    }

    protected function tearDown(): void
    {
        $root = $this->root;
        parent::tearDown();
        BackupStore::remove($root);
    }

    private function backupId(): string
    {
        return (string) BackupWriter::create('manual', new Actor('user', self::ADMIN))['id'];
    }

    /**
     * @param  array<string, string>  $input
     * @return array<string, string>
     */
    private function order(string $id, string $as = self::ADMIN, array $input = ['purpose' => 'move', 'case_number' => 'Umzug 2026-17']): array
    {
        $this->actingAs(new GenericUser(['id' => $as]));

        return $this->postJson("/admin/sicherungen/{$id}/download", $input)->json();
    }

    public function test_switched_off_answers_404(): void
    {
        $id = $this->backupId();
        $this->actingAs(new GenericUser(['id' => self::ADMIN]));

        $this->postJson("/admin/sicherungen/{$id}/download", ['purpose' => 'move', 'case_number' => 'U-1'])->assertNotFound();
        $this->get('/admin/sicherungen/download/'.str_repeat('a', 43))->assertNotFound();
    }

    public function test_link_works_once_and_the_copy_is_gone_afterwards(): void
    {
        $id = $this->backupId();
        $original = (string) file_get_contents((string) BackupStore::file($id));

        $answer = $this->order($id);
        $this->assertArrayHasKey('url', $answer);

        $response = $this->get($answer['url']);
        $response->assertOk();
        $response->assertHeader('Cache-Control');
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertSame($original, $response->streamedContent());
        $this->assertSame([], array_values(array_diff(scandir(BackupStore::directory().'/'.BackupDownload::FOLDER) ?: [], ['.', '..'])), 'Kopie gelöscht');
        $this->assertTrue(DB::table('security_events')->where('action', 'backup.downloaded')->where('result', 'ok')->exists());
        $this->assertTrue(DB::table('security_events')->where('action', 'backup.download_requested')->where('reason', 'Umzug 2026-17')->exists());

        $this->get($answer['url'])->assertNotFound();
        $this->assertTrue(DB::table('security_events')->where('action', 'backup.downloaded')->where('result', 'denied')->exists());
        $this->assertNotNull(BackupStore::file($id), 'die Sicherung selbst bleibt');
    }

    public function test_purpose_and_case_number_are_required(): void
    {
        $id = $this->backupId();

        $this->actingAs(new GenericUser(['id' => self::ADMIN]));
        $this->postJson("/admin/sicherungen/{$id}/download", ['purpose' => 'export', 'case_number' => 'U-1'])->assertStatus(422)->assertJson(['rule' => 'purpose']);
        $this->postJson("/admin/sicherungen/{$id}/download", ['purpose' => 'move', 'case_number' => 'max@example.ch'])->assertStatus(422)->assertJson(['rule' => 'reason']);
        $this->postJson("/admin/sicherungen/{$id}/download", ['purpose' => 'move'])->assertStatus(422);
        $this->postJson('/admin/sicherungen/0193a1b2-0000-7000-8000-00000000ffff/download', ['purpose' => 'move', 'case_number' => 'U-1'])->assertNotFound();
        $this->assertSame(4, DB::table('security_events')->where('action', 'backup.download_requested')->where('result', 'denied')->count());
    }

    public function test_link_is_personal_and_expires(): void
    {
        $id = $this->backupId();
        $answer = $this->order($id);

        $this->actingAs(new GenericUser(['id' => self::OTHER]));
        $this->get($answer['url'])->assertNotFound();

        $again = $this->order($id);
        $this->travel(61)->minutes();
        $this->get($again['url'])->assertNotFound();
    }

    public function test_limit_per_day(): void
    {
        config(['eduksx.backups.download_limit' => 1]);
        $id = $this->backupId();
        $this->order($id);

        $this->actingAs(new GenericUser(['id' => self::ADMIN]));
        $this->postJson("/admin/sicherungen/{$id}/download", ['purpose' => 'move', 'case_number' => 'U-2'])->assertStatus(429)->assertJson(['rule' => 'limit']);
    }

    public function test_unclaimed_copies_are_pruned_after_an_hour(): void
    {
        $id = $this->backupId();
        $this->order($id);
        $folder = BackupStore::directory().'/'.BackupDownload::FOLDER;
        foreach (array_diff(scandir($folder) ?: [], ['.', '..']) as $name) {
            touch($folder.'/'.$name, time() - 7200);
        }

        BackupStore::prune();

        $this->assertSame([], array_values(array_diff(scandir($folder) ?: [], ['.', '..'])));
        $this->assertNotNull(BackupStore::file($id));
    }
}
