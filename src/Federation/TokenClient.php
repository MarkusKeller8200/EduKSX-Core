<?php

namespace EduKSX\Core\Federation;

use EduKSX\Core\Settings\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Tauscht den Code beim Anbieter gegen das ID-Token (vertraulicher Client, PKCE; docs/PLAN-OIDC-CLIENT-2026-12.md §3
 * Regel 1; #218). Das Client-Geheimnis kommt verschlüsselt aus den Einstellungen (Auflage P3). Das Refresh-Token wird
 * sofort verworfen. Das Access-Token behält nur `exchangeTokens()` beim Anbieter für Ident, im Speicher für den einmaligen
 * Abruf der Modulliste (#232, Entscheid 18.12.2026); bei allen anderen Anbietern wird es ebenfalls verworfen.
 *
 * @experimental
 */
final class TokenClient
{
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
            throw FederationFailed::because('token_failed');
        }
        $data = $response->successful() && strlen($response->body()) <= Discovery::MAX_BYTES ? $response->json() : null;
        $idToken = is_array($data) ? ($data['id_token'] ?? null) : null;
        if (! is_string($idToken) || $idToken === '') {
            throw FederationFailed::because('token_failed');
        }

        $accessToken = $data['access_token'] ?? null;
        $keep = $provider->key === config('eduksx.federation.ident_provider') && is_string($accessToken) && $accessToken !== '' && strlen($accessToken) <= 16384;

        return new TokenSet($idToken, $keep ? $accessToken : null);
    }
}
