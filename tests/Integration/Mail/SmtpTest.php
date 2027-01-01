<?php

namespace EduKSX\Core\Tests\Integration\Mail;

use EduKSX\Core\Mail\MailConnection;
use EduKSX\Core\Mail\MailConnections;
use EduKSX\Core\Mail\TestMailFailure;
use EduKSX\Core\Mail\Transport\SmtpHost;
use EduKSX\Core\Problem\ProblemException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * SMTP gegen Mailpit (#89, #90, #99): alle Verschlüsselungen mit Anmeldung, Testmail und «geprüft», Signatur und
 * Antwortadresse in der empfangenen Mail, Anmeldefehler, nicht vertrauenswürdiges Zertifikat, stummer Server.
 */
final class SmtpTest extends MailIntegrationTestCase
{
    private const PASSWORD = 'test-passwort';

    /** @param  array<string, mixed>  $overrides */
    private function connection(string $encryption, array $overrides = []): MailConnection
    {
        $tls = $encryption === 'tls';

        return MailConnections::create($overrides + [
            'name' => 'Mailpit '.$encryption, 'provider' => 'smtp',
            'host' => $tls ? self::smtpsHost() : self::smtpHost(), 'port' => $tls ? self::smtpsPort() : self::smtpPort(),
            'encryption' => $encryption, 'username' => 'eduksx', 'password' => self::PASSWORD,
            'from_address' => 'schule@example.ch', 'from_name' => 'Schule Beispiel', 'reply_to' => 'sekretariat@example.ch',
            'signature' => "Freundliche Grüsse\nSekretariat", 'signature_format' => 'text',
        ]);
    }

    private function requireMailpit(bool $tls): void
    {
        $this->requireService('Mailpit', self::mailpitApi($tls));
        $this->requireService('SMTP', 'smtp://'.($tls ? self::smtpsHost().':'.self::smtpsPort() : self::smtpHost().':'.self::smtpPort()));
        $this->clearMailpit($tls);
    }

    /** @return array<string, array{string}> */
    public static function encryptions(): array
    {
        return ['keine' => ['none'], 'STARTTLS' => ['starttls'], 'SSL/TLS' => ['tls']];
    }

    #[DataProvider('encryptions')]
    public function test_test_mail_arrives_with_signature_and_reply_to(string $encryption): void
    {
        $tls = $encryption === 'tls';
        $this->requireMailpit($tls);
        $c = $this->connection($encryption);
        $to = "empfang-{$encryption}@example.ch";

        $verified = MailConnections::test($c->id, $to);

        $this->assertNotNull($verified->verified_at);
        $mail = $this->receivedMail($to, $tls);
        $this->assertSame('Testmail – Demo', $mail['Subject']);
        $this->assertSame('schule@example.ch', $mail['From']['Address']);
        $this->assertSame('Schule Beispiel', $mail['From']['Name']);
        $this->assertSame('sekretariat@example.ch', $mail['ReplyTo'][0]['Address']);
        $this->assertStringContainsString("-- \nFreundliche Grüsse\nSekretariat", str_replace("\r\n", "\n", (string) $mail['Text']));
        $this->assertStringContainsString('eduksx-signature', (string) $mail['HTML']);
    }

    public function test_html_signature_arrives_sanitized(): void
    {
        $this->requireMailpit(false);
        $c = $this->connection('starttls', [
            'signature' => '<p><b>Sekretariat</b> <a href="javascript:alert(1)" onclick="x()">Web</a></p><script>alert(1)</script>',
            'signature_format' => 'html',
        ]);

        MailConnections::test($c->id, 'html@example.ch');

        $mail = $this->receivedMail('html@example.ch');
        $this->assertStringContainsString('<b>Sekretariat</b>', (string) $mail['HTML']);
        $this->assertStringNotContainsStringIgnoringCase('script', (string) $mail['HTML']);
        $this->assertStringNotContainsStringIgnoringCase('javascript:', (string) $mail['HTML']);
        $this->assertStringNotContainsString('onclick', (string) $mail['HTML']);
        $this->assertStringContainsString('Sekretariat Web', (string) $mail['Text']);
    }

    #[DataProvider('encryptions')]
    public function test_wrong_password_fails_without_details(string $encryption): void
    {
        $this->requireMailpit($encryption === 'tls');
        $c = $this->connection($encryption, ['password' => 'falsch-123']);

        try {
            MailConnections::test($c->id, 'nie@example.ch');
            $this->fail('Anmeldung mit falschem Passwort muss scheitern.');
        } catch (ProblemException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame([TestMailFailure::SignIn->text('smtp')], $e->errors['to']);
            $this->assertStringNotContainsString('falsch-123', (string) json_encode($e->errors).$e->getMessage());
        }
        $this->assertNull(MailConnections::find($c->id)->verified_at);
    }

    public function test_untrusted_certificate_is_rejected(): void
    {
        $this->requireMailpit(true);
        config()->set('eduksx.mail.smtp_ca_file', null);   // Test-CA nicht bekannt
        $c = $this->connection('tls');

        try {
            MailConnections::test($c->id, 'nie@example.ch');
            $this->fail('Unbekanntes Zertifikat muss scheitern.');
        } catch (ProblemException $e) {
            $this->assertSame([TestMailFailure::Encryption->text('smtp')], $e->errors['to']);
        }
    }

    public function test_silent_server_times_out(): void
    {
        // nimmt Verbindungen an, sendet aber nie die Begrüssung
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($server, $error);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $previous = ini_set('default_socket_timeout', '2');
        config()->set('eduksx.mail.smtp_ports', [...SmtpHost::ports(), $port]);
        $c = $this->connection('none', ['host' => '127.0.0.1', 'port' => $port]);
        $start = microtime(true);
        try {
            MailConnections::test($c->id, 'nie@example.ch');
            $this->fail('Stummer Server muss zu einem Fehler führen.');
        } catch (ProblemException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame([TestMailFailure::Connection->text('smtp')], $e->errors['to']);
        } finally {
            ini_set('default_socket_timeout', (string) $previous);
            fclose($server);
        }
        $this->assertLessThan(15, microtime(true) - $start, 'Zeitlimit greift');
        $this->assertNull(MailConnections::find($c->id)->verified_at);
    }
}
