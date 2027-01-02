<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Security\PseudonymousKey;
use Firebase\JWT\JWT;
use Illuminate\Http\Request;

/**
 * Beginn der Anmeldung beim Anbieter: Authorization Code mit PKCE (S256), `state` und `nonce`
 * (docs/PLAN-OIDC-CLIENT-2026-12.md §2 und §3 Regeln 1 und 5; #218).
 *
 * - `state`, `nonce` und der PKCE-Wert liegen nur in der Sitzung (Auflage P3) und gelten genau einmal: pull() entfernt
 *   den Eintrag, auch wenn die Anmeldung danach scheitert.
 * - Höchstens fünf offene Anmeldungen je Sitzung (mehrere Fenster), jede höchstens 10 Minuten.
 * - Zweite Anfrage für ein neues Konto ({@see startAccount()}, #489): nur die Scopes für Name und Adresse, kein Refresh-Token.
 * - Die Rücksprungadresse wird mitgemerkt und beim Rücksprung verglichen.
 *
 * @experimental
 */
final class AuthorizationRequest
{
    public const SESSION = 'eduksx.federation.pending';

    public const MAX_PENDING = 5;

    public const TTL = 600;

    /** Bestätigung mit dem zweiten Faktor beim Anbieter (R7, #221): frische Anmeldung verlangen; `acr_values` wertet kein Anbieter aus (#402). */
    public const STEP_UP_PARAMETERS = ['prompt' => 'login', 'max_age' => '0'];

    /** Der Anbieter fragt nach dem Konto, statt die offene Sitzung zu nehmen (#508). */
    public const CHOOSE_ACCOUNT_PARAMETERS = ['prompt' => 'select_account'];

    /** Scope, mit dem ein Modul bei Ident die Organisation des Tokens anfordert (E23, EduKSX-Ident `ClaimsController`). */
    public const ORGANIZATION_SCOPE = 'urn:eduksx:org:';

    /** Weiterleitungsadresse zum Anbieter; merkt den Zustand in der Sitzung. Mit `$stepUp` als Bestätigung (R7), mit `$freshLogin` als neue Anmeldung ({@see Federation::start()}, #419); `$linkFor`: Konto, das verknüpft werden soll ({@see Federation::startLink()}); `$organizationId`: Organisation, für die das Token gelten soll, nur Art `ident` (#439); `$linkLabel`: Bezeichnung des Kontos beim Anbieter anfordern ({@see LinkLabel}, #455); `$chooseAccount`: nach dem Konto fragen (#508); `$confirmFor`: Merkmal der Identität, deren bestehendes Konto danach bestätigt wird (#426). */
    public static function start(Request $request, Provider $provider, Metadata $metadata, string $redirectUri, bool $stepUp = false, bool $freshLogin = false, ?string $linkFor = null, ?string $organizationId = null, bool $linkLabel = false, bool $chooseAccount = false, ?string $confirmFor = null): string
    {
        $labelScope = $linkLabel ? LinkLabel::scope($provider) : null;
        $scopes = [...$provider->scopes, ...array_diff([$labelScope ?? ''], $provider->scopes, [''])];

        return self::url($request, $provider, $metadata, $redirectUri, $scopes, $organizationId, $stepUp || $freshLogin,
            ['step_up' => $stepUp, 'fresh_login' => $freshLogin, 'link_for' => $linkFor] + ($labelScope !== null ? ['link_label' => true] : [])
            + ($confirmFor !== null ? ['confirm_for' => $confirmFor] : []) + ($chooseAccount && ! $stepUp && ! $freshLogin ? ['chosen' => true] : []), $chooseAccount);
    }

    /**
     * Zweite Anfrage nach der bestätigten Hinweisseite (FA8, #489): Name und Adresse für das neue Konto, gebunden an diese Seite
     * und ihre Organisation. Verlangt keine neue Anmeldung und kein Refresh-Token (`offline_access` fehlt).
     */
    public static function startAccount(Request $request, Provider $provider, Metadata $metadata, string $redirectUri, AccountOffer $offer): string
    {
        $scopes = [...array_diff($provider->scopes, [Provider::OFFLINE_SCOPE]), ...ProfileClaims::scopes(ProfileClaims::accountClaims())];

        return self::url($request, $provider, $metadata, $redirectUri, $scopes, $offer->identity->organizationId, false, ['account_offer' => $offer->handle]);
    }

    /**
     * Zweite Anfrage für ein bestehendes Konto (FA9, #686): nur die Scopes für die nachzuführenden Angaben, kein Refresh-Token.
     *
     * @param  list<string>  $claims
     */
    public static function startProfile(Request $request, Provider $provider, Metadata $metadata, string $redirectUri, array $claims, ?string $organizationId, string $handle): string
    {
        $scopes = [...array_diff($provider->scopes, [Provider::OFFLINE_SCOPE]), ...ProfileClaims::scopes($claims)];

        return self::url($request, $provider, $metadata, $redirectUri, $scopes, $organizationId, false, ['profile_refresh' => $handle]);
    }

    /**
     * @param  array<int, string>  $scopes
     * @param  array<string, mixed>  $purpose  Angaben zum Zweck der Anfrage für den Rücksprung
     */
    private static function url(Request $request, Provider $provider, Metadata $metadata, string $redirectUri, array $scopes, ?string $organizationId, bool $reauthenticate, array $purpose, bool $chooseAccount = false): string
    {
        $state = self::random();
        $nonce = self::random();
        $verifier = self::random();

        $pending = self::pending($request);
        $pending[$state] = ['provider' => $provider->key, 'nonce' => $nonce, 'verifier' => $verifier, 'redirect_uri' => $redirectUri, 'at' => CarbonImmutable::now()->getTimestamp()]
            + ($organizationId !== null ? ['organization' => self::organizationMark($state, $organizationId)] : [])
            + $purpose;
        $request->session()->put(self::SESSION, array_slice($pending, -self::MAX_PENDING, null, true));

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $provider->clientId,
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', [...$scopes, ...($organizationId !== null ? [self::ORGANIZATION_SCOPE.strtolower($organizationId)] : [])]),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::challenge($verifier),
            'code_challenge_method' => 'S256',
        ] + ($reauthenticate ? self::STEP_UP_PARAMETERS : ($chooseAccount ? self::CHOOSE_ACCOUNT_PARAMETERS : [])), '', '&', PHP_QUERY_RFC3986);

        return $metadata->authorizationEndpoint.(str_contains($metadata->authorizationEndpoint, '?') ? '&' : '?').$query;
    }

    /**
     * Zustand zu `state` holen und sofort entfernen (einmalig). Null, wenn unbekannt oder abgelaufen.
     *
     * @return array{provider: string, nonce: string, verifier: string, redirect_uri: string, at: int, step_up: bool, fresh_login: bool, link_for: ?string, organization: ?string, link_label: bool, account_offer: ?string, profile_refresh: ?string, confirm_for: ?string, chosen: bool}|null
     */
    public static function pull(Request $request, #[\SensitiveParameter] string $state): ?array
    {
        $pending = self::pending($request);
        $entry = $state !== '' ? ($pending[$state] ?? null) : null;
        unset($pending[$state]);
        $request->session()->put(self::SESSION, $pending);
        if (! is_array($entry)) {
            return null;
        }

        return [
            'provider' => (string) $entry['provider'],
            'nonce' => (string) $entry['nonce'],
            'verifier' => (string) $entry['verifier'],
            'redirect_uri' => (string) $entry['redirect_uri'],
            'at' => (int) ($entry['at'] ?? 0),
            'step_up' => ($entry['step_up'] ?? false) === true,
            'fresh_login' => ($entry['fresh_login'] ?? false) === true,
            'link_for' => is_string($entry['link_for'] ?? null) ? $entry['link_for'] : null,
            'organization' => is_string($entry['organization'] ?? null) ? $entry['organization'] : null,
            'link_label' => ($entry['link_label'] ?? false) === true,
            'account_offer' => is_string($entry['account_offer'] ?? null) ? $entry['account_offer'] : null,
            'profile_refresh' => is_string($entry['profile_refresh'] ?? null) ? $entry['profile_refresh'] : null,
            'confirm_for' => is_string($entry['confirm_for'] ?? null) ? $entry['confirm_for'] : null,
            'chosen' => ($entry['chosen'] ?? false) === true,
        ];
    }

    /**
     * Merkmal der verlangten Organisation für den Vergleich beim Rücksprung: in der Sitzung steht nie ihre UUID (Auflage Q7),
     * und derselbe Wert wiederholt sich nicht, weil `state` eingeht.
     */
    public static function organizationMark(#[\SensitiveParameter] string $state, string $organizationId): string
    {
        return PseudonymousKey::of('eduksx-federation-organization', $state.'|'.strtolower($organizationId));
    }

    /** PKCE: S256-Ableitung des Prüfwerts (RFC 7636 §4.2). */
    public static function challenge(#[\SensitiveParameter] string $verifier): string
    {
        return JWT::urlsafeB64Encode(hash('sha256', $verifier, true));
    }

    /** @return array<string, array<string, mixed>> */
    private static function pending(Request $request): array
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $pending = (array) $request->session()->get(self::SESSION, []);

        /** @var array<string, array<string, mixed>> */
        return array_filter($pending, fn ($entry): bool => is_array($entry) && $now - (int) ($entry['at'] ?? 0) <= self::TTL);
    }

    private static function random(): string
    {
        return JWT::urlsafeB64Encode(random_bytes(32));
    }
}
