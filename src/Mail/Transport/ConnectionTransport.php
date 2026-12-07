<?php

namespace EduKSX\Core\Mail\Transport;

use EduKSX\Core\Mail\MailConnection;
use EduKSX\Core\Mail\Signature;
use Illuminate\Mail\Transport\LogTransport;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Transport einer Verbindung (#88–#92): baut den Weg des Anbieters (SMTP, Graph, Gmail-API, Protokoll) aus der
 * gespeicherten Verbindung und hängt vor dem Versand Signatur und Antwortadresse an. Zugangsdaten liest er erst hier.
 */
final class ConnectionTransport implements TransportInterface
{
    private function __construct(private readonly MailConnection $connection, private readonly TransportInterface $inner) {}

    public static function for(MailConnection $connection, LoggerInterface $logger): self
    {
        return new self($connection, self::inner($connection, $logger));
    }

    public static function inner(MailConnection $connection, LoggerInterface $logger): TransportInterface
    {
        return match ($connection->provider) {
            'smtp' => self::smtp($connection),
            'microsoft' => new GraphTransport((string) $connection->tenant_id, (string) $connection->client_id, $connection->secret('client_secret')),
            'google' => new GmailTransport((string) $connection->client_id, $connection->secret('private_key')),
            default => new LogTransport($logger),
        };
    }

    private static function smtp(MailConnection $connection): EsmtpTransport
    {
        // SSL/TLS = verschlüsselt ab Verbindungsaufbau; STARTTLS = Pflicht; keine = auch kein automatisches STARTTLS
        $transport = new EsmtpTransport((string) $connection->host, (int) $connection->port, $connection->encryption === 'tls');
        if ($connection->encryption === 'none') {
            $transport->setAutoTls(false);
        } elseif ($connection->encryption === 'starttls') {
            $transport->setRequireTls(true);
        }
        $caFile = config('eduksx.mail.smtp_ca_file');
        $stream = $transport->getStream();
        if (is_string($caFile) && $caFile !== '' && $stream instanceof SocketStream) {
            $stream->setStreamOptions(['ssl' => ['cafile' => $caFile]] + $stream->getStreamOptions());
        }
        if (($connection->username ?? '') !== '') {
            $transport->setUsername((string) $connection->username);
            $transport->setPassword($connection->secret('password'));
        }

        return $transport;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if ($message instanceof Email) {
            Signature::apply($message, $this->connection);
        }

        return $this->inner->send($message, $envelope);
    }

    public function __toString(): string
    {
        return 'eduksx('.$this->connection->provider.')';
    }
}
