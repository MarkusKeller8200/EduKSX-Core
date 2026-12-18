<?php

namespace EduKSX\Core\Federation;

use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Schlüsselmenge eines Anbieters (docs/PLAN-OIDC-CLIENT-2026-12.md §2, #217): vorgehalten
 * `eduksx.federation.jwks_ttl` Sekunden (Vorgabe 1 Stunde). Steht eine `kid` nicht in der Menge, wird sie einmal neu
 * geladen (Schlüsselwechsel), danach erst wieder nach `eduksx.federation.jwks_refresh_seconds` (Vorgabe 60): so kann ein
 * Angreifer mit erfundenen `kid` den Anbieter nicht fluten.
 *
 * Antworten höchstens 64 KB und 50 Schlüssel; nach einem misslungenen Abruf gilt dieselbe Sperrfrist.
 *
 * Nur Signaturschlüssel (`use` fehlt oder `sig`), RSA für RS256 und EC mit P-256 für ES256; ein im Schlüssel genanntes
 * `alg` muss zum Token passen.
 *
 * @experimental
 */
final class Jwks
{
    /** Höchstzahl der Schlüssel in einer Menge. */
    public const MAX_KEYS = 50;

    public static function key(Provider $provider, Metadata $metadata, string $kid, string $algorithm): Key
    {
        $cacheKey = self::cacheKey($provider, $metadata);
        /** @var array<string, mixed>|null $set */
        $set = Cache::get($cacheKey);
        $fresh = ! is_array($set);
        if ($fresh) {
            $set = self::load($provider, $metadata);
        }
        $key = self::find($set, $kid, $algorithm);
        if ($key === null && ! $fresh && Cache::add($cacheKey.'.refresh', 1, max(1, (int) config('eduksx.federation.jwks_refresh_seconds', 60)))) {
            $key = self::find(self::load($provider, $metadata), $kid, $algorithm);
        }

        return $key ?? throw FederationFailed::because('unknown_key');
    }

    /**
     * Zahl der brauchbaren Signaturschlüssel (RS256 oder ES256) nach frischem Abruf; für die Probeanmeldung.
     */
    public static function usable(Provider $provider, Metadata $metadata): int
    {
        self::forget($provider, $metadata);
        $count = 0;
        foreach ((array) (self::load($provider, $metadata)['keys'] ?? []) as $jwk) {
            $kid = is_array($jwk) && is_string($jwk['kid'] ?? null) ? $jwk['kid'] : null;
            foreach (IdTokenVerifier::ALGORITHMS as $algorithm) {
                if ($kid !== null && self::find(['keys' => [$jwk]], $kid, $algorithm) !== null) {
                    $count++;
                    break;
                }
            }
        }

        return $count;
    }

    /** Vorgehaltene Schlüssel verwerfen. */
    public static function forget(Provider $provider, Metadata $metadata): void
    {
        Cache::forget(self::cacheKey($provider, $metadata));
    }

    private static function cacheKey(Provider $provider, Metadata $metadata): string
    {
        return 'eduksx.federation.jwks.'.$provider->key.'.'.sha1($metadata->jwksUri);
    }

    /** @return array<string, mixed> */
    private static function load(Provider $provider, Metadata $metadata): array
    {
        return Discovery::guarded(self::cacheKey($provider, $metadata), 'jwks_failed', fn (): array => self::fetch($provider, $metadata));
    }

    /** @return array<string, mixed> */
    private static function fetch(Provider $provider, Metadata $metadata): array
    {
        try {
            $response = Http::acceptJson()->timeout(Discovery::TIMEOUT)->connectTimeout(Discovery::TIMEOUT)->withoutRedirecting()->get($metadata->jwksUri);
        } catch (ConnectionException $e) {
            throw FederationFailed::because('jwks_failed', $e);
        }
        $set = $response->successful() && strlen($response->body()) <= Discovery::MAX_BYTES ? $response->json() : null;
        if (! is_array($set) || ! isset($set['keys']) || ! is_array($set['keys']) || count($set['keys']) > self::MAX_KEYS) {
            throw FederationFailed::because('jwks_failed');
        }
        /** @var array<string, mixed> $set */
        Cache::put(self::cacheKey($provider, $metadata), $set, max(60, (int) config('eduksx.federation.jwks_ttl', 3600)));

        return $set;
    }

    /** @param  array<string, mixed>  $set */
    private static function find(array $set, string $kid, string $algorithm): ?Key
    {
        $type = match ($algorithm) {
            'RS256' => 'RSA',
            'ES256' => 'EC',
            default => null,
        };
        foreach ((array) ($set['keys'] ?? []) as $jwk) {
            if (! is_array($jwk) || ($jwk['kid'] ?? null) !== $kid || ($jwk['kty'] ?? null) !== $type) {
                continue;
            }
            if (($jwk['use'] ?? 'sig') !== 'sig' || (isset($jwk['alg']) && $jwk['alg'] !== $algorithm)) {
                continue;
            }
            if ($type === 'EC' && ($jwk['crv'] ?? null) !== 'P-256') {
                continue;
            }
            try {
                /** @var array<string, mixed> $jwk */
                $key = JWK::parseKey($jwk, $algorithm);
            } catch (Throwable) {
                continue;
            }
            if ($key !== null) {
                return $key;
            }
        }

        return null;
    }
}
