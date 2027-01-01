<?php

namespace EduKSX\Core\Tests\Feature\System;

use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\System\UpdateCheck;
use EduKSX\Core\System\UpdateJobs;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Update aus der Administration anstossen (#98), nur beim Selbst-Hosting. */
final class UpdateJobsTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = '0193a1b2-0000-7000-8000-0000000000b1';

    private string $folder = '';

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'passkeys'] as $area) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$area);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/update-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        config(['eduksx.system.update_jobs' => true, 'eduksx.system.update_jobs_path' => $this->folder, 'eduksx.system.update_check' => true, 'eduksx.system.update_repo' => 'beispiel/modul']);
        Gate::define(UpdateJobs::RIGHT, fn (GenericUser $user): bool => $user->getAuthIdentifier() === self::PERSON);
        $this->latest($this->version(0, 1));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    private function version(int $major, int $minor): string
    {
        [$a, $b] = array_map(intval(...), explode('.', Module::version()));

        return ($a + $major).'.'.($major > 0 ? 0 : $b + $minor).'.0';
    }

    private function latest(string $version): void
    {
        UpdateCheck::forget();
        Http::swap(new Factory);
        Http::fake(['api.github.com/*' => Http::response(['tag_name' => 'v'.$version])]);
    }

    private function request(string $person = self::PERSON, bool $fresh = true, bool $passkey = false): Request
    {
        $request = Request::create('https://schule.example/system', 'POST');
        $request->setLaravelSession(new Store('sitzung', new ArraySessionHandler(120)));
        $request->setUserResolver(fn (): GenericUser => new GenericUser(['id' => $person]));
        if ($fresh) {
            StepUp::confirmed($request, $passkey);
        }

        return $request;
    }

    private function assertDenied(string $message, callable $step): void
    {
        try {
            $step();
            $this->fail('Erwartet: '.$message);
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function test_ab_werk_aus(): void
    {
        $this->assertFalse((require __DIR__.'/../../../config/eduksx.php')['system']['update_jobs']);
        config(['eduksx.system.update_jobs' => false]);
        $this->assertDenied('gehören zum Betrieb', fn () => UpdateJobs::request($this->request(), $this->version(0, 1)));
        config(['eduksx.system.update_jobs' => true, 'eduksx.system.update_jobs_path' => '/gibt/es/nicht']);
        $this->assertFalse(UpdateJobs::enabled());
        $this->assertNull(UpdateJobs::current());
    }

    public function test_auftrag_mit_recht_frischem_faktor_und_bekannter_version(): void
    {
        $target = $this->version(0, 1);
        $this->assertDenied('fehlt das Recht', fn () => UpdateJobs::request($this->request('0193a1b2-0000-7000-8000-0000000000b2'), $target));
        $this->assertDenied('zweiten Faktor', fn () => UpdateJobs::request($this->request(fresh: false), $target));
        DB::table('auth_passkeys')->insert(['id' => '0193a1b2-0000-7000-8000-0000000000c1', 'account_id' => self::PERSON, 'user_handle' => str_repeat('h', 43), 'credential_id' => str_repeat('c', 43), 'public_key' => str_repeat('k', 90), 'sign_count' => 0,
            'backup_eligible' => false, 'label' => 'Laptop', 'created_on' => now()->toDateString()]);
        $this->assertDenied('mit dem Passkey', fn () => UpdateJobs::request($this->request(), $target));
        foreach ([Module::version(), $this->version(0, 2), '../../etc', 'main'] as $other) {
            $this->assertDenied('nicht zur Verfügung', fn () => UpdateJobs::request($this->request(passkey: true), $other));
        }
        $id = UpdateJobs::request($this->request(passkey: true), $target);
        $job = (array) json_decode((string) file_get_contents("{$this->folder}/auftraege/{$id}.json"), true);
        $this->assertSame([$id, 'update', $target, false], [$job['id'], $job['type'], $job['target_version'], $job['major']]);
        $this->assertArrayNotHasKey('image', $job);
        $this->assertStringNotContainsString(self::PERSON, (string) json_encode($job), 'keine Person im Auftrag');
        $this->assertSame('waiting', UpdateJobs::current()['state'] ?? null);
        $this->assertSame(1, DB::table(SecurityLog::table())->where('action', 'system.update_requested')->where('actor_id', self::PERSON)->count());
        $this->assertDenied('schon beauftragt', fn () => UpdateJobs::request($this->request(passkey: true), $target));
        UpdateJobs::cancel($this->request(passkey: true), $id);
        $this->assertNull(UpdateJobs::current());
    }

    public function test_hauptversion_nur_mit_eigener_bestaetigung(): void
    {
        $this->latest($target = $this->version(1, 0));
        $this->assertDenied('Hauptversion', fn () => UpdateJobs::request($this->request(), $target));
        $this->assertNotSame('', UpdateJobs::request($this->request(), $target, major: true));
    }

    public function test_stand_kommt_vom_update_dienst(): void
    {
        $id = UpdateJobs::request($this->request(), $target = $this->version(0, 1));
        mkdir($this->folder.'/stand');
        foreach (['running' => 'running', 'rolled_back' => 'rolled_back', '<b>x</b>' => 'waiting'] as $state => $expected) {
            file_put_contents("{$this->folder}/stand/{$id}.json", json_encode(['id' => $id, 'state' => $state]));
            $this->assertSame($expected, UpdateJobs::current()['state'] ?? null);
        }
        $this->travel(25)->hours();
        file_put_contents("{$this->folder}/stand/{$id}.json", json_encode(['id' => $id, 'state' => 'running']));
        $this->assertSame('running', UpdateJobs::current()['state'] ?? null);
        $this->travel(24)->hours();
        $this->assertSame('failed', UpdateJobs::current()['state'] ?? null, 'hängt: sperrt nicht auf Dauer');
        unlink("{$this->folder}/stand/{$id}.json");
        $this->assertSame('expired', UpdateJobs::current()['state'] ?? null);
        $this->assertDenied('nicht mehr zurückziehen', fn () => UpdateJobs::cancel($this->request(), $id));
        $this->assertNotSame($id, UpdateJobs::request($this->request(), $target), 'neuer Auftrag nach dem Verfall');
    }

    public function test_ohne_nachweis_kein_auftrag(): void
    {
        $this->app['db']->connection()->beforeExecuting(function (string $query): void {
            if (str_starts_with($query, 'insert into "'.SecurityLog::table())) {
                throw new RuntimeException('Protokoll voll');
            }
        });
        try {
            UpdateJobs::request($this->request(), $this->version(0, 1));
            $this->fail('ohne Nachweis beauftragt');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Protokoll voll', $e->getMessage());
        }
        $this->assertSame([], glob($this->folder.'/auftraege/*') ?: []);
    }
}
