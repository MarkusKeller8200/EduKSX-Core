<?php

namespace EduKSX\Core\Tests\Feature\System;

use EduKSX\Core\Tests\TestCase;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Process\Process;

/** Systemzustand im Testhost (#644). Eigener Prozess: Der Testhost ist eine eigene Anwendung. */
final class TesthostTest extends TestCase
{
    private const ROOT = __DIR__.'/../../..';

    /** @param  array<string, string>  $environment */
    private function answer(string $path, array $environment = []): string
    {
        $process = new Process([PHP_BINARY, 'tests/Testhost/public/index.php'], self::ROOT, ['REQUEST_URI' => $path, 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => '127.0.0.1:8000', 'HTTP_ACCEPT' => 'application/json', 'DB_CONNECTION' => 'sqlite'] + $environment);
        $process->mustRun();

        return $process->getOutput();
    }

    public function test_system_overview_without_values_of_the_environment(): void
    {
        $body = $this->answer('/admin/system-overview', ['MAIL_PASSWORD' => 'geheim-4711', 'DB_HOST' => 'datenbank.intern.example']);
        $page = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['module', 'version', 'core_version', 'stage', 'has_errors', 'checks', 'update'], array_keys($page));
        $this->assertSame('demo', $page['module']);
        $this->assertNotSame([], $page['checks']);
        foreach (['geheim-4711', 'datenbank.intern.example', 'environment', (string) realpath(self::ROOT).'/'] as $value) {
            $this->assertStringNotContainsString($value, $body);
        }
        $this->assertStringContainsString('/admin/system-overview', $this->answer('/'));
    }

    public function test_only_in_the_testhost_and_only_local(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertStringNotContainsString('system-overview', $route->uri());
        }
        foreach ([...glob(self::ROOT.'/routes/*.php') ?: [], self::ROOT.'/src/CoreServiceProvider.php'] as $file) {
            $this->assertStringNotContainsString('system-overview', (string) file_get_contents($file));
        }
        preg_match('/^  testhost:\n(?:(?:    .*)?\n)+/m', (string) file_get_contents(self::ROOT.'/compose.test.yaml'), $service);
        preg_match_all('/^    ports:.*$/m', $service[0] ?? '', $ports);
        $this->assertSame(["    ports: ['127.0.0.1:8000:8000']"], $ports[0]);
    }
}
