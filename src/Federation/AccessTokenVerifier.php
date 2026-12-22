<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;

/**
 * Zugriffstoken eines Dienstes aus Client Credentials (KONZEPT-PLATTFORM S2, API-Standard C1; RFC 9068; #417). Die
 * Signatur prüft {@see SignedToken}; danach gilt hier:
 *
 * - `typ` fehlt, ist `JWT` (Zitadel) oder `at+jwt` (RFC 9068).
 * - `iss` genau der eingerichtete Aussteller; `aud` enthält die Zielgruppe der API dieses Moduls.
 * - `exp`, `iat`, `jti`, `sub` und `client_id` Pflicht; Laufzeit höchstens 5 Minuten (R18). Ein gesperrter Dienst
 *   verliert den Zugang damit spätestens nach 5 Minuten, dazu höchstens die Toleranz der Uhren (`leeway`).
 * - Kein Token einer Person: Bei Zitadel tragen ID-Tokens denselben `typ`, eine `client_id` und dieselbe Zielgruppe.
 *   Verlangt wird deshalb der Beleg der Brücke, dass es ein Dienst ist: `actor` = `service` in `eduksx_roles` oder
 *   `eduksx_platform` (nie eine andere Art daneben). Zusätzlich abgewiesen wird jedes Token mit einem Claim, den nur
 *   Anmeldungen, Abmeldungen oder Stellvertretung haben ({@see PERSON_CLAIMS}).
 * - `scope` nennt die Rechte (RFC 9068 §2.2.3); ohne `scope` hat das Token keine. Die Brücke stellt nur Rechte aus, die dem
 *   Dienst zugewiesen sind, nie bloss angeforderte.
 *
 * @experimental
 */
final readonly class AccessTokenVerifier
{
    public const MAX_LIFETIME = 300;

    /** Zitadel verlängert `exp` und verkürzt `iat` um die Uhrentoleranz des Clients (je 0 bis 5 Sekunden). */
    private const ISSUER_SKEW = 10;

    public const PERSON_CLAIMS = ['nonce', 'auth_time', 'at_hash', 'c_hash', 'sid', 'amr', 'azp', 'events', 'act'];

    private const TYPES = ['jwt', 'at+jwt', 'application/at+jwt'];

    /**
     * @param  list<string>  $scopes  wie im Token, noch nicht mit den Scopes des Moduls abgeglichen
     * @param  string|null  $organizationId  Organisation des Dienstes (`eduksx_roles.organization_id`); null = keine
     */
    private function __construct(
        public string $subject,
        public array $scopes,
        public int $expiresAt,
        public ?string $organizationId,
    ) {}

    public static function verify(Provider $provider, string $audience, #[\SensitiveParameter] string $token): self
    {
        if ($audience === '') {
            throw FederationFailed::because('not_configured');
        }
        $verified = SignedToken::verify($provider, $token);
        $claims = $verified->claims;
        if (($claims['iss'] ?? null) !== $provider->issuer) {
            throw FederationFailed::because('issuer');
        }
        if (! in_array($audience, $verified->audiences(), true)) {
            throw FederationFailed::because('audience');
        }
        if (($verified->type !== null && ! in_array($verified->type, self::TYPES, true))
            || array_intersect_key($claims, array_flip(self::PERSON_CLAIMS)) !== []
            || ! self::service($claims)) {
            throw FederationFailed::because('token_type');
        }
        $issuedAt = $claims['iat'] ?? null;
        $expiresAt = $claims['exp'] ?? null;
        $subject = $verified->text('sub');
        if (! is_int($issuedAt) || ! is_int($expiresAt) || $subject === null
            || $verified->text('client_id') === null || $verified->text('jti') === null
            || $expiresAt - $issuedAt > self::MAX_LIFETIME + self::ISSUER_SKEW) {
            throw FederationFailed::because('claims');
        }
        if ($issuedAt > CarbonImmutable::now()->getTimestamp() + IdTokenVerifier::leeway()) {
            throw FederationFailed::because('not_yet_valid');
        }

        $scope = $claims['scope'] ?? '';
        $scopes = is_string($scope) ? (preg_split('/ +/', trim($scope), -1, PREG_SPLIT_NO_EMPTY) ?: []) : [];

        $organization = $claims['eduksx_roles']['organization_id'] ?? null;
        if ($organization !== null && (! is_string($organization) || preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $organization) !== 1)) {
            throw FederationFailed::because('claims');
        }

        return new self($subject, array_values(array_unique($scopes)), $expiresAt, $organization !== null ? strtolower($organization) : null);
    }

    /**
     * Nennt mindestens ein Claim der Brücke die Art «Dienst» und keiner eine andere?
     *
     * @param  array<string, mixed>  $claims
     */
    private static function service(array $claims): bool
    {
        $present = array_filter([$claims['eduksx_roles'] ?? null, $claims['eduksx_platform'] ?? null], fn (mixed $claim): bool => $claim !== null);
        foreach ($present as $claim) {
            if (! is_array($claim) || ($claim['actor'] ?? null) !== 'service') {
                return false;
            }
        }

        return $present !== [];
    }
}
