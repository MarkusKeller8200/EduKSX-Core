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
 * Gemeinsame Grundprüfung signierter Tokens eines Anbieters: Form, Algorithmus (nur RS256 oder ES256, vor jeder
 * Schlüsselsuche), `kid` aus der Schlüsselmenge, Signatur, `exp` und `nbf`. Aussteller, Empfänger und Art des Tokens
 * prüft, wer sie braucht: {@see IdTokenVerifier}, {@see LogoutToken}, {@see AccessTokenVerifier}.
 *
 * @internal
 */
final class SignedToken
{
    /** @param  array<string, mixed>  $claims */
    private function __construct(public readonly ?string $type, #[\SensitiveParameter] public readonly array $claims) {}

    public static function verify(Provider $provider, #[\SensitiveParameter] string $token): self
    {
        $header = self::header($token);
        $algorithm = $header['alg'] ?? null;
        if (! is_string($algorithm) || ! in_array($algorithm, IdTokenVerifier::ALGORITHMS, true)) {
            throw FederationFailed::because('algorithm');
        }
        $kid = $header['kid'] ?? null;
        if (! is_string($kid) || $kid === '') {
            throw FederationFailed::because('unknown_key');
        }
        $key = Jwks::key($provider, Discovery::metadata($provider), $kid, $algorithm);
        $type = $header['typ'] ?? null;

        return new self(is_string($type) ? strtolower($type) : null, self::decode($token, $kid, $key));
    }

    /**
     * Empfänger aus `aud` (Text oder Liste).
     *
     * @return list<string>
     */
    public function audiences(): array
    {
        $audience = $this->claims['aud'] ?? null;

        return array_values(array_filter(is_array($audience) ? $audience : [$audience], 'is_string'));
    }

    /** Nichtleerer Text eines Claims, höchstens 255 Zeichen; sonst null. */
    public function text(string $claim): ?string
    {
        $value = $this->claims[$claim] ?? null;

        return is_string($value) && $value !== '' && strlen($value) <= 255 ? $value : null;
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
        JWT::$leeway = IdTokenVerifier::leeway();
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
