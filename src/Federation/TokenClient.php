<?php

namespace EduKSX\Core\Federation;

use EduKSX\Core\Settings\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Tauscht den Code beim Anbieter gegen das ID-Token (vertraulicher Client, PKCE; docs/PLAN-OIDC-CLIENT-2026-12.md §3
 * Regel 1; #218). Das Client-Geheimnis kommt verschlüsselt aus den Einstellungen (Auflage P3). Access- und Refresh-Token
 * der Antwort werden sofort verworfen; zurück kommt nur das ID-Token zur Prüfung.
 *
 * @experimental
 */
final class TokenClient
{
    public static function exchange(Provider $provider, Metadata $metadata, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier, string $redirectUri): string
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

        return $idToken;
    }
}
