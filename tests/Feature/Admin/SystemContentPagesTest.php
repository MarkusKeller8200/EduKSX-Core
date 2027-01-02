<?php

namespace EduKSX\Core\Tests\Feature\Admin;

use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Admin\FailedJobs;
use EduKSX\Core\Mail\MailConnections;
use EduKSX\Core\Mail\MailLog;
use EduKSX\Core\Tests\Fixtures\Admin\DeleteThing;
use EduKSX\Core\Tests\Fixtures\Admin\SendThing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/** Seiten «Sicherungen», «Mail», «Warteschlange» und «Laufzeit» (#680, E3-1 bis E3-8). */
final class SystemContentPagesTest extends ContentPagesTestCase
{
    private string $root;

    protected function areas(): array
    {
        return ['history', 'security', 'mail', 'mail-connections'];
    }

    protected function pages(): array
    {
        return ['backups' => 'backups.read', 'mail' => ['ability' => 'mail.read', 'manage_ability' => 'mail.manage'], 'queue' => ['ability' => 'queue.read', 'manage_ability' => 'queue.manage'], 'runtime' => 'runtime.read'];
    }

    protected function roles(): array
    {
        $read = ['backups.read', 'mail.read', 'queue.read', 'runtime.read'];

        return ['reader' => ['terms.read'], 'viewer' => $read, 'admin' => [...$read, 'mail.manage', 'queue.manage', 'mail_recipients.read']];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->root = sys_get_temp_dir().'/eduksx-pages-'.Str::random(8);
        $app['config']->set([
            'eduksx.backups.path' => $this->root.'/core',
            'eduksx.backups.operation_path' => $this->root.'/betrieb',
            'mail.default' => 'array',
            'queue.default' => 'database',
            'queue.failed' => ['driver' => 'database-uuids', 'database' => $app['config']->get('database.default'), 'table' => 'failed_jobs'],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('failed_jobs', function ($t) {
            $t->id();
            $t->string('uuid')->unique();
            $t->text('connection');
            $t->text('queue');
            $t->longText('payload');
            $t->longText('exception');
            $t->timestamp('failed_at')->useCurrent();
        });
        Schema::create('jobs', function ($t) {
            $t->id();
            $t->string('queue')->index();
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        FailedJobs::reset();
        MailLog::flush();
    }

    protected function tearDown(): void
    {
        FailedJobs::reset();
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function failed(object $job): string
    {
        $uuid = (string) Str::uuid();
        DB::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['uuid' => $uuid, 'displayName' => $job::class, 'job' => 'Illuminate\Queue\CallQueuedHandler@call', 'data' => ['commandName' => $job::class, 'command' => serialize($job)]]),
            'exception' => (string) new RuntimeException('Zustellung an lea.muster@schule.example scheiterte')]);

        return $uuid;
    }

    public function test_reading_and_steps_need_separate_rights(): void
    {
        $this->assertSame([], AdminPages::problems());
        $this->as($this->person(1, 'reader'));
        foreach (array_keys($this->pages()) as $page) {
            $this->page($page)->assertForbidden();
        }
        $this->as($this->person(2, 'viewer'));
        foreach (array_keys($this->pages()) as $page) {
            $this->page($page)->assertOk();
        }
        $this->assertFalse($this->page('queue')->json('queue.can.manage'));
        $this->step('mail', 'test', ['id' => 'x', 'to' => 'a@schule.example'])->assertForbidden();
        $this->step('queue', 'discard', ['id' => 'x'])->assertForbidden();
        $this->assertSame([], AdminPages::steps('backups'));
        $this->assertSame([], AdminPages::steps('runtime'));

        config(['eduksx.admin_pages.pages.mail.manage_ability' => 'queue.read', 'eduksx.admin_pages.pages.queue.manage_ability' => null, 'eduksx.admin_pages.single_organization' => false]);
        $problems = implode(' ', AdminPages::problems());
        $this->assertStringContainsString('Seite «mail»: «queue.read» (manage_ability) braucht ein eigenes Recht', $problems);
        $this->assertStringContainsString('Seite «queue»: Das Recht für die Schritte (manage_ability) fehlt', $problems);
        foreach (['backups', 'mail', 'queue', 'runtime'] as $page) {
            $this->assertStringContainsString("«{$page}» zeigt Angaben zur ganzen Instanz", $problems);
        }
    }

    public function test_backups_show_neither_file_names_nor_paths(): void
    {
        File::ensureDirectoryExists($this->root.'/betrieb');
        File::put($this->root.'/betrieb/schule-musterwil-2027.dump', 'x');
        $response = $this->as($this->person(1, 'viewer'))->page('backups')->assertOk();
        $this->assertSame(['created_at', 'size', 'origin', 'state', 'trigger', 'expires_at'], array_keys($response->json('backups.items.0')));
        $this->assertStringNotContainsString('musterwil', (string) $response->getContent());
        config(['eduksx.backups.features.list' => false]);
        $this->assertSame(['enabled' => false, 'items' => []], $this->page('backups')->json('backups'));
    }

    public function test_mail_masks_recipients_and_limits_test_mails(): void
    {
        $connection = MailConnections::create(['name' => 'Protokoll', 'provider' => 'log', 'from_address' => 'noreply@schule.example']);
        DB::table('mail_log')->insert(['created_at' => now(), 'kind' => 'TestMail', 'recipient' => 'l•••@schule.example', 'status' => 'sent', 'mailer' => 'smtp']);
        $this->as($this->person(1, 'viewer'));
        $response = $this->page('mail')->assertOk();
        $this->assertArrayNotHasKey('an', $response->json('mail.log.versendet.0'));
        $this->assertStringContainsString('eigene oder abgesprochene Adressen', $response->json('mail.test_hint'));
        $this->assertSame(['active'], array_keys($response->json('mail.connections.redirect')));

        $this->as($this->person(2, 'admin'));
        $this->assertSame('l***@schule.example', $this->page('mail')->json('mail.log.versendet.0.an'));
        $this->step('mail', 'test', ['id' => $connection->id, 'to' => 'keine-adresse'])->assertJsonValidationErrors('to');
        for ($n = 2; $n <= 10; $n++) {
            $this->step('mail', 'test', ['id' => $connection->id, 'to' => 'lea.muster@schule.example'])->assertOk();
        }
        $this->step('mail', 'test', ['id' => $connection->id, 'to' => 'lea.muster@schule.example'])->assertJsonValidationErrors('to');
        $this->assertSame(9, DB::table('security_events')->where('action', 'mail.connection_tested')->count());
        $this->assertSame(0, DB::table('security_events')->where('details', 'like', '%muster%')->count());
        $this->step('mail', 'delete', ['id' => $connection->id])->assertOk();
    }

    public function test_mail_log_is_kept_90_days_at_most(): void
    {
        config(['eduksx.mail_log.retention_days' => 365]);
        foreach ([89, 91] as $days) {
            DB::table('mail_log')->insert(['created_at' => now()->subDays($days), 'kind' => 'TestMail', 'recipient' => 'l•••@schule.example', 'status' => 'sent', 'mailer' => 'smtp']);
        }
        $this->assertSame(1, MailLog::prune());
        $this->assertSame(1, DB::table('mail_log')->count());
    }

    public function test_queue_shows_only_kind_time_and_error_class(): void
    {
        $this->failed(new SendThing('lea'));
        $response = $this->as($this->person(1, 'viewer'))->page('queue')->assertOk();
        $item = $response->json('queue.failed.0');
        $this->assertSame(['id', 'kind', 'failed_at', 'error', 'can_retry', 'can_discard'], array_keys($item));
        $this->assertSame(['SendThing', 'RuntimeException', false, false], [$item['kind'], $item['error'], $item['can_retry'], $item['can_discard']]);
        $this->assertStringNotContainsString('lea', (string) $response->getContent());
    }

    public function test_retry_only_reported_kinds_after_the_check_of_the_module(): void
    {
        $this->as($this->person(1, 'admin'));
        $gone = $this->failed(new SendThing('weg'));
        $valid = $this->failed(new SendThing('da'));
        $this->step('queue', 'retry', ['id' => $valid])->assertJsonValidationErrors('id');
        FailedJobs::repeatable(SendThing::class, fn (SendThing $job): bool => $job->thing === 'da');
        $this->step('queue', 'retry', ['id' => $gone])->assertJsonValidationErrors('id');
        $this->step('queue', 'retry', ['id' => $valid])->assertOk();
        $this->step('queue', 'retry', ['id' => $valid])->assertJsonValidationErrors('id');
        $this->assertSame([$gone], DB::table('failed_jobs')->pluck('uuid')->all());
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertSame(1, $this->page('queue')->json('queue.waiting'));
        $entries = DB::table('security_events')->where('action', 'queue.job_retried')->orderBy('id')->get();
        $this->assertSame(['denied', 'denied', 'ok'], $entries->pluck('result')->all());
        $this->assertSame(['kind' => 'SendThing'], json_decode((string) $entries[2]->details, true));
        $this->assertSame(sprintf('0193a1b2-0000-7000-8000-%012d', 1), $entries[2]->actor_id);
    }

    public function test_delete_and_lock_jobs_are_never_discarded(): void
    {
        $this->as($this->person(1, 'admin'));
        $send = $this->failed(new SendThing('da'));
        $delete = $this->failed(new DeleteThing);
        $this->step('queue', 'discard', ['id' => $send])->assertJsonValidationErrors('id');   // das Modul hat sich noch nicht geäussert
        FailedJobs::protect([]);
        $this->step('queue', 'discard', ['id' => $delete])->assertJsonValidationErrors('id');   // zweites Netz: der Name
        $this->step('queue', 'discard', ['id' => $send])->assertOk();
        $send = $this->failed(new SendThing('da'));
        FailedJobs::protect([SendThing::class]);
        $this->step('queue', 'discard', ['id' => $send])->assertJsonValidationErrors('id');
        $this->assertSame(2, DB::table('failed_jobs')->count());
        $this->assertSame(['denied', 'denied', 'ok', 'denied'], DB::table('security_events')->where('action', 'queue.job_discarded')->orderBy('id')->pluck('result')->all());
    }

    public function test_runtime_never_shows_values_of_the_environment(): void
    {
        $database = config('database.default');
        config(['database.connections.'.$database.'.host' => 'db.intern.example', 'queue.connections.database.driver' => 'redis-intern.example']);
        $response = $this->as($this->person(1, 'viewer'))->page('runtime')->assertOk();
        $data = $response->json('runtime');
        $this->assertSame(['versions', 'stage', 'drivers', 'switches', 'migrations'], array_keys($data));
        $this->assertSame([DB::connection()->getDriverName(), 'other'], [$data['drivers']['database'], $data['drivers']['queue']]);
        $this->assertGreaterThan(0, $data['migrations']['applied']);
        $this->assertSame(PHP_VERSION, $data['versions']['php']);
        $this->assertStringNotContainsString('intern', (string) $response->getContent());
    }
}
