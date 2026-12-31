<?php

namespace EduKSX\Core\Tests\Feature\System;

use EduKSX\Core\System\EnvironmentOverview;
use EduKSX\Core\System\SystemCheck;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\System\SystemOverview;
use EduKSX\Core\System\UpdateCheck;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/** Systemseite der Administration (#93). Nur erfundene Werte. */
final class SystemOverviewTest extends TestCase
{
    /** @var array<string, string|false> vorherige Werte der Umgebung */
    private array $env = [];

    protected function tearDown(): void
    {
        SystemChecks::forget();
        UpdateCheck::forget();
        foreach ($this->env as $name => $before) {
            putenv($before === false ? $name : "{$name}={$before}");
        }
        parent::tearDown();
    }

    private function env(string $name, string $value): void
    {
        if (! array_key_exists($name, $this->env)) {
            $this->env[$name] = getenv($name);
        }
        putenv("{$name}={$value}");
    }

    /** @param  list<SystemCheck>  $checks */
    private function find(array $checks, string $name): SystemCheck
    {
        foreach ($checks as $check) {
            if ($check->name === $name) {
                return $check;
            }
        }
        $this->fail("Prüfung «{$name}» fehlt");
    }

    public function test_status_nur_ok_warnung_fehler(): void
    {
        $this->assertSame(['area' => 'A', 'name' => 'B', 'status' => 'warning', 'hint' => 'C'], SystemCheck::warning('A', 'B', 'C')->toArray());
        $this->expectException(InvalidArgumentException::class);
        new SystemCheck('A', 'B', 'degraded');
    }

    public function test_eingebaute_pruefungen_im_betrieb(): void
    {
        config(['eduksx.system.checks' => ['app_key', 'debug', 'url', 'secure_cookies', 'storage', 'queue']]);
        config(['app.env' => 'production', 'app.key' => '', 'app.debug' => true, 'app.url' => 'http://modul.example', 'session.secure' => false, 'queue.default' => 'sync']);

        $checks = SystemChecks::run();

        $this->assertSame(SystemCheck::ERROR, $this->find($checks, 'Schlüssel (APP_KEY)')->status);
        $this->assertSame(SystemCheck::ERROR, $this->find($checks, 'Fehleranzeige (APP_DEBUG)')->status);
        $this->assertSame(SystemCheck::ERROR, $this->find($checks, 'Adresse (APP_URL)')->status);
        $this->assertSame(SystemCheck::ERROR, $this->find($checks, 'Sichere Cookies (SESSION_SECURE_COOKIE)')->status);
        $this->assertSame(SystemCheck::WARNING, $this->find($checks, 'Warteschlange (QUEUE_CONNECTION)')->status);
        $this->assertTrue(SystemChecks::hasErrors($checks));

        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32)), 'app.debug' => false, 'app.url' => 'https://modul.example', 'session.secure' => true, 'queue.default' => 'database']);
        $checks = SystemChecks::run();
        $this->assertFalse(SystemChecks::hasErrors($checks));
        $this->assertSame('modul.example', $this->find($checks, 'Adresse (APP_URL)')->hint);
    }

    public function test_datenbank_und_health(): void
    {
        config(['eduksx.system.checks' => ['database', 'health'], 'eduksx.health.checks' => ['database']]);

        $checks = SystemChecks::run();

        $this->assertSame(SystemCheck::OK, $this->find($checks, 'Datenbank erreichbar')->status);
        $this->assertSame('Bereitschaft (/health)', $this->find($checks, 'database')->area);
    }

    public function test_eigene_pruefung_und_fehler_ohne_ausnahmetext(): void
    {
        config(['eduksx.system.checks' => []]);
        Log::spy();
        SystemChecks::register('suchindex', fn () => SystemCheck::ok('Daten', 'Suchindex', 'zuletzt heute'));
        SystemChecks::register('kaputt', fn () => throw new RuntimeException('geheim@schule.example'));

        $checks = SystemChecks::run();

        $this->assertCount(2, $checks);
        $this->assertSame('zuletzt heute', $checks[0]->hint);
        $this->assertSame(SystemCheck::ERROR, $checks[1]->status);
        $this->assertStringNotContainsString('schule.example', $checks[1]->hint);
        Log::shouldHaveReceived('warning')->with('eduksx.system.check_failed', ['check' => 'kaputt', 'exception' => RuntimeException::class]);
    }

    public function test_unbekannte_eingebaute_pruefung_erscheint_als_fehler(): void
    {
        config(['eduksx.system.checks' => ['gibtsnicht']]);

        $checks = SystemChecks::run();

        $this->assertSame([['area' => 'Prüfungen', 'name' => 'gibtsnicht', 'status' => 'error', 'hint' => 'Prüfung fehlgeschlagen; Einzelheiten im Protokoll.']], array_map(fn (SystemCheck $c): array => $c->toArray(), $checks));
    }

    public function test_update_fehlschlag_nur_kurz_gemerkt(): void
    {
        config(['eduksx.system.update_check' => true, 'eduksx.system.update_repo' => 'beispiel/modul']);
        Http::fake(['api.github.com/*' => Http::sequence()->pushStatus(503)->push(['tag_name' => 'v9.0.0'])]);

        $this->assertNull(UpdateCheck::latest());
        $this->assertNull(UpdateCheck::latest());
        $this->travel(16)->minutes();
        $this->assertSame('9.0.0', UpdateCheck::latest());
        Http::assertSentCount(2);
    }

    public function test_eingebauter_name_nicht_ueberschreibbar(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SystemChecks::register('database', fn () => []);
    }

    public function test_umgebung_zeigt_keine_geheimnisse(): void
    {
        $this->env('DB_PASSWORD', 'streng-geheim');
        $this->env('DB_HOST', 'db.example');
        $this->env('MAIL_PASSWORD_FILE', '/run/secrets/mail');
        $this->env('DEMO_API_KEY', 'auch-geheim');
        $this->env('DEMO_DB_URL', 'pgsql://nutzer:geheimwort@db.example/demo');
        $this->env('MAIL_PASSWORD', '');
        config(['eduksx.system.environment' => [['DEMO_API_KEY', 'Demo', false, 'vom Modul falsch als offen markiert'], ['DEMO_DB_URL', 'Demo', false, 'Adresse']]]);

        $items = array_column(EnvironmentOverview::items(), null, 'name');

        $this->assertSame(['set' => true, 'value' => null], array_intersect_key($items['DB_PASSWORD'], ['set' => 0, 'value' => 0]));
        $this->assertSame('db.example', $items['DB_HOST']['value']);
        $this->assertTrue($items['MAIL_PASSWORD']['from_file']);
        $this->assertNull($items['MAIL_PASSWORD']['value']);
        $this->assertTrue($items['DEMO_API_KEY']['secret']);
        $this->assertNull($items['DEMO_API_KEY']['value']);
        $this->assertSame('pgsql://***@db.example/demo', $items['DEMO_DB_URL']['value']);
        $this->assertStringNotContainsString('geheim', (string) json_encode($items));
        $this->assertStringNotContainsString('/run/secrets', (string) json_encode($items));
    }

    public function test_adressen_nie_mit_zugangsdaten(): void
    {
        $cases = [
            // Wert, Anzeige (null = ganz verborgen)
            ['https://schule.example/pfad', 'https://schule.example/pfad'],
            ['redis://127.0.0.1:6379', 'redis://127.0.0.1:6379'],
            ['http://[::1]:8080/', 'http://[::1]:8080/'],
            ['sqlite:///data/demo.sqlite', 'sqlite:///data/demo.sqlite'],
            ['info@schule.example', 'info@schule.example'],
            ['redis://user:geheim@db.example:6379/0', 'redis://***@db.example:6379/0'],
            ['https://db.example/x?token=geheim&geheim#geheim', 'https://db.example/x?token=***&***#***'],
            ['https://a.example,https://user:geheim@b.example', 'https://a.example,https://***@b.example'],
            ['redis://user:ab/geheim@db.example', null],
            ['redis://user:12/geheim@db.example', null],
            ['redis://user:ab?geheim@db.example', null],
            ['redis://user:ab#geheim@db.example', null],
            ['redis://user:ab@geheim@db.example', null],
            ['redis://user:ab geheim@db.example', null],
            ['redis://user:ab,geheim@db.example', null],
            ['user:geheim@db.example', null],
            ['redis://user:'.str_repeat('geheim', 40).'@db.example', 'redis://***@db.example'],
        ];
        config(['eduksx.system.environment' => [['DEMO_ADDRESS', 'Demo', false, 'Adresse']]]);

        foreach ($cases as [$value, $shown]) {
            $this->env('DEMO_ADDRESS', $value);
            $item = array_column(EnvironmentOverview::items(), null, 'name')['DEMO_ADDRESS'];

            $this->assertSame($shown, $item['value'], $value);
            $this->assertSame($shown === null, $item['secret'], $value);
            $this->assertTrue($item['set']);
            $this->assertStringNotContainsString('geheim', (string) json_encode($item));
        }
    }

    public function test_update_aus_ohne_repository(): void
    {
        Http::preventStrayRequests();

        $this->assertFalse(UpdateCheck::enabled());
        $this->assertNull(UpdateCheck::latest());

        config(['eduksx.system.update_repo' => 'beispiel/modul']);
        $this->assertFalse(UpdateCheck::enabled(), 'Opt-in: ohne EDUKSX_UPDATE_CHECK=true aus');
    }

    public function test_update_mit_repository_einmal_taeglich(): void
    {
        config(['eduksx.system.update_check' => true, 'eduksx.system.update_repo' => 'beispiel/modul', 'eduksx.version' => '1.2.3']);
        Http::fake(['api.github.com/repos/beispiel/modul/releases/latest' => Http::response(['tag_name' => 'v1.3.0'])]);

        $status = UpdateCheck::status();
        UpdateCheck::status();

        $this->assertSame(['enabled' => true, 'installed' => '1.2.3', 'latest' => '1.3.0', 'newer' => true, 'kind' => 'minor', 'url' => 'https://github.com/beispiel/modul/releases/tag/v1.3.0'], $status);
        Http::assertSentCount(1);
        $this->assertSame('major', UpdateCheck::kind('1.2.3', '2.0.0'));
        $this->assertSame('patch', UpdateCheck::kind('1.2.3', '1.2.4'));

        config(['eduksx.system.update_check' => false]);
        $this->assertFalse(UpdateCheck::enabled());
    }

    public function test_uebersicht(): void
    {
        config(['eduksx.system.checks' => ['app_key'], 'app.env' => 'local']);

        $overview = SystemOverview::toArray();

        $this->assertSame('demo', $overview['module']);
        $this->assertSame('dev', SystemOverview::stage());
        $this->assertSame('Schlüssel (APP_KEY)', $overview['checks'][0]['name']);
        $this->assertArrayHasKey('environment', $overview);
        $this->assertFalse($overview['update']['enabled']);

        config(['app.env' => 'production']);
        $this->assertSame('prod', SystemOverview::stage());
        config(['app.env' => 'staging']);
        $this->assertSame('test', SystemOverview::stage());
    }
}
