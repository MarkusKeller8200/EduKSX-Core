<?php

namespace EduKSX\Core\Mail\Transport;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;

/**
 * Microsoft 365 über Microsoft Graph (#91, Entscheid 07.12.2026: nur OAuth, kein SMTP): Client Credentials mit
 * Mandant, Client-ID und Client-Secret, Versand mit `POST /users/{absender}/sendMail` als MIME. Die App braucht die
 * Anwendungsberechtigung `Mail.Send`, beschränkt auf das Absenderpostfach (RBAC for Applications bzw. Application
 * Access Policy). Mit angemeldetem Versandkonto: {@see GraphAccountTransport} (#695).
 *
 * @internal
 */
class GraphTransport extends OAuthTransport
{
    public const SCOPE = 'https://graph.microsoft.com/.default';

    public function __construct(
        private readonly string $tenantId,
        private readonly string $clientId,
        #[\SensitiveParameter] private readonly string $clientSecret,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $url = self::endpoint('microsoft_graph', 'https://graph.microsoft.com').$this->sendPath($message->getEnvelope());
        $body = base64_encode($this->mime($message));
        $send = fn () => Http::withToken($this->token())->withBody($body, 'text/plain')->timeout(30)
            ->post($url);
        $response = $send();
        if ($response->status() === 401) {
            $this->forgetToken();
            $response = $send();
        }
        if (! $response->successful()) {
            throw new SendRejected('Microsoft Graph: '.self::describe($response));
        }
    }

    protected function sendPath(Envelope $envelope): string
    {
        return '/v1.0/users/'.rawurlencode($this->sender($envelope)).'/sendMail';
    }

    /** @return array{0: string, 1: int} */
    protected function requestToken(): array
    {
        $response = Http::asForm()->timeout(30)->post(self::endpoint('microsoft_login', 'https://login.microsoftonline.com')."/{$this->tenantId}/oauth2/v2.0/token", [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'scope' => self::SCOPE,
            'grant_type' => 'client_credentials',
        ]);
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token)) {
            throw new AuthenticationFailed('Microsoft Entra ID: '.self::describe($response));
        }

        return [$token, (int) $response->json('expires_in', 3600)];
    }

    protected function tokenCacheKey(): string
    {
        return 'graph|'.$this->tenantId.'|'.$this->clientId.'|'.hash('sha256', $this->clientSecret);
    }

    public function __toString(): string
    {
        return 'microsoft-graph';
    }
}
