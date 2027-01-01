<?php

namespace EduKSX\Core\Tests\Feature\Mail;

use EduKSX\Core\Mail\MailConnection;
use EduKSX\Core\Mail\MailDelivery;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/** Gibt der Versandweg Mails hinaus (#667)? */
final class MailDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations(): void
    {
        foreach (['history', 'mail-connections'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function mailers(): iterable
    {
        yield 'SMTP' => ['smtp', true];
        yield 'nur im Arbeitsspeicher' => ['array', false];
        yield 'nur ins Protokoll' => ['log', false];
        yield 'unbekannt' => ['gibt_es_nicht', false];
        yield 'leer' => ['', false];
        yield 'Ausweichweg mit SMTP' => ['ausweichen', true];
        yield 'Ausweichweg ohne Versand' => ['nirgends', false];
        yield 'Ausweichweg auf sich selbst' => ['kreis', false];
    }

    #[DataProvider('mailers')]
    public function test_mailer(string $mailer, bool $sends): void
    {
        config(['mail.default' => $mailer, 'mail.mailers.ausweichen' => ['transport' => 'failover', 'mailers' => ['log', 'smtp']],
            'mail.mailers.nirgends' => ['transport' => 'roundrobin', 'mailers' => ['log', 'array']], 'mail.mailers.kreis' => ['transport' => 'failover', 'mailers' => ['kreis']]]);

        $this->assertSame($sends, MailDelivery::sends());
        $this->assertSame($sends, MailDelivery::reaches('betrieb@schule.example'));
    }

    public function test_connection_from_the_administration(): void
    {
        $connection = new MailConnection;
        $connection->forceFill(['name' => 'Test', 'provider' => 'log', 'from_address' => 'absender@schule.example', 'is_active' => true])->save();
        config(['mail.default' => 'verwaltet', 'mail.mailers.verwaltet' => ['transport' => 'eduksx', 'connection' => $connection->id]]);
        $this->assertFalse(MailDelivery::sends());
        $connection->forceFill(['provider' => 'smtp'])->save();
        $this->assertTrue(MailDelivery::sends());
        Schema::drop('mail_connections');   // gestörte Datenbank: kein Abbruch
        $this->assertFalse(MailDelivery::sends());
    }

    public function test_redirect_without_target(): void
    {
        config(['mail.default' => 'smtp', 'eduksx.mail_redirect.enabled' => true, 'eduksx.mail_redirect.to' => null]);
        $this->assertFalse(MailDelivery::reaches('betrieb@schule.ch'));
        config(['eduksx.mail_redirect.to' => 'test@schule.example']);
        $this->assertTrue(MailDelivery::reaches('betrieb@schule.ch'));
    }
}
