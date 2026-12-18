<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Federation\AuthorizationRequest;
use EduKSX\Core\Federation\Discovery;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationAudit;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\IdentClaims;
use EduKSX\Core\Federation\IdTokenVerifier;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Federation\TokenClient;
use EduKSX\Core\Platform\IdentModules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Anmeldung über OIDC im Browser (docs/PLAN-OIDC-CLIENT-2026-12.md §2, #218). Routen nur mit
 * `eduksx.federation.routes`, unter `eduksx.federation.prefix` (Vorgabe `anmelden/extern`):
 *
 * - `GET {präfix}/{anbieter}` (`eduksx.federation.redirect`): Weiterleitung zum Anbieter mit PKCE, `state`, `nonce`
 * - `GET {präfix}/{anbieter}/rueck` (`eduksx.federation.callback`): Rücksprung; prüft `state` (einmalig),
 *   Rücksprungadresse und `iss`, tauscht den Code, prüft das ID-Token, erneuert die Sitzungs-ID und übergibt die
 *   Identity an Federation::complete().
 * - `GET {präfix}/{anbieter}/bestaetigen` (`eduksx.federation.step-up`): Bestätigung mit dem zweiten Faktor beim Anbieter
 *   der Art `ident` (R7, #221); nur mit laufendem Claim-Zustand dieser Sitzung. Der Rücksprung ersetzt nur die Claims.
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

    /** Bestätigung mit dem zweiten Faktor beim Anbieter (R7, #221, P221-11). */
    public function stepUp(Request $request, string $provider): Response
    {
        $config = $this->provider($provider);
        if (! $config->isIdent() || ! $config->secondFactor || ! IdentClaims::active($request, $config)) {
            abort(403);
        }
        try {
            $metadata = Discovery::metadata($config);
        } catch (FederationFailed $e) {
            return $this->failed($request, $e);
        }

        return self::noReferrer(redirect()->away(AuthorizationRequest::start($request, $config, $metadata, route('eduksx.federation.callback', ['provider' => $config->key]), stepUp: true)));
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
            $tokens = TokenClient::exchangeTokens($config, $metadata, $code, $pending['verifier'], $pending['redirect_uri']);
            [$identity, $profile, $claims] = IdTokenVerifier::verifyWithClaims($config, $tokens->idToken, $pending['nonce']);
            if ($pending['step_up']) {
                // Bestätigung (R7): nur die Claims ersetzen, keine neue Anmeldung
                IdentClaims::completeStepUp($request, $config, $claims, $tokens, $pending['nonce'], $pending['at']);
                $request->session()->regenerate();

                return self::noReferrer(redirect()->intended('/'));
            }
        } catch (FederationFailed $e) {
            return $this->failed($request, $e);
        }
        $request->session()->regenerate();
        IdentModules::forget($request->session());

        try {
            $guard = Auth::guard(config('eduksx.federation.guard'));
            $before = $guard->user();
            $response = Federation::complete($request, $identity, $profile);
            // Modulliste aus Ident nur nach einer neuen, erfolgreichen Anmeldung, nie bei offener Verknüpfung und nie in die
            // Sitzung einer schon angemeldeten Person, wenn der Abschluss niemanden angemeldet hat (#232, N4)
            $after = $guard->user();
            if ($after !== null && $after !== $before && FederatedLogin::pending($request) === null) {
                IdentModules::refresh($request->session(), $identity, $tokens);
                // Claims für die Zugriffsprüfung (#221): nur Art ident, verschlüsselt ausserhalb der Sitzung (P3a)
                IdentClaims::store($request, $config, $claims, $tokens, $pending['nonce'], (string) $after->getAuthIdentifier());
            }

            return self::noReferrer($response);
        } catch (FederationFailed $e) {
            return $this->failed($request, $e);
        }
    }

    private function provider(string $key): Provider
    {
        return Federation::provider($key) ?? abort(404);
    }

    /**
     * Abmelden (`POST {präfix}/abmelden`, Plan §3 und Auflage P8): Zuerst endet die Sitzung im Modul, danach folgt die
     * Abmeldung beim Anbieter (RP-initiated Logout mit `client_id` und `post_logout_redirect_uri`, ohne
     * `id_token_hint`, weil kein Token gespeichert wird). Antwortet der Anbieter nicht, bleibt es bei der beendeten
     * Sitzung im Modul.
     */
    public function logout(Request $request): Response
    {
        $key = $request->session()->get(Federation::SESSION_PROVIDER);
        IdentClaims::forget($request);   // Claims und Refresh-Token weg, Widerruf beim Anbieter (P221-5, P221-6)
        $guard = config('eduksx.federation.guard');
        Auth::guard(is_string($guard) && $guard !== '' ? $guard : null)->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // nur ein Pfad im eigenen Modul, nie eine fremde Adresse (keine offene Weiterleitung)
        $path = (string) config('eduksx.federation.after_logout', '/');
        $after = url(str_starts_with($path, '/') && ! str_starts_with($path, '//') && ! str_contains($path, '\\') ? $path : '/');
        $provider = is_string($key) ? Federation::provider($key) : null;
        if ($provider !== null) {
            try {
                $endpoint = Discovery::metadata($provider)->endSessionEndpoint;
            } catch (Throwable) {   // jeder Fehler beim Anbieter: die Sitzung im Modul ist schon beendet
                $endpoint = null;
            }
            if ($endpoint !== null) {
                $query = http_build_query(['client_id' => $provider->clientId, 'post_logout_redirect_uri' => $after], '', '&', PHP_QUERY_RFC3986);

                return self::noReferrer(redirect()->away($endpoint.(str_contains($endpoint, '?') ? '&' : '?').$query));
            }
        }

        return self::noReferrer(redirect($after));
    }

    private function failed(Request $request, FederationFailed $e): Response
    {
        $request->attributes->set(Federation::FAILURE, $e->reason);
        FederationAudit::record('login.failed', $request->route('provider') !== null ? (string) $request->route('provider') : null, null, $e->reason);

        return self::noReferrer(redirect((string) config('eduksx.auth.login_path', '/anmelden'))
            ->with(Federation::FAILURE, __('eduksx::auth.federation_failed')));
    }
}
