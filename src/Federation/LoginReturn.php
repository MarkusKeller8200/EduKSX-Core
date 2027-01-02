<?php

namespace EduKSX\Core\Federation;

use Closure;
use Illuminate\Http\Request;
use SensitiveParameter;

/**
 * Rücksprung vom Anbieter auswerten, ohne ein Konto zu suchen (#514): Zustand der Anfrage einmalig holen, Antwort prüfen, Code
 * tauschen, ID-Token prüfen. Einziger Weg dafür: `FederationController::callback()` und {@see Federation::receive()} bauen beide
 * darauf auf.
 *
 * {@see open()} wirft nie, damit nach einem Fehler bekannt ist, was begonnen wurde ({@see isStepUp()}) und welche Token zu
 * widerrufen sind ({@see tokens()}).
 *
 * @internal
 */
final class LoginReturn
{
    private ?TokenSet $tokens = null;

    /** @var (Closure(array<string, mixed>, string): bool)|null */
    private static ?Closure $operatorClaim = null;

    /**
     * @param  array<mixed>  $query
     * @param  array{provider: string, nonce: string, verifier: string, redirect_uri: string, at: int, step_up: bool, fresh_login: bool, link_for: ?string, organization: ?string, link_label: bool, account_offer: ?string, profile_refresh: ?string, confirm_for: ?string, chosen: bool}|null  $pending
     */
    private function __construct(
        private readonly Request $request,
        private readonly Provider $provider,
        #[SensitiveParameter] private readonly array $query,
        #[SensitiveParameter] private readonly ?array $pending,
    ) {}

    public static function open(Request $request, Provider $provider): self
    {
        $query = $request->query->all();
        // `code` und `state` nicht weitertragen: Laravel merkt sich sonst die volle Adresse als «vorherige URL» in der
        // Sitzung (Auflage P3); die Rücksprungadresse wird ohne Abfrage verglichen
        $request->query->replace([]);
        $request->server->set('QUERY_STRING', '');

        return new self($request, $provider, $query, AuthorizationRequest::pull($request, is_string($query['state'] ?? null) ? $query['state'] : ''));
    }

    /**
     * @return array{0: Identity, 1: array<string, ?string>, 2: array<string, mixed>} Identität, freigegebene Profilangaben, Claims (nur Art `ident`)
     *
     * @throws FederationFailed
     */
    public function evaluate(): array
    {
        $pending = $this->pending;
        if ($pending === null || ! hash_equals($pending['provider'], $this->provider->key)) {
            throw FederationFailed::because('state');
        }
        if (! hash_equals($pending['redirect_uri'], $this->request->url())) {
            throw FederationFailed::because('redirect_uri');
        }
        if (array_key_exists('error', $this->query)) {
            throw in_array($this->query['error'], ['server_error', 'temporarily_unavailable'], true) ? FederationFailed::outage('denied') : FederationFailed::because('denied');   // RFC 6749 4.1.2.1
        }
        $iss = $this->query['iss'] ?? null;
        if ($iss !== null && $iss !== $this->provider->issuer) {
            throw FederationFailed::because('issuer');   // RFC 9207: Antwort eines anderen Anbieters
        }
        $code = $this->query['code'] ?? null;
        if (! is_string($code) || $code === '' || strlen($code) > 4096) {
            throw FederationFailed::because('malformed');
        }
        $this->tokens = TokenClient::exchangeTokens($this->provider, Discovery::metadata($this->provider), $code, $pending['verifier'], $pending['redirect_uri']);
        $result = IdTokenVerifier::verifyWithClaims($this->provider, $this->tokens->idToken, $pending['nonce'], null, $pending['at']);
        if ($pending['fresh_login'] && ! $result[0]->freshFactor) {
            throw FederationFailed::because('login_not_fresh');   // offene Sitzung beim Anbieter statt neuer Anmeldung (#419)
        }
        if ($result[2] !== [] && self::$operatorClaim !== null) {
            $result[0] = $result[0]->withPlatformOperator((self::$operatorClaim)($result[2], $this->provider->clientId));
        }

        return $result;
    }

    /**
     * Nennt das geprüfte Token von Ident die Betriebsrolle dieses Moduls? Setzt der CoreServiceProvider (#563).
     *
     * @internal
     *
     * @param  (Closure(array<string, mixed>, string): bool)|null  $check  Claims und Client-ID
     */
    public static function operatorClaimUsing(?Closure $check): void
    {
        self::$operatorClaim = $check;
    }

    /** Beim Start angeforderte Organisation (#439); ohne Anforderung gilt jede. */
    public function assertRequestedOrganization(Identity $identity): void
    {
        $mark = $this->pending['organization'] ?? null;
        if ($mark !== null && ($identity->organizationId === null || ! hash_equals($mark, AuthorizationRequest::organizationMark((string) $this->query['state'], $identity->organizationId)))) {
            throw FederationFailed::because('organization_mismatch');
        }
    }

    public function tokens(): ?TokenSet
    {
        return $this->tokens;
    }

    public function isStepUp(): bool
    {
        return $this->pending !== null && $this->pending['step_up'];
    }

    /** Zweite Anfrage für Name und Adresse eines bestehenden Kontos (FA9, #686)? */
    public function isProfileRefresh(): bool
    {
        return ($this->pending['profile_refresh'] ?? null) !== null;
    }

    /** Gab es zu `state` eine begonnene Anfrage dieser Sitzung? */
    public function isKnown(): bool
    {
        return $this->pending !== null;
    }

    /**
     * Angaben der Anfrage; erst nach einem erfolgreichen {@see evaluate()}.
     *
     * @return array{provider: string, nonce: string, verifier: string, redirect_uri: string, at: int, step_up: bool, fresh_login: bool, link_for: ?string, organization: ?string, link_label: bool, account_offer: ?string, profile_refresh: ?string, confirm_for: ?string, chosen: bool}
     */
    public function pending(): array
    {
        return $this->pending ?? throw FederationFailed::because('state');
    }
}
