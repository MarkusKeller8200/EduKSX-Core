<?php

namespace EduKSX\Core\Tests;

use EduKSX\Core\CoreServiceProvider;
use EduKSX\Core\Http\Problem;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Testing\PendingCommand;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Testumgebung: Modul «demo»; Datenbank SQLite im Speicher oder – mit DB_CONNECTION=pgsql – PostgreSQL wie in der CI.
 */
abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [CoreServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('eduksx.module', 'demo');
        $app['config']->set('app.debug', false);
        // wie jede eingerichtete Anwendung: Drosselung und Verschlüsselung brauchen den App-Schlüssel (#309)
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('t', 32)));
        // Umleitung der Mails (#648) ist auf test von selbst ein; hier prüfen sie eigene Tests (MailRedirectTest), der Rest sendet unverändert
        $app['config']->set('eduksx.mail_redirect.enabled', false);
        $driver = env('DB_CONNECTION', 'sqlite');
        if ($driver === 'pgsql') {
            $app['config']->set('database.default', 'pgsql');
            $app['config']->set('database.connections.pgsql', [
                'driver' => 'pgsql',
                'host' => env('DB_HOST', '127.0.0.1'),
                'port' => env('DB_PORT', '5432'),
                'database' => env('DB_DATABASE', 'core_test'),
                'username' => env('DB_USERNAME', 'core'),
                'password' => env('DB_PASSWORD', 'core'),
                'charset' => 'utf8',
                'prefix' => '',
                'search_path' => 'public',
            ]);
        } else {
            $app['config']->set('database.default', 'sqlite');
            $app['config']->set('database.connections.sqlite', [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ]);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Problem::register(new Exceptions($this->app->make(ExceptionHandler::class)));
    }

    /**
     * Heikler Befehl mit zwei Personen (#555): beantragen mit «ab», dann die Bestätigung mit «cd» zum Prüfen zurückgeben.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function twoPeople(string $command, array $arguments): PendingCommand
    {
        $request = $this->artisan($command, ['--kuerzel' => 'ab'] + $arguments);
        $this->assertInstanceOf(PendingCommand::class, $request);
        $request->expectsOutputToContain('Beantragt')->assertSuccessful()->run();
        $confirm = $this->artisan($command, ['--kuerzel' => 'cd', '--bestaetigen' => true] + $arguments);
        $this->assertInstanceOf(PendingCommand::class, $confirm);

        return $confirm;
    }
}
