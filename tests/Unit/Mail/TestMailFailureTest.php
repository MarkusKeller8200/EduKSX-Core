<?php

namespace EduKSX\Core\Tests\Unit\Mail;

use EduKSX\Core\Mail\TestMailFailure;
use EduKSX\Core\Mail\Transport\AuthenticationFailed;
use EduKSX\Core\Mail\Transport\SendRejected;
use EduKSX\Core\Mail\Transport\SmtpHostRefused;
use Illuminate\Http\Client\ConnectionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Throwable;

/** Grund einer gescheiterten Testmail (#598), mit den Meldungen von Symfony Mailer. Nur erfundene Adressen. */
final class TestMailFailureTest extends TestCase
{
    /** @return array<string, array{Throwable, TestMailFailure}> */
    public static function failures(): array
    {
        $refused = 'Connection could not be established with host "ssl://203.0.114.10:465": stream_socket_client(): Unable to connect to ssl://203.0.114.10:465 (Connection refused)';

        return [
            'Server nicht erlaubt' => [new SmtpHostRefused('…'), TestMailFailure::Connection],
            'abgewiesen trotz ssl://' => [new TransportException($refused), TestMailFailure::Connection],
            'Zeitüberschreitung' => [new TransportException('Connection to "tls-mail.example:587" timed out.'), TestMailFailure::Connection],
            'getrennt' => [new TransportException('Connection to "203.0.114.10:25" has been closed unexpectedly.'), TestMailFailure::Connection],
            'überlastet' => [new UnexpectedResponseException('Expected response code "220" but got code "421".', 421), TestMailFailure::Connection],
            'Dienst nicht erreichbar' => [new ConnectionException('cURL error 6: Could not resolve host: graph.microsoft.com'), TestMailFailure::Connection],
            'Dienst gestört' => [new SendRejected('Microsoft Graph: HTTP 503'), TestMailFailure::Connection],
            'Anmeldedienst gedrosselt' => [new AuthenticationFailed('Microsoft Entra ID: HTTP 429'), TestMailFailure::Connection],
            'Zertifikat' => [new TransportException('Connection could not be established with host "ssl://203.0.114.10:465": stream_socket_client(): SSL operation failed with code 1. certificate verify failed'), TestMailFailure::Encryption],
            'kein STARTTLS' => [new TransportException('TLS required but neither TLS or STARTTLS are in use.'), TestMailFailure::Encryption],
            'STARTTLS verlangt' => [new UnexpectedResponseException('Expected response code "250" but got code "530", with message "530 5.7.0 Must issue a STARTTLS command first".', 530), TestMailFailure::Encryption],
            'cURL mit Zertifikat' => [new ConnectionException('cURL error 60: SSL certificate problem'), TestMailFailure::Encryption],
            'falsches Passwort' => [new TransportException('Failed to authenticate on SMTP server with username "tls@schule.example" using the following authenticators: "LOGIN".', 535), TestMailFailure::SignIn],
            'Anmeldung nicht möglich' => [new TransportException('Failed to find an authenticator supported by the SMTP server, which currently supports: "XOAUTH2".', 504), TestMailFailure::SignIn],
            'Anmeldung verlangt' => [new UnexpectedResponseException('Expected response code "250" but got code "530", with message "530 Authentication required".', 530), TestMailFailure::SignIn],
            'Client-Secret' => [new AuthenticationFailed('Microsoft Entra ID: HTTP 401 invalid_client'), TestMailFailure::SignIn],
            'Empfänger' => [new UnexpectedResponseException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 tls@schule.example unknown".', 550), TestMailFailure::Address],
            'Berechtigung' => [new SendRejected('Microsoft Graph: HTTP 403 ErrorAccessDenied'), TestMailFailure::Address],
            'anderes' => [new RuntimeException('etwas'), TestMailFailure::Unknown],
        ];
    }

    #[DataProvider('failures')]
    public function test_grund_ohne_rohmeldung(Throwable $e, TestMailFailure $expected): void
    {
        $this->assertSame($expected, TestMailFailure::of($e));
        foreach (['smtp', 'microsoft', 'google', null] as $provider) {
            $text = TestMailFailure::of($e)->text($provider);
            $this->assertStringNotContainsString('@', $text);
            $this->assertStringNotContainsString('203.0', $text);
        }
    }

    public function test_text_nennt_was_zu_pruefen_ist(): void
    {
        $this->assertStringContainsString('Anmeldung', TestMailFailure::SignIn->text('smtp'));
        $this->assertStringContainsString('Client-Secret', TestMailFailure::SignIn->text('microsoft'));
        $this->assertStringContainsString('Delegation', TestMailFailure::SignIn->text('google'));
        $this->assertStringContainsString('Server und Port', TestMailFailure::Connection->text('smtp'));
        $this->assertStringContainsString('Dienst', TestMailFailure::Connection->text('google'));
    }
}
