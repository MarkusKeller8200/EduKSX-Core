<?php

namespace EduKSX\Core\Mail\Transport;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Message;

/**
 * Gemeinsame Grundlage für den Versand über die Schnittstelle eines Anbieters mit OAuth 2.0 (#91, #92): Token
 * verschlüsselt zwischenspeichern, je Verbindung ein Eintrag, den `forget()` beim Ändern und Löschen der Verbindung
 * leert (#117); Mail als MIME übergeben. Bcc fehlt im MIME von Symfony; die
 * Empfänger werden deshalb als Bcc-Kopfzeile ergänzt (der Anbieter entfernt sie vor der Zustellung).
 *
 * @internal
 */
abstract class OAuthTransport extends AbstractTransport
{
    /**
     * Token holen: [access_token, gültig in Sekunden].
     *
     * @return array{0: string, 1: int}
     */
    abstract protected function requestToken(): array;

    /** Eindeutiger Schlüssel für den Zwischenspeicher (ohne Geheimnis im Klartext). */
    abstract protected function tokenCacheKey(): string;

    private ?string $connectionId = null;

    /** Token unter der Verbindung ablegen, damit `forget()` ihn beim Ändern oder Löschen leeren kann (#117). */
    public function forConnection(string $connectionId): static
    {
        $this->connectionId = $connectionId;

        return $this;
    }

    /** Zwischengespeicherten Token einer Verbindung verwerfen (Ändern, Löschen, #117). */
    public static function forget(string $connectionId): void
    {
        Cache::forget(self::CACHE_PREFIX.$connectionId);
    }

    private const CACHE_PREFIX = 'eduksx:mail-token:';

    protected function token(): string
    {
        // Schlüssel je Verbindung; der Hash der Angaben (inkl. Geheimnis) liegt verschlüsselt im Eintrag, damit nach
        // einer Änderung nie ein Token zu alten Zugangsdaten verwendet wird
        $fingerprint = hash('sha256', $this->tokenCacheKey());
        $key = self::CACHE_PREFIX.($this->connectionId ?? $fingerprint);
        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            try {
                $entry = json_decode(Crypt::decryptString($cached), true);
            } catch (DecryptException) {
                $entry = null;
            }
            if (is_array($entry) && ($entry['k'] ?? null) === $fingerprint && is_string($entry['t'] ?? null) && $entry['t'] !== '') {
                return $entry['t'];
            }
        }
        [$token, $expiresIn] = $this->requestToken();
        Cache::put($key, Crypt::encryptString((string) json_encode(['k' => $fingerprint, 't' => $token])), max(60, $expiresIn - 120));

        return $token;
    }

    /** Adresse des Anbieters (`eduksx.mail.endpoints`, in Tests auf die Attrappe umstellbar, #99). */
    protected static function endpoint(string $key, string $default): string
    {
        $value = config('eduksx.mail.endpoints.'.$key);

        return rtrim(is_string($value) && $value !== '' ? $value : $default, '/');
    }

    protected function forgetToken(): void
    {
        Cache::forget(self::CACHE_PREFIX.($this->connectionId ?? hash('sha256', $this->tokenCacheKey())));
    }

    /** MIME der Mail, mit Bcc-Kopfzeile für Empfänger, die nicht in To/Cc stehen. */
    protected function mime(SentMessage $message): string
    {
        $raw = $message->toString();
        $original = $message->getOriginalMessage();
        $visible = [];
        if ($original instanceof Message) {
            foreach (['To', 'Cc'] as $name) {
                $header = $original->getHeaders()->get($name);
                if ($header !== null && method_exists($header, 'getAddresses')) {
                    foreach ($header->getAddresses() as $address) {
                        $visible[] = strtolower($address->getAddress());
                    }
                }
            }
        }
        $bcc = array_filter(
            $message->getEnvelope()->getRecipients(),
            fn (Address $a): bool => ! in_array(strtolower($a->getAddress()), $visible, true),
        );
        if ($bcc !== []) {
            $raw = 'Bcc: '.implode(', ', array_map(fn (Address $a): string => $a->getAddress(), $bcc))."\r\n".$raw;
        }

        return $raw;
    }

    /** Fehlerantwort ohne Inhalte: Status und Fehlercode des Anbieters. */
    protected static function describe(Response $response): string
    {
        $json = $response->json();
        $code = is_array($json) ? ($json['error']['code'] ?? $json['error']['status'] ?? $json['error'] ?? null) : null;

        return 'HTTP '.$response->status().(is_string($code) ? ' '.$code : '');
    }

    /** Envelope wird nur für Bcc gebraucht; Absender bestimmt das Postfach. */
    protected function sender(Envelope $envelope): string
    {
        return $envelope->getSender()->getAddress();
    }
}
