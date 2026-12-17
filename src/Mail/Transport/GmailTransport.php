<?php

namespace EduKSX\Core\Mail\Transport;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\SentMessage;

/**
 * Google Workspace über die Gmail-API (#92, Entscheid 07.12.2026: nur OAuth, kein SMTP): Dienstkonto mit
 * domänenweiter Delegation, nur Bereich `gmail.send`. Das Token gilt für das Postfach des Absenders (JWT mit `sub`),
 * Versand mit `users.messages.send` als MIME (raw).
 *
 * @internal
 */
final class GmailTransport extends OAuthTransport
{
    public const SCOPE = 'https://www.googleapis.com/auth/gmail.send';

    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private string $mailbox = '';

    public function __construct(
        private readonly string $clientEmail,
        #[\SensitiveParameter] private readonly string $privateKey,
    ) {
        parent::__construct();
    }

    /**
     * Schlüsseldatei eines Dienstkontos (JSON) lesen; null, wenn sie kein gültiges Dienstkonto mit privatem Schlüssel ist.
     *
     * @return array{client_email: string, private_key: string}|null
     */
    public static function parseServiceAccount(string $json): ?array
    {
        $data = json_decode($json, true);
        if (! is_array($data) || ($data['type'] ?? null) !== 'service_account') {
            return null;
        }
        $email = $data['client_email'] ?? null;
        $key = $data['private_key'] ?? null;
        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false || ! is_string($key) || openssl_pkey_get_private($key) === false) {
            return null;
        }

        return ['client_email' => $email, 'private_key' => $key];
    }

    protected function doSend(SentMessage $message): void
    {
        $this->mailbox = $this->sender($message->getEnvelope());
        $raw = rtrim(strtr(base64_encode($this->mime($message)), '+/', '-_'), '=');
        $send = fn () => Http::withToken($this->token())->timeout(30)
            ->post(self::endpoint('gmail', 'https://gmail.googleapis.com').'/gmail/v1/users/me/messages/send', ['raw' => $raw]);
        $response = $send();
        if ($response->status() === 401) {
            $this->forgetToken();
            $response = $send();
        }
        if (! $response->successful()) {
            throw new SendRejected('Gmail-API: '.self::describe($response));
        }
    }

    /** @return array{0: string, 1: int} */
    protected function requestToken(): array
    {
        $response = Http::asForm()->timeout(30)->post(self::endpoint('google_token', self::TOKEN_URL), [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $this->assertion(),
        ]);
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token)) {
            throw new AuthenticationFailed('Google OAuth: '.self::describe($response));
        }

        return [$token, (int) $response->json('expires_in', 3600)];
    }

    /** Signiertes JWT (RS256) des Dienstkontos für das Postfach des Absenders. */
    public function assertion(?string $mailbox = null): string
    {
        $now = time();
        $encode = fn (array $part): string => rtrim(strtr(base64_encode((string) json_encode($part, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
        $unsigned = $encode(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$encode([
            'iss' => $this->clientEmail,
            'sub' => $mailbox ?? $this->mailbox,
            'scope' => self::SCOPE,
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ]);
        $key = openssl_pkey_get_private($this->privateKey);
        if ($key === false || ! openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new AuthenticationFailed('Google OAuth: Schlüssel des Dienstkontos ungültig');
        }

        return $unsigned.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    protected function tokenCacheKey(): string
    {
        return 'gmail|'.$this->clientEmail.'|'.$this->mailbox.'|'.hash('sha256', $this->privateKey);
    }

    public function __toString(): string
    {
        return 'gmail-api';
    }
}
