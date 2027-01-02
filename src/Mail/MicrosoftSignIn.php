<?php

namespace EduKSX\Core\Mail;

use EduKSX\Core\Data\DataChanges;
use EduKSX\Core\Eloquent\StaleModel;
use EduKSX\Core\Mail\Transport\GraphAccountTransport;
use EduKSX\Core\Problem\ProblemException;
use EduKSX\Core\Security\SecurityLog;
use Firebase\JWT\JWT;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * «Mit Microsoft anmelden» für das Versandkonto einer Verbindung (#695): Authorization Code mit PKCE, `state` und `nonce`. Danach darf die
 * Verbindung nur als dieses Konto senden (delegiertes Recht `Mail.Send`), nicht als jede Person im Mandanten.
 *
 * - {@see start()} liefert die Adresse bei Microsoft. Mit `$adminConsent` zuerst die Zustimmung eines Microsoft-Admins für den Mandanten;
 *   {@see finish()} leitet danach direkt zur Anmeldung mit dem Versandkonto weiter.
 * - `state`, `nonce` und PKCE-Wert liegen nur in der Sitzung, gelten einmal, höchstens 10 Minuten und nur für dieselbe Person.
 * - Gespeichert wird nur, wenn sich der Absender der Verbindung angemeldet hat; vom Konto selbst bleibt ausser dem Mandanten nichts.
 * - Das ID-Token kommt direkt von Microsoft über TLS; seine Signatur muss darum nicht geprüft werden (OpenID Connect Core 3.1.3.7 Nr. 6).
 *
 * Routen: `eduksx.mail.microsoft` und `eduksx.mail.microsoft.callback` mit der Middleware zum Ändern (`eduksx.mail.middleware_write`).
 * Ein Modul mit eigenen Routen ruft start() und finish() selbst auf, mit Recht und zweitem Faktor auf beiden, und nennt den Namen seiner
 * Route für den Rücksprung in `eduksx.mail.microsoft_callback`.
 *
 * @experimental
 */
final class MicrosoftSignIn
{
    public const SESSION = 'eduksx.mail.microsoft';

    public const TTL = 600;

    private const MAX_PENDING = 5;

    private const SIGN_IN = 'sign_in';

    private const CONSENT = 'consent';

    /** Stellt der Betrieb eine App-Registrierung für alle Verbindungen (`eduksx.mail.microsoft_app`)? */
    public static function sharedApp(): bool
    {
        return (string) config('eduksx.mail.microsoft_app.client_id') !== '' && (string) config('eduksx.mail.microsoft_app.client_secret') !== '';
    }

    /** Umleitungs-URI für die App-Registrierung; null, solange es die Route (`eduksx.mail.microsoft_callback`) nicht gibt. */
    public static function redirectUri(): ?string
    {
        $name = (string) config('eduksx.mail.microsoft_callback', 'eduksx.mail.microsoft.callback');

        return Route::has($name) ? route($name) : null;
    }

    /** Adresse bei Microsoft, zu der die Seite wechselt. */
    public static function start(Request $request, string $connectionId, bool $adminConsent = false): string
    {
        $redirectUri = self::redirectUri();
        if ($redirectUri === null || ! $request->hasSession()) {
            throw ProblemException::common(409, 'conflict', 'Die Anmeldung mit Microsoft braucht eine Route für den Rücksprung (eduksx.mail.microsoft_callback) und eine Sitzung (Middleware «web»).');
        }
        if (MailConnections::locked()) {
            throw ProblemException::common(409, 'conflict', 'Der Versand ist auf dem Server über die Umgebung eingestellt und hier gesperrt.');
        }
        $connection = MailConnections::find($connectionId);
        if (! $connection->usesAccount()) {
            throw ProblemException::common(409, 'conflict', 'Diese Verbindung verwendet keine Anmeldung mit Microsoft.');
        }
        if (GraphAccountTransport::clientId($connection) === '') {
            throw ProblemException::common(409, 'conflict', 'Der Betrieb stellt keine App-Registrierung mehr. Bitte Client-ID und Client-Secret eintragen.');
        }

        return self::url($request, $connection, $redirectUri, $adminConsent ? self::CONSENT : self::SIGN_IN);
    }

    /** Rücksprung auswerten. Wirft nicht: Jedes Ergebnis hat einen festen Code, gescheiterte stehen im Sicherheitsprotokoll. */
    public static function finish(Request $request): MicrosoftSignInOutcome
    {
        $pending = $request->hasSession() ? self::pull($request, self::query($request, 'state')) : null;
        $connection = $pending !== null ? MailConnection::query()->find($pending['connection']) : null;
        if ($pending === null || ! $connection instanceof MailConnection) {
            if (SecurityLog::installed()) {
                SecurityLog::record('mail.connection_sign_in_failed', null, ['reason' => 'unknown_state']);
            }

            return new MicrosoftSignInOutcome(MicrosoftSignInResult::Expired);
        }
        $result = match (true) {
            MailConnections::locked(), ! $connection->usesAccount(), GraphAccountTransport::clientId($connection) !== $pending['client_id'] => MicrosoftSignInResult::Expired,
            self::query($request, 'error') !== '' => self::refusal($request, $pending['step']),
            $pending['step'] === self::CONSENT => strtolower(self::query($request, 'admin_consent')) === 'true' ? MicrosoftSignInResult::Consented : MicrosoftSignInResult::Failed,
            default => self::exchange($connection, self::query($request, 'code'), $pending),
        };
        if ($result === MicrosoftSignInResult::Consented) {
            MailConnections::protocol('admin_consent_reported', $connection);

            return new MicrosoftSignInOutcome($result, $connection->id, self::url($request, $connection, $pending['redirect_uri'], self::SIGN_IN));
        }
        if ($result !== MicrosoftSignInResult::Connected) {
            MailConnections::protocol('sign_in_failed', $connection, ['reason' => $result->value]);
        }

        return new MicrosoftSignInOutcome($result, $connection->id);
    }

    private static function url(Request $request, MailConnection $connection, string $redirectUri, string $step): string
    {
        $state = self::random();
        $nonce = self::random();
        $verifier = self::random();
        $clientId = GraphAccountTransport::clientId($connection);
        $request->session()->put(self::SESSION, array_slice(self::pending($request) + [$state => [
            'connection' => $connection->id, 'step' => $step, 'client_id' => $clientId, 'redirect_uri' => $redirectUri,
            'nonce' => $nonce, 'verifier' => $verifier, 'actor' => self::actor(), 'at' => now()->getTimestamp(),
        ]], -self::MAX_PENDING, null, true));
        $query = ['client_id' => $clientId, 'redirect_uri' => $redirectUri, 'state' => $state];
        if ($step === self::CONSENT) {
            return GraphAccountTransport::loginUrl($connection, '/v2.0/adminconsent').'?'.self::encode($query + ['scope' => GraphAccountTransport::SCOPES]);
        }

        // select_account: Sonst nähme Microsoft still das Konto der Person, die gerade einrichtet oder zugestimmt hat
        return GraphAccountTransport::loginUrl($connection, '/oauth2/v2.0/authorize').'?'.self::encode($query + [
            'response_type' => 'code', 'response_mode' => 'query', 'scope' => GraphAccountTransport::SCOPES, 'nonce' => $nonce,
            'code_challenge' => JWT::urlsafeB64Encode(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256',
            'prompt' => 'select_account', 'login_hint' => $connection->from_address,
        ]);
    }

    /** @param  array{connection: string, step: string, client_id: string, redirect_uri: string, nonce: string, verifier: string}  $pending */
    private static function exchange(MailConnection $connection, #[\SensitiveParameter] string $code, #[\SensitiveParameter] array $pending): MicrosoftSignInResult
    {
        if ($code === '') {
            return MicrosoftSignInResult::Failed;
        }
        try {
            $response = GraphAccountTransport::tokenRequest($connection, ['grant_type' => 'authorization_code', 'code' => $code,
                'redirect_uri' => $pending['redirect_uri'], 'code_verifier' => $pending['verifier']]);
        } catch (ConnectionException) {
            return MicrosoftSignInResult::Unavailable;
        } catch (DecryptException) {
            return MicrosoftSignInResult::Failed;   // APP_KEY gewechselt: Client-Secret neu eintragen
        }
        if (! $response->successful()) {
            return match (true) {
                $response->serverError() || $response->status() === 429 => MicrosoftSignInResult::Unavailable,
                $response->json('error') === 'consent_required' => MicrosoftSignInResult::AdminConsentRequired,
                default => MicrosoftSignInResult::Failed,
            };
        }
        $claims = self::claims($response);
        $tenant = $claims['tid'] ?? null;
        $refreshToken = $response->json('refresh_token');
        if (($claims['aud'] ?? null) !== $pending['client_id'] || ! hash_equals($pending['nonce'], is_string($claims['nonce'] ?? null) ? $claims['nonce'] : '')
            || ! is_string($tenant) || $tenant === '' || ! is_string($refreshToken) || $refreshToken === '') {
            return MicrosoftSignInResult::Failed;
        }
        $scope = $response->json('scope');
        if (is_string($scope) && preg_match('~(?:^|[ /])Mail\.Send(?: |$)~i', $scope) !== 1) {
            return MicrosoftSignInResult::Denied;
        }
        // Der Anmeldename liegt in einer bestätigten Domain des Mandanten. Die Adresse (`email`) kann ein fremder Mandant frei setzen; sie
        // zählt nur, wenn die Verbindung ihren Mandanten schon nennt (Anmeldename z. B. …@schule.onmicrosoft.com)
        $known = [$claims['preferred_username'] ?? null, $connection->tenant_id !== null ? $claims['email'] ?? null : null];
        $addresses = array_map(fn (mixed $value): string => is_string($value) ? strtolower($value) : '', $known);
        if (! in_array(strtolower($connection->from_address), $addresses, true)) {
            return MicrosoftSignInResult::WrongAccount;
        }
        try {
            MailConnections::connectAccount($connection, strtolower($tenant), $refreshToken);
        } catch (StaleModel) {
            return MicrosoftSignInResult::Expired;   // jemand hat die Verbindung inzwischen geändert
        }

        return MicrosoftSignInResult::Connected;
    }

    /** Ablehnung durch Microsoft einordnen; die Meldung selbst kann Angaben zum Konto enthalten und wird nie weitergegeben. */
    private static function refusal(Request $request, string $step): MicrosoftSignInResult
    {
        $error = self::query($request, 'error');

        return match (true) {
            // AADSTS90094 und 90095: Im Mandanten dürfen nur Admins zustimmen; 65001: noch keine Zustimmung
            $step === self::SIGN_IN && ($error === 'consent_required' || preg_match('/\bAADSTS(?:90094|90095|65001)\b/', self::query($request, 'error_description')) === 1) => MicrosoftSignInResult::AdminConsentRequired,
            in_array($error, ['access_denied', 'consent_required'], true) => MicrosoftSignInResult::Denied,
            in_array($error, ['server_error', 'temporarily_unavailable'], true) => MicrosoftSignInResult::Unavailable,
            default => MicrosoftSignInResult::Failed,
        };
    }

    /** @return array<string, mixed> Angaben des ID-Tokens; leer, wenn es unlesbar ist */
    private static function claims(Response $response): array
    {
        $token = $response->json('id_token');
        $parts = is_string($token) ? explode('.', $token) : [];
        try {
            $claims = count($parts) === 3 ? json_decode(JWT::urlsafeB64Decode($parts[1]), true, 16, JSON_THROW_ON_ERROR) : null;
        } catch (Throwable) {
            $claims = null;
        }

        return is_array($claims) ? $claims : [];
    }

    /**
     * Zustand zu `state` holen und sofort entfernen; null, wenn unbekannt, abgelaufen oder von einer anderen Person begonnen.
     *
     * @return array{connection: string, step: string, client_id: string, redirect_uri: string, nonce: string, verifier: string}|null
     */
    private static function pull(Request $request, #[\SensitiveParameter] string $state): ?array
    {
        $pending = self::pending($request);
        $entry = $pending[$state] ?? null;
        unset($pending[$state]);
        $request->session()->put(self::SESSION, $pending);
        if ($entry === null || ($entry['actor'] ?? null) !== self::actor()) {
            return null;
        }

        return [
            'connection' => (string) $entry['connection'], 'step' => (string) $entry['step'], 'client_id' => (string) $entry['client_id'],
            'redirect_uri' => (string) $entry['redirect_uri'], 'nonce' => (string) $entry['nonce'], 'verifier' => (string) $entry['verifier'],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function pending(Request $request): array
    {
        $oldest = now()->getTimestamp() - self::TTL;

        /** @var array<string, array<string, mixed>> */
        return array_filter((array) $request->session()->get(self::SESSION, []), fn (mixed $entry): bool => is_array($entry) && (int) ($entry['at'] ?? 0) >= $oldest);
    }

    private static function query(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : '';
    }

    /** @param  array<string, string>  $query */
    private static function encode(#[\SensitiveParameter] array $query): string
    {
        return http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private static function actor(): string
    {
        return DataChanges::actor()->id.'|'.Auth::id();   // actor() kennt nur Konten mit UUID
    }

    private static function random(): string
    {
        return JWT::urlsafeB64Encode(random_bytes(32));
    }
}
