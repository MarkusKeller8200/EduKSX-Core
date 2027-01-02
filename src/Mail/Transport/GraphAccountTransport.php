<?php

namespace EduKSX\Core\Mail\Transport;

use EduKSX\Core\Mail\MailConnection;
use EduKSX\Core\Mail\MailConnections;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Envelope;

/**
 * Microsoft 365 mit angemeldetem Versandkonto (#695): delegiertes Recht `Mail.Send`, Versand mit `POST /me/sendMail`. Das
 * Zugriffstoken kommt aus dem gespeicherten Refresh-Token; Microsoft gibt dabei ein neues aus, das das alte ersetzt.
 *
 * Das Refresh-Token wird bei jedem Abruf frisch gelesen: Ein lange laufender Worker sendet so nach einer neuen Anmeldung desselben Kontos weiter.
 *
 * @internal
 */
final class GraphAccountTransport extends GraphTransport
{
    /** Nur senden; `openid`, `profile` und `email` braucht der Vergleich des angemeldeten Kontos mit dem Absender. */
    public const SCOPES = 'openid profile email offline_access https://graph.microsoft.com/Mail.Send';

    /** Antworten, nach denen nur eine neue Anmeldung hilft. */
    private const SIGN_IN_AGAIN = ['invalid_grant', 'interaction_required', 'consent_required', 'login_required'];

    public function __construct(private readonly MailConnection $connection)
    {
        parent::__construct(self::tenant($connection), self::clientId($connection), self::clientSecret($connection));
        $this->forConnection((string) $connection->id);
    }

    /** Ohne Mandant: jedes Konto einer Organisation, nie private Microsoft-Konten. */
    public static function tenant(MailConnection $connection): string
    {
        return (string) ($connection->tenant_id ?? '') !== '' ? (string) $connection->tenant_id : 'organizations';
    }

    /** App-Registrierung der Verbindung, sonst jene des Betriebs (`eduksx.mail.microsoft_app`). */
    public static function clientId(MailConnection $connection): string
    {
        return (string) ($connection->client_id ?? '') !== '' ? (string) $connection->client_id : (string) config('eduksx.mail.microsoft_app.client_id');
    }

    private static function clientSecret(MailConnection $connection): string
    {
        return (string) ($connection->client_id ?? '') !== '' ? $connection->secret('client_secret') : (string) config('eduksx.mail.microsoft_app.client_secret');
    }

    /** Adresse bei Microsoft Entra ID im Mandanten der Verbindung. */
    public static function loginUrl(MailConnection $connection, string $path): string
    {
        return self::endpoint('microsoft_login', 'https://login.microsoftonline.com').'/'.rawurlencode(self::tenant($connection)).$path;
    }

    /** @param  array<string, string>  $grant */
    public static function tokenRequest(MailConnection $connection, #[\SensitiveParameter] array $grant): Response
    {
        return Http::asForm()->timeout(30)->post(self::loginUrl($connection, '/oauth2/v2.0/token'), [
            'client_id' => self::clientId($connection),
            'client_secret' => self::clientSecret($connection),
            'scope' => self::SCOPES,
        ] + $grant);
    }

    protected function sendPath(Envelope $envelope): string
    {
        return '/v1.0/me/sendMail';
    }

    protected function requestToken(): array
    {
        $connection = MailConnection::query()->find($this->connection->id);
        if (! $connection instanceof MailConnection || $connection->signInRequired()) {
            throw new AuthenticationFailed('Microsoft Entra ID: nicht angemeldet');
        }
        // Ein Worker mit dem Stand vor einem Wechsel des Kontos schriebe sonst den alten Absender in Mails des neuen Kontos
        if ($connection->from_address !== $this->connection->from_address || self::clientId($connection) !== self::clientId($this->connection)
            || ($this->connection->tenant_id !== null && $connection->tenant_id !== $this->connection->tenant_id)) {
            throw new AuthenticationFailed('Microsoft Entra ID: Verbindung geändert, Warteschlange neu starten');
        }
        $response = self::tokenRequest($connection, ['grant_type' => 'refresh_token', 'refresh_token' => $connection->secret('refresh_token')]);
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            if (in_array($response->json('error'), self::SIGN_IN_AGAIN, true)) {
                MailConnections::signInExpired($connection);
            }

            throw new AuthenticationFailed('Microsoft Entra ID: '.self::describe($response));
        }
        $next = $response->json('refresh_token');
        if (is_string($next) && $next !== '') {
            MailConnections::renewSignIn($connection, $next);
        }

        return [$token, (int) $response->json('expires_in', 3600)];
    }

    protected function tokenCacheKey(): string
    {
        return 'account|'.$this->connection->from_address.'|'.parent::tokenCacheKey();
    }

    public function __toString(): string
    {
        return 'microsoft-graph-account';
    }
}
