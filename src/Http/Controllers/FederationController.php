<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Federation\AuthorizationRequest;
use EduKSX\Core\Federation\Discovery;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\IdTokenVerifier;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Federation\TokenClient;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anmeldung über OIDC im Browser (docs/PLAN-OIDC-CLIENT-2026-12.md §2, #218). Routen nur mit
 * `eduksx.federation.routes`, unter `eduksx.federation.prefix` (Vorgabe `anmelden/extern`):
 *
 * - `GET {präfix}/{anbieter}` (`eduksx.federation.redirect`): Weiterleitung zum Anbieter mit PKCE, `state`, `nonce`
 * - `GET {präfix}/{anbieter}/rueck` (`eduksx.federation.callback`): Rücksprung; prüft `state` (einmalig),
 *   Rücksprungadresse und `iss`, tauscht den Code, prüft das ID-Token, erneuert die Sitzungs-ID und übergibt die
 *   Identity an Federation::complete().
 *
 * Fehler führen zurück zur Anmeldeseite (`eduksx.auth.login_path`) mit einem allgemeinen Hinweis; der Grund steht nur
 * als fester Code in FederationFailed. Keine Tokens in Sitzung, Datenbank oder Protokoll (Auflage P3).
 *
 * @experimental
 */
final class FederationController
{
    public function redirect(Request $request, string $provider): Response
    {
        $config = $this->provider($provider);
        try {
            $metadata = Discovery::metadata($config);
        } catch (FederationFailed $e) {
            return $this->failed($request, $e);
        }

        return self::noReferrer(redirect()->away(AuthorizationRequest::start($request, $config, $metadata, route('eduksx.federation.callback', ['provider' => $config->key]))));
    }

    /** `code` und `state` stehen in der Adresse: nie als Referrer weitergeben. */
    private static function noReferrer(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function callback(Request $request, string $provider): Response
    {
        $config = $this->provider($provider);
        $query = $request->query->all();
        // `code` und `state` nicht weitertragen: Laravel merkt sich sonst die volle Adresse als «vorherige URL» in der
        // Sitzung (Auflage P3); die Rücksprungadresse wird ohne Abfrage verglichen
        $request->query->replace([]);
        $request->server->set('QUERY_STRING', '');
        try {
            $pending = AuthorizationRequest::pull($request, is_string($query['state'] ?? null) ? $query['state'] : '');
            if ($pending === null || ! hash_equals($pending['provider'], $config->key)) {
                throw FederationFailed::because('state');
            }
            if (! hash_equals($pending['redirect_uri'], $request->url())) {
                throw FederationFailed::because('redirect_uri');
            }
            if (array_key_exists('error', $query)) {
                throw FederationFailed::because('denied');
            }
            $iss = $query['iss'] ?? null;
            if ($iss !== null && $iss !== $config->issuer) {
                throw FederationFailed::because('issuer');   // RFC 9207: Antwort eines anderen Anbieters
            }
            $code = $query['code'] ?? null;
            if (! is_string($code) || $code === '' || strlen($code) > 4096) {
                throw FederationFailed::because('malformed');
            }
            $metadata = Discovery::metadata($config);
            $identity = IdTokenVerifier::verify($config, TokenClient::exchange($config, $metadata, $code, $pending['verifier'], $pending['redirect_uri']), $pending['nonce']);
        } catch (FederationFailed $e) {
            return $this->failed($request, $e);
        }
        $request->session()->regenerate();

        try {
            return self::noReferrer(Federation::complete($request, $identity));
        } catch (FederationFailed $e) {
            return $this->failed($request, $e);
        }
    }

    private function provider(string $key): Provider
    {
        return Federation::provider($key) ?? abort(404);
    }

    private function failed(Request $request, FederationFailed $e): Response
    {
        $request->attributes->set(Federation::FAILURE, $e->reason);

        return self::noReferrer(redirect((string) config('eduksx.auth.login_path', '/anmelden'))
            ->with(Federation::FAILURE, __('eduksx::auth.federation_failed')));
    }
}
