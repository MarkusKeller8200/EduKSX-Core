<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\AccountOffer;
use EduKSX\Core\Federation\AuthorizationRequest;
use EduKSX\Core\Federation\Discovery;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\FederatedSessions;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationAudit;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\IdTokenVerifier;
use EduKSX\Core\Federation\LinkLabel;
use EduKSX\Core\Federation\OpenLogin;
use EduKSX\Core\Federation\PasskeyEnforcement;
use EduKSX\Core\Federation\ProfileClaims;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Federation\ProviderFactor;
use EduKSX\Core\Federation\TokenClient;
use EduKSX\Core\Federation\TokenSet;
use EduKSX\Core\Platform\IdentModules;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Anmeldung über OIDC im Browser (docs/PLAN-OIDC-CLIENT-2026-12.md §2, #218). Routen nur mit
 * `eduksx.federation.routes`, unter `eduksx.federation.prefix` (Vorgabe `anmelden/extern`):
 *
 * - `GET {präfix}/{anbieter}` (`eduksx.federation.redirect`): Weiterleitung zum Anbieter mit PKCE, `state`, `nonce`
 *   (mit `?konto=waehlen` fragt der Anbieter nach dem Konto, #508)
 * - `GET {präfix}/{anbieter}/rueck` (`eduksx.federation.callback`): Rücksprung; prüft `state` (einmalig),
 *   Rücksprungadresse und `iss`, tauscht den Code, prüft das ID-Token, erneuert die Sitzungs-ID und übergibt die
 *   Identity an Federation::complete().
 * - `GET {präfix}/{anbieter}/bestaetigen` (`eduksx.federation.step-up`): frische Bestätigung des zweiten Faktors beim
 *   Anbieter (#353), nur für Anbieter mit `second_factor` und nur in einer Sitzung, die über diesen Anbieter angemeldet
 *   ist. Anfrage mit `prompt=login` und `max_age=0`; gültig nur mit `amr` = `mfa` und `auth_time` nach dem Start, und nur
 *   für das Konto der laufenden Sitzung. Danach gilt `Auth\StepUp` als bestätigt; sonst bleibt der eigene Faktor (Hinweis
 *   unter `status` auf der Bestätigungsseite). Grenze: `prompt=login` belegt eine frische Anmeldung; ob der zweite
 *   Faktor dabei neu eingegeben wurde, bestimmt der Anbieter (z. B. gemerkte MFA bei Entra). Toleranz bei `auth_time`
 *   wie beim Token (höchstens 60 Sekunden).
 *   Das Modul bietet den Weg auf seiner Bestätigungsseite an, wenn `Federation::provider()` `second_factor` hat.
 *   Bei der Art `ident` (#221) ersetzt der Rücksprung zusätzlich die Claims (`Access\IdentClaims::completeStepUp()`,
 *   auch mit `amr` = `mfa`); verlangt einen laufenden Claim-Zustand dieser Sitzung.
 *
 * Fehler führen zurück zur Anmeldeseite (`eduksx.auth.login_path`) mit einem allgemeinen Hinweis; der Grund steht nur
 * als fester Code in FederationFailed. Keine Tokens in Sitzung, Datenbank oder Protokoll (Auflage P3).
 *
 * @experimental
 */
final class FederationController
{
    /** `?konto=waehlen`: nach dem Konto fragen; die Adresse stellt {@see otherAccount()} aus (#508). */
    private const CHOOSE = 'waehlen';

    public function redirect(Request $request, string $provider): Response
    {
        $config = $this->provider($provider);
        try {
            return Federation::start($request, $config->key, chooseAccount: $request->query('konto') === self::CHOOSE);
        } catch (FederationFailed $e) {
            return $this->failed($request, $e);
        }
    }

    /** Frische Bestätigung des zweiten Faktors beim Anbieter (#353; Art ident: R7, #221, P221-11). */
    public function stepUp(Request $request, string $provider): Response
    {
        $config = $this->provider($provider);
        if (! $config->secondFactor && PasskeyEnforcement::stepUpProvider($request) === $config->key) {
            return $this->stepUpFailed($request, $config, FederationFailed::because('passkey_recognition_off'));
        }
        $allowed = $config->isIdent()
            ? $config->secondFactor && IdentClaims::active($request, $config)
            : $config->secondFactor && self::user() !== null && $request->session()->get(Federation::SESSION_PROVIDER) === $config->key;
        if (! $allowed) {
            abort(403);
        }
        try {
            $metadata = Discovery::metadata($config);
        } catch (FederationFailed $e) {
            return $this->stepUpFailed($request, $config, $e);
        }

        return self::noReferrer(redirect()->away(AuthorizationRequest::start($request, $config, $metadata, route('eduksx.federation.callback', ['provider' => $config->key]), stepUp: true, organizationId: $config->isIdent() ? IdentClaims::organization($request, $config->key) : null)));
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
        $pending = null;
        $tokens = null;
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
            [$identity, $profile, $claims] = IdTokenVerifier::verifyWithClaims($config, $tokens->idToken, $pending['nonce'], null, $pending['at']);
            if ($pending['fresh_login'] && ! $identity->freshFactor) {
                throw FederationFailed::because('login_not_fresh');   // offene Sitzung beim Anbieter statt neuer Anmeldung (#419)
            }
            if ($pending['fresh_login'] && $request->session()->get(Federation::SESSION_REAUTHENTICATE) === $config->key) {
                $request->session()->forget(Federation::SESSION_REAUTHENTICATE);   // erst jetzt: eine abgebrochene Anmeldung zählt nicht (#518)
            }
            if (! $pending['step_up']) {
                self::assertOrganization($config, $identity, $pending['organization'], (string) ($query['state'] ?? ''));
                IdentClaims::assertAccepted($config, $claims);
                if (Federation::loginOnly($config)) {
                    $identity = $identity->withoutOrganization();   // die Sitzung ist an keine gebunden, auch nicht im Protokoll (OA5)
                }
            }
        } catch (FederationFailed $e) {
            if ($tokens !== null) {
                IdentClaims::revokeUnused($request, $config, $tokens);   // ID-Token abgewiesen (#405)
            }
            if ($pending !== null && ! $pending['step_up']) {
                self::dropOffer($request);   // kein zweiter Versuch mit derselben Hinweisseite, auch nicht nach der Anmeldung einer anderen Person (FA8, #489)
            }

            return $pending !== null && $pending['step_up'] ? $this->stepUpFailed($request, $config, $e) : $this->failed($request, $e);
        } catch (Throwable $e) {
            if ($tokens !== null) {
                IdentClaims::revokeUnused($request, $config, $tokens);   // unerwarteter Fehler: Token nicht zurücklassen (#409)
            }
            if ($pending !== null && ! $pending['step_up']) {
                self::dropOffer($request);
            }

            throw $e;
        }
        if ($pending['step_up']) {
            return $config->isIdent()
                ? $this->completeIdentStepUp($request, $config, $identity, $claims, $tokens, $pending['nonce'], $pending['at'])
                : $this->completeStepUp($request, $config, $identity);
        }
        $request->attributes->set(FederatedLogin::CHOSEN, $pending['chosen']);
        $request->attributes->set(FederatedLogin::ORGANIZATION_REQUESTED, $pending['organization'] !== null);
        if ($pending['account_offer'] !== null) {
            return $this->completeAccount($request, $config, $identity, $claims, $tokens, $pending['account_offer']);
        }
        $kept = false;

        try {
            PasskeyEnforcement::assert($config, $claims);   // vor jeder Sitzung und jeder offenen Verknüpfung (PM8, #396)
            if ($pending['link_label'] && ($label = LinkLabel::from($config, $claims)) !== null) {
                $request->attributes->set(Federation::LINK_LABEL, $label);   // nur im Speicher dieser Anfrage (#455)
            }
            $request->session()->regenerate();
            IdentModules::forget($request->session());
            $guard = Auth::guard(config('eduksx.federation.guard'));
            $before = $guard->user();
            if ($pending['link_for'] !== null) {
                // Verknüpfen aus einer angemeldeten Sitzung: nie anlegen, nie das Konto wechseln (#419)
                $response = FederatedLogin::link($request, $identity, Federation::accounts() ?? throw FederationFailed::because('not_configured'), $pending['link_for']);
            } else {
                $assignment = IdentClaims::assignment($config, $claims);
                if (($config->isIdent() && $assignment === null) || ($pending['confirm_for'] !== null && hash_equals($pending['confirm_for'], FederatedLogin::confirmationMark($identity)))) {
                    // Gäste und «nur Anmeldung»: nur bestehende Konten; nach der wiederholten Anmeldung direkt zur Bestätigung (#426)
                    $request->attributes->set(FederatedLogin::NO_ACCOUNT, true);
                }
                $response = Federation::complete($request, $identity, $profile, $assignment);
            }
            // Modulliste aus Ident nur nach einer neuen, erfolgreichen Anmeldung, nie bei offener Verknüpfung und nie in die
            // Sitzung einer schon angemeldeten Person, wenn der Abschluss niemanden angemeldet hat (#232, N4)
            $after = $guard->user();
            if ($after !== null && $after !== $before && FederatedLogin::pending($request) === null) {
                IdentModules::refresh($request->session(), $identity, $tokens);
                // Claims für die Zugriffsprüfung (#221): nur Art ident, verschlüsselt ausserhalb der Sitzung (P3a)
                IdentClaims::store($request, $config, $claims, $tokens, $pending['nonce'], (string) $after->getAuthIdentifier());
                $kept = true;
            } elseif ($request->attributes->get(AccountOffer::OPENED) === true) {
                IdentClaims::hold($request, $config, $claims, $tokens, $pending['nonce']);   // bis zum Anlegen des Kontos (FA8, AB2, #489)
                $kept = true;
            }
            if ($request->attributes->get(AccountOffer::OPENED) !== true) {
                self::dropOffer($request);   // Hinweisseite einer früheren Anmeldung, allenfalls einer anderen Person
            }

            return self::noReferrer($response);
        } catch (FederationFailed $e) {
            self::dropOffer($request);

            return $this->failed($request, $e, $e->reason === 'passkey_required' ? IdentityLinks::accountForSubject($identity->issuer, $identity->subject) : null);
        } finally {
            if (! $kept) {
                IdentClaims::revokeUnused($request, $config, $tokens);   // niemand angemeldet: Token wird nicht gebraucht (#405)
            }
        }
    }

    /**
     * Zweite Anfrage nach der Hinweisseite abschliessen (FA8, #489): Konto anlegen und die Person der ersten Anfrage anmelden. Das
     * Token dieser Anfrage wird nie aufbewahrt; für Zugriffsprüfung und Abmelden gilt das minimale der ersten (AB2). Ein eigener
     * Abschluss (completeUsing) läuft dabei nicht.
     *
     * @param  array<string, mixed>  $claims
     */
    private function completeAccount(Request $request, Provider $config, Identity $identity, #[\SensitiveParameter] array $claims, TokenSet $tokens, string $handle): Response
    {
        $adopted = false;
        try {
            $offer = AccountOffer::pull($request, $handle);
            if ($offer === null || ! IdentClaims::held($request)) {
                throw FederationFailed::because('account_offer_expired');
            }
            PasskeyEnforcement::assert($config, $claims);
            $request->session()->regenerate();
            IdentModules::forget($request->session());
            $response = FederatedLogin::createAccount($request, $offer, $identity, Federation::accounts() ?? throw FederationFailed::because('not_configured'), ProfileClaims::forAccount($claims), IdentClaims::assignment($config, $claims));
            // nur in die Sitzung der Person, der das Konto gehört: Meldet das Modul erst nach seinem eigenen Faktor an, ist hier noch
            // niemand oder jemand anderes angemeldet
            $account = Federation::currentAccount();
            if ($account !== null && FederatedLogin::pending($request) === null && $account === IdentityLinks::accountFor($offer->identity)) {
                $adopted = IdentClaims::adopt($request, $config, $account);
            }

            return self::noReferrer($response);
        } catch (FederationFailed $e) {
            return $this->failed($request, $e);
        } finally {
            IdentClaims::revokeUnused($request, $config, $tokens);   // nicht verlangt, aber allenfalls geliefert
            if (! $adopted) {
                IdentClaims::releaseHeld($request);
            }
        }
    }

    /** Offene Hinweisseite samt den minimalen Tokens der ersten Anfrage verwerfen (#489). */
    private static function dropOffer(Request $request): void
    {
        AccountOffer::close($request);
        IdentClaims::releaseHeld($request);
    }

    /**
     * Erwartete Organisation (#439), vor dem Anlegen, Verknüpfen und Anmelden: die beim Start angeforderte und die feste
     * Vorgabe, wie sie jetzt gilt. Eine Bestätigung vergleicht stattdessen mit den Claims der Sitzung.
     */
    private static function assertOrganization(Provider $config, Identity $identity, ?string $mark, #[\SensitiveParameter] string $state): void
    {
        $actual = $identity->organizationId;
        $fixed = Federation::expectedOrganization($config);
        if (($mark !== null && ($actual === null || ! hash_equals($mark, AuthorizationRequest::organizationMark($state, $actual))))
            || ($fixed !== null && ($actual === null || $fixed !== strtolower($actual)))) {
            throw FederationFailed::because('organization_mismatch');
        }
    }

    /**
     * Bestätigung abschliessen (#353): gleiche Person wie in der Sitzung, Faktor belegt und frisch. Keine neue Anmeldung,
     * nur `StepUp::confirmedByProvider()` und eine neue Sitzungs-ID.
     */
    private function completeStepUp(Request $request, Provider $config, Identity $identity): Response
    {
        $user = self::user();
        $accountId = $user !== null ? (string) $user->getAuthIdentifier() : null;
        try {
            if ($accountId === null || $request->session()->get(Federation::SESSION_PROVIDER) !== $config->key) {
                throw FederationFailed::because('step_up_failed');
            }
            $linked = IdentityLinks::accountFor($identity);
            if ($linked === null || ! hash_equals($accountId, $linked)) {
                throw FederationFailed::because('subject_mismatch');
            }
            if (! $identity->providerFactor || ! $identity->freshFactor) {
                throw FederationFailed::because('step_up_failed');
            }
        } catch (FederationFailed $e) {
            return $this->stepUpFailed($request, $config, $e);
        }
        $request->session()->regenerate();
        FederatedSessions::extend($request, $identity);
        $complete = StepUp::confirmedByProvider($request, $user);
        FederationAudit::record('step_up.succeeded', $config->key, $accountId, providerFactor: true, organizationId: $identity->organizationId);

        return self::noReferrer(redirect()->intended((string) config('eduksx.step_up.home', '/'))->with('status', __($complete ? 'eduksx::auth.step_up_confirmed' : 'eduksx::auth.step_up_required')));
    }

    /**
     * Bestätigung bei Ident (R7, #221, P221-11): gleiches Subjekt und gleiche Organisation, `amr` = `mfa`, `auth_time`
     * nach dem Start; ersetzt die Claims (neuer Griff) und gilt auch als Bestätigung im Modul
     * (`StepUp::confirmedByProvider()`).
     *
     * @param  array<string, mixed>  $claims
     */
    private function completeIdentStepUp(Request $request, Provider $config, Identity $identity, array $claims, TokenSet $tokens, string $nonce, int $startedAt): Response
    {
        try {
            IdentClaims::completeStepUp($request, $config, $claims, $tokens, $nonce, $startedAt);
        } catch (FederationFailed $e) {
            IdentClaims::revokeUnused($request, $config, $tokens);   // die laufende Sitzung behält ihr eigenes Token (#405)

            return self::user() === null ? $this->failed($request, $e, message: $e->reason === 'organization_mismatch' ? (string) __('eduksx::auth.federation_organization_changed') : null) : $this->stepUpFailed($request, $config, $e);
        } catch (Throwable $e) {
            IdentClaims::revokeUnused($request, $config, $tokens);   // unerwarteter Fehler; ein schon übernommenes Token bleibt (#409)

            throw $e;
        }
        $request->session()->regenerate();
        FederatedSessions::extend($request, $identity);
        $user = self::user();
        $complete = $user !== null && StepUp::confirmedByProvider($request, $user, passkey: ProviderFactor::passkey($config, $claims));

        return self::noReferrer(redirect()->intended((string) config('eduksx.step_up.home', '/'))->with('status', __($complete ? 'eduksx::auth.step_up_confirmed' : 'eduksx::auth.step_up_required')));
    }

    /** Bestätigung gescheitert: angemeldet bleiben, zurück zur Bestätigung des Moduls (eigener Faktor). */
    private function stepUpFailed(Request $request, Provider $config, FederationFailed $e): Response
    {
        $user = self::user();
        FederationAudit::record('step_up.failed', $config->key, $user !== null ? (string) $user->getAuthIdentifier() : null, $e->reason, organizationId: IdentClaims::organization($request, $config->key));
        // bei eingeschalteter Passkey-Durchsetzung führt die Bestätigungsseite wieder zum Anbieter: nicht im Kreis schicken (#396)
        $again = PasskeyEnforcement::stepUpProvider($request) !== null;
        $target = ! $again && Route::has('eduksx.step-up') ? route('eduksx.step-up') : url($again ? (string) config('eduksx.step_up.home', '/') : '/');

        return self::noReferrer(redirect($target)->with(['status' => self::message($e, (string) __($again ? 'eduksx::auth.federation_step_up_repeat' : 'eduksx::auth.federation_step_up_failed'))] + self::setupLink($e)));
    }

    private static function user(): ?Authenticatable
    {
        $guard = config('eduksx.federation.guard');

        return Auth::guard(is_string($guard) && $guard !== '' ? $guard : null)->user();
    }

    private function provider(string $key): Provider
    {
        return Federation::provider($key) ?? abort(404);
    }

    /**
     * Abmelden (`POST {präfix}/abmelden`, Plan §3 und Auflage P8): Zuerst endet die Sitzung im Modul, danach folgt die
     * Abmeldung beim Anbieter. Ident beendet seine Sitzung ohne Rückfrage, anhand des ID-Tokens und von Server zu Server
     * (KONZEPT-ANMELDUNG §4c, #456); gelingt das nicht, führt eine Seite mit Hinweis zur Abmeldung dort (AB7). Bei den
     * übrigen Anbietern folgt die Weiterleitung mit `client_id` und `post_logout_redirect_uri`. Antwortet der Anbieter
     * nicht, bleibt es bei der beendeten Sitzung im Modul.
     */
    public function logout(Request $request): Response
    {
        $key = $request->session()->get(Federation::SESSION_PROVIDER);
        $user = self::user();
        // Abmelden protokollieren (#353, FA6): Anbieter und Konto-ID; gilt für diesen Weg. Module, die eine über einen
        // Anbieter angemeldete Sitzung anders beenden, schreiben `logout.succeeded` mit FederationAudit::record() selbst.
        if (is_string($key) && $user !== null) {
            FederationAudit::record('logout.succeeded', $key, (string) $user->getAuthIdentifier(), organizationId: IdentClaims::organization($request, $key));
        }
        $taken = IdentClaims::take($request);   // Claims und Token weg (P221-5)
        $held = IdentClaims::takeHeld($request);   // offene Hinweisseite in derselben Sitzung (#489)
        AccountOffer::close($request);
        $guard = config('eduksx.federation.guard');
        Auth::guard(is_string($guard) && $guard !== '' ? $guard : null)->logout();
        $again = $request->session()->get(Federation::SESSION_REAUTHENTICATE);
        Federation::invalidate($request->session());

        // nur ein Pfad im eigenen Modul, nie eine fremde Adresse (keine offene Weiterleitung)
        $path = (string) config('eduksx.federation.after_logout', '/');
        IdentClaims::revokeTaken($held);
        $after = url(str_starts_with($path, '/') && ! str_starts_with($path, '//') && ! str_contains($path, '\\') ? $path : '/');
        $provider = is_string($key) ? Federation::provider($key) : null;
        if ($provider !== null) {
            IdentClaims::revokeTaken($taken);   // erst jetzt, die Sitzung im Modul ist beendet (P221-6, AB6)
            $hint = $taken !== null && $taken['provider'] === $key ? $taken['id_token'] ?? null : null;
            if ($hint !== null && TokenClient::endSession($provider, $hint, $after)) {
                OpenLogin::close();
                if ($again === $provider->key) {
                    $request->session()->forget(Federation::SESSION_REAUTHENTICATE);
                }

                return self::noReferrer(redirect($after)->with('status', __('eduksx::auth.federation_logout_done')));
            }
            if ($provider->isIdent()) {
                // Die Sitzung dort kann noch offen sein: Im selben Browser gelangt niemand ohne neue Anmeldung hinein (#518, AB7).
                // Nur Ident belegt eine neue Anmeldung sicher; bei anderen Anbietern bliebe die Person sonst ausgesperrt
                $request->session()->put(Federation::SESSION_REAUTHENTICATE, $provider->key);
            }
            try {
                $endpoint = $provider->isIdent() ? TokenClient::identEndSession($provider) : Discovery::metadata($provider)->endSessionEndpoint;
            } catch (Throwable) {   // jeder Fehler beim Anbieter: die Sitzung im Modul ist schon beendet
                $endpoint = null;
            }
            if ($endpoint !== null) {
                $query = http_build_query(['client_id' => $provider->clientId, 'post_logout_redirect_uri' => $after], '', '&', PHP_QUERY_RFC3986);
                $location = $endpoint.(str_contains($endpoint, '?') ? '&' : '?').$query;

                return self::noReferrer($provider->isIdent()
                    ? response()->view((string) config('eduksx.federation.logout_view', 'eduksx::federation-logout'), ['continue' => $location, 'home' => $after])
                    : redirect()->away($location));
            }

            return self::noReferrer(redirect($after)->with('status', __('eduksx::auth.federation_logout_open')));
        }

        return self::noReferrer(redirect($after));
    }

    /** Hinweis zur Passkey-Pflicht (PM3, PM8); sonst der übergebene Text. */
    private static function message(FederationFailed $e, string $default): string
    {
        return match ($e->reason) {
            'passkey_required' => (string) __('eduksx::auth.federation_passkey_required'),
            'passkey_claim_missing', 'passkey_recognition_off' => (string) __('eduksx::auth.federation_disrupted'),
            default => $default,
        };
    }

    /** @return array<string, string> Adresse der Einrichtung beim Anmeldedienst, nur bei `passkey_required` */
    private static function setupLink(FederationFailed $e): array
    {
        $url = config('eduksx.federation.passkey_setup_url');

        return $e->reason === 'passkey_required' && is_string($url) && str_starts_with($url, 'https://') ? [Federation::PASSKEY_SETUP => $url] : [];
    }

    /**
     * @param  ?string  $accountId  nur bei `passkey_required` (PM8); sonst bleibt das Konto aus dem Eintrag
     * @param  ?string  $message  eigener Hinweis an die Person
     */
    private function failed(Request $request, FederationFailed $e, ?string $accountId = null, ?string $message = null): Response
    {
        $request->attributes->set(Federation::FAILURE, $e->reason);
        // der Anbieter behielte sonst seine Sitzung ohne den verlangten Faktor; nur Ident belegt eine neue Anmeldung sicher
        if (in_array($e->reason, ['passkey_required', 'passkey_claim_missing', 'passkey_recognition_off'], true)
            || ($e->reason === 'factor_missing' && Federation::provider((string) $request->route('provider'))?->isIdent() === true)) {
            $request->session()->put(Federation::SESSION_REAUTHENTICATE, (string) $request->route('provider'));
        }
        FederationAudit::record('login.failed', $request->route('provider') !== null ? (string) $request->route('provider') : null, $accountId, $e->reason);   // nie mit Organisation (AI2)

        return self::noReferrer(redirect((string) config('eduksx.auth.login_path', '/anmelden'))
            ->with([Federation::FAILURE => self::message($e, $message ?? $e->message())] + self::setupLink($e) + ($message === null ? self::otherAccount($request, $e) : [])));
    }

    /**
     * «Mit einem anderen Konto anmelden» (#508): Der Anbieter nähme sonst wieder seine offene Sitzung, und jeder Versuch endete gleich.
     * Nicht für eine angemeldete Person: Beim Verknüpfen führte der Link zu einer gewöhnlichen Anmeldung statt zum Verknüpfen.
     *
     * @return array<string, string>
     */
    private static function otherAccount(Request $request, FederationFailed $e): array
    {
        $provider = $request->route('provider');

        return $e->refusesAccount() && is_string($provider) && self::user() === null ? [Federation::OTHER_ACCOUNT => route('eduksx.federation.redirect', ['provider' => $provider, 'konto' => self::CHOOSE])] : [];
    }
}
