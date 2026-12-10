<?php

namespace EduKSX\Core\Tests\Integration\Mail;

use EduKSX\Core\Mail\MailLog;
use EduKSX\Core\Tests\Integration\IntegrationTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

/** Gemeinsame Einrichtung der Mail-Integrationstests (#99): Tabellen, Schlüssel, Test-CA, Zwischenspeicher. */
abstract class MailIntegrationTestCase extends IntegrationTestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/history');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/mail');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/mail-connections');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('app.name', 'Demo');
        $app['config']->set('mail.default', 'array');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('eduksx.mail.smtp_ca_file', self::caFile());
        // Testdienste laufen lokal: interne Adresse und ihre Ports erlauben (#117)
        $app['config']->set('eduksx.mail.smtp_private_hosts', true);
        $app['config']->set('eduksx.mail.smtp_ports', [self::smtpPort(), self::smtpsPort()]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        MailLog::flush();
        app()->forgetInstance('eduksx.mail.applied');
    }
}
