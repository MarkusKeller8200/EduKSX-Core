<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use Throwable;

/**
 * Prüft das ID-Token eines Anbieters (docs/PLAN-OIDC-CLIENT-2026-12.md §3, Regeln 1, 6 und 7; OpenID Connect Core 1.0
 * §3.1.3.7; #217). Die Signatur prüft `firebase/php-jwt` (Entscheid A), alles andere dieser Baustein:
 *
 * - Algorithmus fest RS256 oder ES256; `none`, HS* und alle anderen werden vor jeder Schlüsselsuche abgewiesen.
 * - `kid` ist Pflicht und muss in der Schlüsselmenge des Anbieters stehen (Jwks).
 * - `iss` genau der eingerichtete Aussteller; `aud` enthält die Client-ID; bei mehreren Empfängern ist `azp` Pflicht,
 *   und ein vorhandenes `azp` muss die Client-ID sein.
 * - `exp` und `iat` Pflicht, `nbf` falls vorhanden; Toleranz `eduksx.federation.leeway` Sekunden, höchstens 60.
 * - `nonce` Pflicht und gleich dem Wert aus der Sitzung.
 * - Entra: `tid` gleich der eingerichteten Mandanten-ID, `oid` Pflicht.
 * - Google: `hd` Pflicht und eine der freigegebenen Domänen (#353); `hd` wird nur geprüft, nie gespeichert (Auflage R6).
 *   Die E-Mail-Adresse spielt dafür keine Rolle.
 * - Faktor des Anbieters aus `acr`/`amr` nur als Ergebnis ({@see ProviderFactor}); frisch nur mit geprüfter `auth_time`.
 *
 * Ergebnis ist nur eine Identity; alle übrigen Claims werden verworfen (Auflage P2). Token und `nonce` sind
 * `#[\SensitiveParameter]` und erscheinen nie in Fehlerspuren (P3).
 *
 * @experimental
 */
final class IdTokenVerifier
{
    public const ALGORITHMS = ['RS256', 'ES256'];

    public const MAX_LEEWAY = 60;

    public static function verify(Provider $provider, #[\SensitiveParameter] string $idToken, #[\SensitiveParameter] string $expectedNonce): Identity
    {
        return self::verifyWithProfile($provider, $idToken, $expectedNonce)[0];
    }

    /**
     * Wie verify(); zusätzlich die freigegebenen Profilangaben ({@see ProfileClaims}, #184 F2), getrennt von der
     * Identität, damit sie nie mit ihr in die Sitzung gelangen (Auflage Q2).
     *
     * `$freshSince`: Start einer Anmeldung mit `max_age` (Unix-Zeit, #353). Dann ist `Identity::$freshFactor` nur wahr,
     * wenn `auth_time` vorliegt, nicht vor diesem Start (abzüglich Toleranz) und nicht in der Zukunft liegt. Fehlt der
     * Beleg, scheitert die Anmeldung nicht; die Bestätigung gilt dann nur nicht als frisch.
     *
     * @return array{0: Identity, 1: array<string, ?string>}
     */
    public static function verifyWithProfile(Provider $provider, #[\SensitiveParameter] string $idToken, #[\SensitiveParameter] string $expectedNonce, ?int $freshSince = null): array
    {
        $result = self::verifyWithClaims($provider, $idToken, $expectedNonce, null, $freshSince);

        return [$result[0], $result[1]];
    }

    /**
     * Wie verifyWithProfile(); zusätzlich, nur bei der Art `ident`, die geprüften Claims für `Access\IdentClaims` (#221).
     * Bei allen anderen Anbietern ist das dritte Element leer (Auflage P2).
     *
     * `$expectedNonce` null heisst Erneuerung mit dem Refresh-Token (OpenID Connect Core 1.0 §12.2): dann ist `nonce`
     * nicht verlangt; ist es da, muss sein SHA-256 gleich `$nonceHash` der ersten Anmeldung sein.
     *
     * @return array{0: Identity, 1: array<string, ?string>, 2: array<string, mixed>}
     */
    public static function verifyWithClaims(Provider $provider, #[\SensitiveParameter] string $idToken, #[\SensitiveParameter] ?string $expectedNonce, ?string $nonceHash = null, ?int $freshSince = null): array
    {
        $header = self::header($idToken);
        $algorithm = $header['alg'] ?? null;
        if (! is_string($algorithm) || ! in_array($algorithm, self::ALGORITHMS, true)) {
            throw FederationFailed::because('algorithm');
        }
        $kid = $header['kid'] ?? null;
        if (! is_string($kid) || $kid === '') {
            throw FederationFailed::because('unknown_key');
        }
        $metadata = Discovery::metadata($provider);
        $key = Jwks::key($provider, $metadata, $kid, $algorithm);

        $claims = self::decode($idToken, $kid, $key);

        if (($claims['iss'] ?? null) !== $provider->issuer) {
            throw FederationFailed::because('issuer');
        }
        $audience = $claims['aud'] ?? null;
        $audiences = is_string($audience) ? [$audience] : (is_array($audience) ? $audience : []);
        if (! in_array($provider->clientId, $audiences, true)) {
            throw FederationFailed::because('audience');
        }
        $azp = $claims['azp'] ?? null;
        if ((count($audiences) > 1 && $azp === null) || ($azp !== null && $azp !== $provider->clientId)) {
            throw FederationFailed::because('azp');
        }
        if (! is_numeric($claims['exp'] ?? null) || ! is_numeric($claims['iat'] ?? null)) {
            throw FederationFailed::because('claims');
        }
        $nonce = $claims['nonce'] ?? null;
        if ($expectedNonce !== null) {
            if ($expectedNonce === '' || ! is_string($nonce) || ! hash_equals($expectedNonce, $nonce)) {
                throw FederationFailed::because('nonce');
            }
        } elseif ($nonce !== null && (! is_string($nonce) || $nonceHash === null || ! hash_equals($nonceHash, hash('sha256', $nonce)))) {
            throw FederationFailed::because('nonce');
        }
        $subject = $claims['sub'] ?? null;
        if (! is_string($subject) || $subject === '' || strlen($subject) > 255) {
            throw FederationFailed::because('claims');
        }

        $tenantId = null;
        $objectId = null;
        if ($provider->kind === ProviderKind::Entra) {
            $tenantId = is_string($claims['tid'] ?? null) ? strtolower($claims['tid']) : null;
            if ($tenantId === null || $tenantId !== $provider->tenantId) {
                throw FederationFailed::because('tenant');
            }
            $objectId = is_string($claims['oid'] ?? null) ? strtolower($claims['oid']) : null;
            if ($objectId === null || preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $objectId) !== 1) {
                throw FederationFailed::because('claims');
            }
        }

        if ($provider->kind === ProviderKind::Google) {
            $hd = $claims['hd'] ?? null;
            if (! is_string($hd) || ! in_array(strtolower($hd), $provider->domains, true)) {
                throw FederationFailed::because('domain');
            }
        }

        return [new Identity(
            $provider->key,
            $provider->issuer,
            $subject,
            ProviderFactor::proven($provider, $claims),
            $freshSince !== null && self::fresh($claims['auth_time'] ?? null, $freshSince),
            is_string($claims['sid'] ?? null) && $claims['sid'] !== '' ? $claims['sid'] : null,
            $tenantId,
            $objectId,
            self::organization($provider, $claims),
        ), ProfileClaims::from($provider, $claims), $provider->isIdent() ? $claims : []];
    }

    /**
     * Zielorganisation aus `eduksx_roles.organization_id`, nur beim Anbieter für Ident (#232). Ein Token gilt für genau
     * eine Organisation (spec/v2/oidc-claims); fehlt sie oder ist sie keine UUID: null (dann Stufe 1, Auflage N6).
     *
     * @param  array<string, mixed>  $claims
     */
    private static function organization(Provider $provider, array $claims): ?string
    {
        if (! $provider->isIdent() && $provider->key !== config('eduksx.federation.ident_provider')) {
            return null;
        }
        $roles = $claims['eduksx_roles'] ?? null;
        $id = is_array($roles) ? ($roles['organization_id'] ?? null) : null;

        return is_string($id) && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', strtolower($id)) === 1 ? strtolower($id) : null;
    }

    /** `auth_time` liegt nach dem Start der Anmeldung (Toleranz leeway()) und nicht in der Zukunft. */
    private static function fresh(mixed $authTime, int $since): bool
    {
        if (! is_int($authTime) && ! (is_float($authTime) && floor($authTime) === $authTime)) {
            return false;
        }
        $authTime = (int) $authTime;

        return $authTime >= $since - self::leeway() && $authTime <= CarbonImmutable::now()->getTimestamp() + self::leeway();
    }

    public static function leeway(): int
    {
        return max(0, min(self::MAX_LEEWAY, (int) config('eduksx.federation.leeway', self::MAX_LEEWAY)));
    }

    /** @return array<string, mixed> */
    private static function header(#[\SensitiveParameter] string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || strlen($token) > 16384) {
            throw FederationFailed::because('malformed');
        }
        try {
            $header = json_decode(JWT::urlsafeB64Decode($parts[0]), true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw FederationFailed::because('malformed');
        }
        if (! is_array($header)) {
            throw FederationFailed::because('malformed');
        }

        /** @var array<string, mixed> $header */
        return $header;
    }

    /** @return array<string, mixed> */
    private static function decode(#[\SensitiveParameter] string $token, string $kid, Key $key): array
    {
        $timestamp = JWT::$timestamp;
        $leeway = JWT::$leeway;
        JWT::$timestamp = CarbonImmutable::now()->getTimestamp();
        JWT::$leeway = self::leeway();
        try {
            $payload = JWT::decode($token, [$kid => $key]);
        } catch (ExpiredException) {
            throw FederationFailed::because('expired');
        } catch (BeforeValidException) {
            throw FederationFailed::because('not_yet_valid');
        } catch (SignatureInvalidException) {
            throw FederationFailed::because('signature');
        } catch (Throwable) {
            throw FederationFailed::because('malformed');
        } finally {
            JWT::$timestamp = $timestamp;
            JWT::$leeway = $leeway;
        }

        /** @var array<string, mixed> */
        return json_decode((string) json_encode($payload), true);
    }
}
