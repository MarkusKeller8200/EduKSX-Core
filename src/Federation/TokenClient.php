<?php

namespace EduKSX\Core\Federation;

use EduKSX\Core\Settings\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Tauscht den Code beim Anbieter gegen das ID-Token (vertraulicher Client, PKCE; docs/PLAN-OIDC-CLIENT-2026-12.md §3
 * Regel 1; #218). Das Client-Geheimnis kommt verschlüsselt aus den Einstellungen (Auflage P3). Das Refresh-Token wird
 * sofort verworfen, ausser bei der Art `ident`: dort geht es an `Access\IdentClaims` für die Erneuerung (#221, P3a). Das Access-Token behält nur `exchangeTokens()` beim Anbieter für Ident, im Speicher für den einmaligen
 * Abruf der Modulliste (#232, Entscheid 18.12.2026); bei allen anderen Anbietern wird es ebenfalls verworfen.
 *
 * @experimental
 */
final class TokenClient
{
    /** Abmeldeadresse von Ident (Zitadel), relativ zum Aussteller. */
    private const IDENT_END_SESSION = '/oidc/v1/end_session';

    public static function exchange(Provider $provider, Metadata $metadata, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier, string $redirectUri): string
    {
        return self::exchangeTokens($provider, $metadata, $code, $verifier, $redirectUri)->idToken;
    }

    /** Wie exchange(); beim Anbieter aus `eduksx.federation.ident_provider` zusätzlich das Access-Token (nur im Speicher). */
    public static function exchangeTokens(Provider $provider, Metadata $metadata, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier, string $redirectUri): TokenSet
    {
        $secret = (string) app(Settings::class)->get($provider->secretSetting());
        if ($secret === '') {
            throw FederationFailed::because('not_configured');
        }
        try {
            $response = Http::asForm()->acceptJson()
                ->withBasicAuth(rawurlencode($provider->clientId), rawurlencode($secret))
                ->timeout(Discovery::TIMEOUT)->connectTimeout(Discovery::TIMEOUT)->withoutRedirecting()
                ->post($metadata->tokenEndpoint, [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $redirectUri,
                    'code_verifier' => $verifier,
                ]);
        } catch (ConnectionException) {
            throw FederationFailed::outage('token_failed');
        }
        $data = $response->successful() && strlen($response->body()) <= Discovery::MAX_BYTES ? $response->json() : null;
        $idToken = is_array($data) ? ($data['id_token'] ?? null) : null;
        if (! is_string($idToken) || $idToken === '') {
            self::revokeOrphan($provider, $data);

            // Lehnt Ident die Ausstellung ab, z. B. ohne Rolle für diese Anwendung (OA4), antwortet der Anbieter mit 403; ein
            // falsches Geheimnis oder ein verbrauchter Code ergibt 400 oder 401 (Zitadel 4.22.1, #504)
            throw $response->serverError() ? FederationFailed::outage('token_failed') : FederationFailed::because($provider->isIdent() && $response->status() === 403 ? 'token_refused' : 'token_failed');
        }

        $accessToken = $data['access_token'] ?? null;
        $keep = $provider->key === config('eduksx.federation.ident_provider') && is_string($accessToken) && $accessToken !== '' && strlen($accessToken) <= 16384;

        return new TokenSet($idToken, $keep ? $accessToken : null, self::refreshToken($provider, $data));
    }

    /**
     * Erneuerung mit dem Refresh-Token (nur Art `ident`, #221). Liefert das neue ID-Token und ein rotiertes Refresh-Token
     * (ohne Rotation das bisherige). Kein Access-Token. Wirft `refresh_failed` (Anbieter lehnt ab oder antwortet nicht).
     */
    public static function refresh(Provider $provider, Metadata $metadata, #[\SensitiveParameter] string $refreshToken): TokenSet
    {
        if (! $provider->isIdent() || $refreshToken === '') {
            throw FederationFailed::because('refresh_failed');
        }
        $secret = (string) app(Settings::class)->get($provider->secretSetting());
        if ($secret === '') {
            throw FederationFailed::because('not_configured');
        }
        try {
            $response = Http::asForm()->acceptJson()
                ->withBasicAuth(rawurlencode($provider->clientId), rawurlencode($secret))
                ->timeout(Discovery::TIMEOUT)->connectTimeout(Discovery::TIMEOUT)->withoutRedirecting()
                ->post($metadata->tokenEndpoint, ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
        } catch (ConnectionException) {
            throw FederationFailed::because('refresh_failed');
        }
        $data = $response->successful() && strlen($response->body()) <= Discovery::MAX_BYTES ? $response->json() : null;
        $idToken = is_array($data) ? ($data['id_token'] ?? null) : null;
        if (! is_string($idToken) || $idToken === '') {
            self::revokeOrphan($provider, $data, $refreshToken);

            throw FederationFailed::because('refresh_failed');
        }

        return new TokenSet($idToken, null, self::refreshToken($provider, $data) ?? $refreshToken);
    }

    /**
     * Refresh-Token beim Anbieter widerrufen (RFC 7009), nach dem Ende der Sitzung im Modul (Auflage P221-6). Fehler
     * bleiben ohne Folge: Die Sitzung im Modul ist schon beendet, der Zustand gelöscht.
     */
    public static function revoke(Provider $provider, #[\SensitiveParameter] string $refreshToken): void
    {
        try {
            $endpoint = Discovery::metadata($provider)->revocationEndpoint;
            $secret = (string) app(Settings::class)->get($provider->secretSetting());
            if ($endpoint === null || $secret === '' || $refreshToken === '') {
                return;
            }
            Http::asForm()->withBasicAuth(rawurlencode($provider->clientId), rawurlencode($secret))
                ->timeout(Discovery::TIMEOUT)->connectTimeout(Discovery::TIMEOUT)->withoutRedirecting()
                ->post($endpoint, ['token' => $refreshToken, 'token_type_hint' => 'refresh_token']);
        } catch (\Throwable) {
            // bewusst still: nichts über den Anbieter in Protokoll oder Ausnahme (P3)
        }
    }

    /**
     * Sitzung bei Ident ohne Rückfrage beenden (KONZEPT-ANMELDUNG §4c; #456): Das ID-Token geht als `id_token_hint` von Server
     * zu Server an die fest hinterlegte Abmeldeadresse des Ausstellers (nicht aus dem Discovery-Dokument, AB5), nur im Rumpf und
     * nie über den Browser oder in einer Adresse. Ident findet
     * die Sitzung über die Kennung im Token, auch wenn es abgelaufen ist. True nur, wenn Ident danach zurück ins Modul leitet;
     * wirft nie und protokolliert nichts.
     */
    public static function endSession(Provider $provider, #[\SensitiveParameter] string $idToken, string $after): bool
    {
        if (! $provider->isIdent()) {
            return false;
        }
        try {
            $response = Http::asForm()->timeout(Discovery::TIMEOUT)->connectTimeout(Discovery::TIMEOUT)->withoutRedirecting()
                ->post(self::identEndSession($provider), ['id_token_hint' => $idToken, 'client_id' => $provider->clientId, 'post_logout_redirect_uri' => $after]);
        } catch (\Throwable) {
            return false;
        }

        return in_array($response->status(), [302, 303], true) && $response->header('Location') === $after;
    }

    /** Fest hinterlegte Abmeldeadresse von Ident (AB5). */
    public static function identEndSession(Provider $provider): string
    {
        return rtrim($provider->issuer, '/').self::IDENT_END_SESSION;
    }

    /**
     * Antwort ohne ID-Token: Ein mitgeliefertes Refresh-Token wird nicht verwendet und deshalb widerrufen (#409), ausser
     * es ist das bisherige; darüber entscheidet, wer den Zustand hält.
     */
    private static function revokeOrphan(Provider $provider, mixed $data, #[\SensitiveParameter] ?string $current = null): void
    {
        $token = is_array($data) ? self::refreshToken($provider, $data) : null;
        if ($token !== null && $token !== $current) {
            self::revoke($provider, $token);
        }
    }

    /** @param  array<mixed>  $data */
    private static function refreshToken(Provider $provider, array $data): ?string
    {
        $token = $data['refresh_token'] ?? null;

        return $provider->isIdent() && is_string($token) && $token !== '' && strlen($token) <= 16384 ? $token : null;
    }
}
