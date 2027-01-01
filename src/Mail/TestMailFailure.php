<?php

namespace EduKSX\Core\Mail;

use EduKSX\Core\Mail\Transport\AuthenticationFailed;
use EduKSX\Core\Mail\Transport\SendRejected;
use EduKSX\Core\Mail\Transport\SmtpHostRefused;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * Grund einer gescheiterten Testmail (#598): verständlicher, fester Text für die Administration, gleich für SMTP, Microsoft 365 und
 * Google. Die Rohmeldung des Servers dient nur zum Einordnen. Sie kann Adressen, Benutzernamen oder Teile der Mail enthalten und steht
 * darum weder in der Antwort noch in einem Protokoll.
 *
 * @api
 */
enum TestMailFailure: string
{
    /** Server nicht gefunden, nicht erreichbar, nicht erlaubt oder er antwortet nicht. */
    case Connection = 'connection';

    /** Verschlüsselung passt nicht zum Port, oder das Zertifikat ist ungültig. */
    case Encryption = 'encryption';

    /** Anmeldung abgelehnt. */
    case SignIn = 'sign_in';

    /** Anmeldung gelungen, aber Absender oder Empfänger abgelehnt. */
    case Address = 'address';

    case Unknown = 'unknown';

    /** Fester Text zum Grund; bei Microsoft 365 und Google nennt er die Angaben, die es dort gibt. */
    public function text(?string $provider = null): string
    {
        $service = in_array($provider, ['microsoft', 'google'], true);

        return match ($this) {
            self::Connection => $service
                ? 'Der Dienst ist nicht erreichbar oder gestört. Bitte später nochmals versuchen.'
                : 'Der Server ist nicht erreichbar. Bitte Server und Port prüfen.',
            self::Encryption => $service
                ? 'Die verschlüsselte Verbindung zum Dienst kam nicht zustande. Bitte den Betrieb informieren.'
                : 'Die Verschlüsselung passt nicht zum Port (465: SSL/TLS, 587: STARTTLS), oder das Zertifikat des Servers ist ungültig.',
            self::SignIn => match ($provider) {
                'microsoft' => 'Die Anmeldung beim Dienst wurde abgelehnt. Bitte Mandant, Client-ID und Client-Secret prüfen.',
                'google' => 'Die Anmeldung beim Dienst wurde abgelehnt. Bitte den Schlüssel des Dienstkontos, die Delegation und den Absender prüfen.',
                default => 'Die Anmeldung wurde abgelehnt. Bitte Benutzername und Passwort prüfen und ob das Postfach die Anmeldung über SMTP erlaubt.',
            },
            self::Address => $service
                ? 'Der Dienst hat den Versand abgelehnt. Bitte Absender, Empfänger und die Berechtigung zum Senden prüfen.'
                : 'Der Server hat Absender oder Empfänger abgelehnt. Bitte beide Adressen prüfen und ob das Postfach mit diesem Absender senden darf.',
            self::Unknown => 'Der Grund ist nicht bekannt. Bitte die Angaben prüfen.',
        };
    }

    /** Fehler des Versands einordnen. */
    public static function of(Throwable $e): self
    {
        if ($e instanceof SmtpHostRefused) {
            return self::Connection;
        }
        if ($e instanceof AuthenticationFailed || $e instanceof SendRejected) {
            // «Microsoft Graph: HTTP 503»: Störung beim Dienst, die Angaben stimmen vielleicht
            return preg_match('/: HTTP (?:5\d\d|429)\b/', $e->getMessage()) === 1 ? self::Connection : ($e instanceof SendRejected ? self::Address : self::SignIn);
        }
        // Angaben in Anführungszeichen (Server, Benutzername) und «ssl://» stehen auch in Meldungen zu anderen Gründen
        $raw = strtolower($e->getMessage());
        $text = (string) preg_replace(['/"[^"]*"/', '~\b(?:ssl|tls|https?)://\S*~'], '', $raw);
        $has = fn (string ...$needles): bool => array_any($needles, fn (string $needle): bool => str_contains($text, $needle));
        $code = (int) $e->getCode();

        return match (true) {
            $has('failed to authenticate', 'authenticator supported') => self::SignIn,
            $has('ssl', 'tls', 'certificate', 'crypto', 'handshake') => self::Encryption,
            $e instanceof ConnectionException, $has('could not be established', 'timed out', 'closed unexpectedly', 'unable to read', 'unable to write') => self::Connection,
            // 530 und 454 stehen für beides: ohne Verschlüsselung oder ohne Anmeldung
            in_array($code, [454, 530], true) => str_contains($raw, 'tls') ? self::Encryption : self::SignIn,
            in_array($code, [534, 535, 538], true) => self::SignIn,
            $code === 421 => self::Connection,
            $code >= 450 && $code <= 599 => self::Address,
            default => self::Unknown,
        };
    }
}
