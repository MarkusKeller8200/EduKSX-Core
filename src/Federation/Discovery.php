<?php

namespace EduKSX\Core\Federation;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Lädt `.well-known/openid-configuration` eines Anbieters (docs/PLAN-OIDC-CLIENT-2026-12.md §2, #217) und hält das
 * Ergebnis `eduksx.federation.discovery_ttl` Sekunden vor (Vorgabe 1 Stunde).
 *
 * - Der Aussteller im Dokument muss genau dem eingerichteten entsprechen (Discovery 1.0 §4.3).
 * - Alle Adressen nur über https; keine Weiterleitungen, kurze Zeitgrenze.
 * - Der Anbieter muss RS256 oder ES256 anbieten.
 * - Misslingt etwas, gilt `FederationFailed` mit `discovery_failed`; nichts wird vorgehalten.
 *
 * @experimental
 */
final class Discovery
{
    public const TIMEOUT = 5;

    public static function metadata(Provider $provider): Metadata
    {
        $key = 'eduksx.federation.discovery.'.$provider->key.'.'.sha1($provider->issuer);
        /** @var array<string, string|null>|null $cached */
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return self::fromArray($provider, $cached);
        }
        $metadata = self::fromArray($provider, self::fetch($provider));
        Cache::put($key, $metadata->toArray(), max(60, (int) config('eduksx.federation.discovery_ttl', 3600)));

        return $metadata;
    }

    /** @return array<string, mixed> */
    private static function fetch(Provider $provider): array
    {
        try {
            $response = Http::acceptJson()->timeout(self::TIMEOUT)->connectTimeout(self::TIMEOUT)->withoutRedirecting()->get($provider->discoveryUrl());
        } catch (ConnectionException $e) {
            throw FederationFailed::because('discovery_failed', $e);
        }
        $data = $response->successful() ? $response->json() : null;
        if (! is_array($data)) {
            throw FederationFailed::because('discovery_failed');
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /** @param  array<string, mixed>  $data */
    private static function fromArray(Provider $provider, array $data): Metadata
    {
        $issuer = $data['issuer'] ?? null;
        if (! is_string($issuer) || rtrim($issuer, '/') !== $provider->issuer) {
            throw FederationFailed::because('discovery_failed');
        }
        $url = function (string $name, bool $required = true) use ($data): ?string {
            $value = $data[$name] ?? null;
            if ($value === null && ! $required) {
                return null;
            }
            if (! is_string($value) || ! self::isHttps($value)) {
                throw FederationFailed::because('discovery_failed');
            }

            return $value;
        };
        if (array_key_exists('id_token_signing_alg_values_supported', $data)) {
            $algorithms = (array) $data['id_token_signing_alg_values_supported'];
            if (array_intersect(IdTokenVerifier::ALGORITHMS, $algorithms) === []) {
                throw FederationFailed::because('discovery_failed');
            }
        }

        return new Metadata(
            $provider->issuer,
            (string) $url('authorization_endpoint'),
            (string) $url('token_endpoint'),
            (string) $url('jwks_uri'),
            $url('end_session_endpoint', false),
        );
    }

    private static function isHttps(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') !== ''
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment']);
    }

    /** Vorgehaltenes Dokument verwerfen (z. B. nach einer Änderung beim Anbieter). */
    public static function forget(Provider $provider): void
    {
        Cache::forget('eduksx.federation.discovery.'.$provider->key.'.'.sha1($provider->issuer));
    }
}
