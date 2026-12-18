<?php

namespace EduKSX\Core\Tests\Feature\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Federation\Discovery;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\IdTokenVerifier;
use EduKSX\Core\Federation\Provider;
use EduKSX\Core\Tests\TestCase;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Discovery, Schlüssel und Prüfung des ID-Tokens (docs/PLAN-OIDC-CLIENT-2026-12.md §3 Regeln 1, 6, 7; #217). Schlüssel
 * werden je Lauf erzeugt; alle Werte sind erfunden (Auflage P9).
 */
final class IdTokenVerifierTest extends TestCase
{
    private const ISSUER = 'https://id.example.test';

    private const TENANT = '0193a1b2-0000-7000-8000-00000000e001';

    private const OID = '0193a1b2-0000-7000-8000-00000000f001';

    private const NONCE = 'nonce-0001';

    /** @var array<string, OpenSSLAsymmetricKey> */
    private static array $keys = [];

    /** @var list<array<string, mixed>> */
    private array $published = [];

    private int $jwksCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T03:00:00Z'));
        $this->published = [$this->jwk('rsa-1')];
        $this->fakeProvider(self::ISSUER);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function fakeProvider(string $issuer, ?string $documentIssuer = null, array $extra = []): void
    {
        Http::fake([
            $issuer.'/.well-known/openid-configuration' => fn () => Http::response($extra + [
                'issuer' => $documentIssuer ?? $issuer,
                'authorization_endpoint' => $issuer.'/authorize',
                'token_endpoint' => $issuer.'/token',
                'jwks_uri' => $issuer.'/keys',
                'end_session_endpoint' => $issuer.'/logout',
                'id_token_signing_alg_values_supported' => ['RS256', 'ES256'],
            ]),
            $issuer.'/keys' => function () {
                $this->jwksCalls++;

                return Http::response(['keys' => $this->published]);
            },
        ]);
    }

    private static function privateKey(string $kid): OpenSSLAsymmetricKey
    {
        return self::$keys[$kid] ??= str_starts_with($kid, 'ec')
            ? openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'])
            : openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    }

    /** @return array<string, mixed> */
    private function jwk(string $kid): array
    {
        $details = openssl_pkey_get_details(self::privateKey($kid));
        if (str_starts_with($kid, 'ec')) {
            // OpenSSL lässt führende Nullbytes weg; RFC 7518 §6.2.1.2 verlangt volle 32 Bytes (#250)
            $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
            $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

            return ['kty' => 'EC', 'crv' => 'P-256', 'kid' => $kid, 'use' => 'sig', 'x' => JWT::urlsafeB64Encode($x), 'y' => JWT::urlsafeB64Encode($y)];
        }

        return ['kty' => 'RSA', 'kid' => $kid, 'use' => 'sig', 'n' => JWT::urlsafeB64Encode($details['rsa']['n']), 'e' => JWT::urlsafeB64Encode($details['rsa']['e'])];
    }

    /** @param  array<string, mixed>  $claims */
    private function token(array $claims = [], string $kid = 'rsa-1', ?string $alg = null): string
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $claims += ['iss' => self::ISSUER, 'aud' => 'client-1', 'sub' => 'sub-0001', 'iat' => $now, 'exp' => $now + 300, 'nonce' => self::NONCE];
        $claims = array_filter($claims, fn ($value) => $value !== null);

        return JWT::encode($claims, self::privateKey($kid), $alg ?? (str_starts_with($kid, 'ec') ? 'ES256' : 'RS256'), $kid);
    }

    private function generic(): Provider
    {
        return Provider::fromArray('gen', ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1']);
    }

    private function assertRefused(string $reason, string $token, ?Provider $provider = null, string $nonce = self::NONCE): void
    {
        try {
            IdTokenVerifier::verify($provider ?? $this->generic(), $token, $nonce);
            $this->fail("Erwartet: {$reason}");
        } catch (FederationFailed $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringNotContainsString('sub-0001', $e->getMessage());
            if (strlen($token) > 20) {
                $this->assertStringNotContainsString($token, (string) $e, 'Token in der Fehlerspur');
            }
        }
    }

    public function test_acr_und_amr_nur_mit_freigabe_als_zweiter_faktor(): void
    {
        $identity = IdTokenVerifier::verify($this->generic(), $this->token(['acr' => 'mfa', 'amr' => ['pwd', 'mfa']]), self::NONCE);

        $this->assertFalse($identity->providerFactor, 'ab Werk aus (R6)');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: bool}> */
    public static function belege(): array
    {
        return [
            'amr mit mfa' => [['amr' => ['pwd', 'mfa']], true],
            'amr ohne mfa' => [['amr' => ['pwd', 'otp']], false],
            'nur acr mfa' => [['acr' => 'mfa'], false],
            'amr als Text' => [['amr' => 'mfa'], false],
            'ohne Beleg' => [[], false],
        ];
    }

    /** @param  array<string, mixed>  $claims */
    #[DataProvider('belege')]
    public function test_faktor_des_anbieters_nur_mit_mfa_in_amr(array $claims, bool $expected): void
    {
        $provider = Provider::fromArray('gen', ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1', 'second_factor' => true]);

        $identity = IdTokenVerifier::verify($provider, $this->token($claims), self::NONCE);

        $this->assertSame($expected, $identity->providerFactor);
        $this->assertFalse($identity->freshFactor, 'ohne max_age nie frisch');
    }

    public function test_entra_belegt_den_faktor_ueber_amr(): void
    {
        $issuer = 'https://login.microsoftonline.com/'.self::TENANT.'/v2.0';
        $this->fakeProvider($issuer);
        $entra = Provider::fromArray('entra', ['kind' => 'entra', 'tenant_id' => self::TENANT, 'client_id' => 'client-1', 'second_factor' => true]);
        $base = ['iss' => $issuer, 'tid' => self::TENANT, 'oid' => self::OID];

        $this->assertTrue(IdTokenVerifier::verify($entra, $this->token($base + ['amr' => ['pwd', 'mfa']]), self::NONCE)->providerFactor);
        $this->assertFalse(IdTokenVerifier::verify($entra, $this->token($base + ['amr' => ['pwd']]), self::NONCE)->providerFactor);
        $this->assertFalse(IdTokenVerifier::verify($entra, $this->token($base + ['acr' => '1']), self::NONCE)->providerFactor, 'acr aus v1.0 zählt nicht');
    }

    public function test_frischer_faktor_nur_mit_auth_time_nach_dem_start(): void
    {
        $provider = Provider::fromArray('gen', ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1', 'second_factor' => true]);
        $now = CarbonImmutable::now()->getTimestamp();
        $since = $now - 30;
        $fresh = fn (array $claims): bool => IdTokenVerifier::verifyWithProfile($provider, $this->token(['amr' => ['mfa']] + $claims), self::NONCE, $since)[0]->freshFactor;

        $this->assertTrue($fresh(['auth_time' => $now - 5]));
        $this->assertTrue($fresh(['auth_time' => $since - 60]), 'Toleranz');
        $this->assertFalse($fresh(['auth_time' => $since - 61]), 'alte Anmeldung beim Anbieter');
        $this->assertFalse($fresh(['auth_time' => $now + 61]), 'in der Zukunft');
        $this->assertFalse($fresh(['auth_time' => (string) $now]), 'kein Zahlwert');
        $this->assertFalse($fresh([]), 'ohne auth_time');
    }

    public function test_google_verlangt_eine_freigegebene_domaene(): void
    {
        $this->fakeProvider(Provider::GOOGLE_ISSUER);
        $google = Provider::fromArray('google', ['kind' => 'google', 'client_id' => 'client-1', 'domains' => ['schule.example']]);
        $base = ['iss' => Provider::GOOGLE_ISSUER];

        $identity = IdTokenVerifier::verify($google, $this->token($base + ['hd' => 'Schule.Example', 'amr' => ['mfa']]), self::NONCE);
        $this->assertSame('sub-0001', $identity->subject);
        $this->assertFalse($identity->providerFactor, 'Google belegt nie einen Faktor');
        $this->assertStringNotContainsString('schule.example', strtolower(serialize($identity)), 'hd wird nicht gespeichert (R6)');

        $this->assertRefused('domain', $this->token($base), $google);
        $this->assertRefused('domain', $this->token($base + ['hd' => 'andere.example']), $google);
        $this->assertRefused('domain', $this->token($base + ['hd' => 'sub.schule.example']), $google);
        $this->assertRefused('domain', $this->token($base + ['hd' => ['schule.example']]), $google);
        // gleiche E-Mail-Domäne ohne hd (privates Konto) genügt nicht
        $this->assertRefused('domain', $this->token($base + ['email' => 'person@schule.example', 'email_verified' => true]), $google);
    }

    public function test_gueltiges_token_ergibt_nur_die_identitaet(): void
    {
        $provider = Provider::fromArray('gen', ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1', 'second_factor' => true]);
        $identity = IdTokenVerifier::verify($provider, $this->token(['email' => 'person@example.test', 'name' => 'Erfunden', 'acr' => 'urn:geheim-acr', 'amr' => ['pwd', 'mfa'], 'sid' => 'sid-1']), self::NONCE);

        $this->assertSame('gen', $identity->provider);
        $this->assertSame(self::ISSUER, $identity->issuer);
        $this->assertSame('sub-0001', $identity->subject);
        $this->assertTrue($identity->providerFactor);
        $this->assertSame('sid-1', $identity->sid);
        $this->assertNull($identity->tenantId);
        foreach (['person@example.test', 'urn:geheim-acr', 'pwd'] as $raw) {
            $this->assertStringNotContainsString($raw, serialize($identity), 'nur das Ergebnis (R6)');
        }
    }

    public function test_es256_wird_angenommen(): void
    {
        $this->published[] = $this->jwk('ec-1');

        $this->assertSame('sub-0001', IdTokenVerifier::verify($this->generic(), $this->token([], 'ec-1'), self::NONCE)->subject);
    }

    public function test_es256_mit_fuehrender_null_in_der_koordinate(): void
    {
        for ($i = 0; $i < 5000 && ! isset(self::$keys['ec-null']); $i++) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $ec = $key !== false ? (openssl_pkey_get_details($key)['ec'] ?? null) : null;
            if (is_array($ec) && (strlen($ec['x']) < 32 || strlen($ec['y']) < 32)) {
                self::$keys['ec-null'] = $key;
            }
        }
        $this->assertArrayHasKey('ec-null', self::$keys, 'Schlüssel mit führender Null gefunden');
        $this->published[] = $this->jwk('ec-null');

        $this->assertSame('sub-0001', IdTokenVerifier::verify($this->generic(), $this->token([], 'ec-null'), self::NONCE)->subject);
    }

    public function test_alg_none_und_hs256_werden_abgelehnt(): void
    {
        $header = JWT::urlsafeB64Encode('{"alg":"none","kid":"rsa-1"}');
        $body = JWT::urlsafeB64Encode((string) json_encode(['iss' => self::ISSUER, 'aud' => 'client-1', 'sub' => 'sub-0001', 'nonce' => self::NONCE]));
        $this->assertRefused('algorithm', $header.'.'.$body.'.');

        $hs = JWT::encode(['iss' => self::ISSUER, 'aud' => 'client-1', 'sub' => 'sub-0001', 'nonce' => self::NONCE], 'geheim-geheim-geheim-geheim-geheim', 'HS256', 'rsa-1');
        $this->assertRefused('algorithm', $hs);
        $this->assertRefused('algorithm', $this->token([], 'rsa-1', 'RS512'));
        $this->assertSame(0, $this->jwksCalls, 'vor der Schlüsselsuche abgewiesen');
    }

    public function test_falsche_signatur_und_falscher_schluesseltyp(): void
    {
        $token = $this->token();
        [$h, $b] = explode('.', $token);
        $other = explode('.', $this->token(['sub' => 'sub-0002']))[2];
        $this->assertRefused('signature', $h.'.'.$b.'.'.$other);
    }

    public function test_schluessel_fuer_anderen_algorithmus_oder_zweck_wird_nicht_verwendet(): void
    {
        // RS256 im Kopf, aber der veröffentlichte Schlüssel «rsa-1» ist für ES256 bzw. zum Verschlüsseln gekennzeichnet
        $this->published = [['alg' => 'ES256'] + $this->jwk('rsa-1'), ['use' => 'enc'] + $this->jwk('rsa-2')];
        $this->assertRefused('unknown_key', $this->token());
        $this->assertRefused('unknown_key', $this->token([], 'rsa-2'));
    }

    public function test_unbekannter_schluessel_und_schluesselwechsel(): void
    {
        $this->assertSame('sub-0001', IdTokenVerifier::verify($this->generic(), $this->token(), self::NONCE)->subject);
        $this->assertSame(1, $this->jwksCalls);

        // unbekannter Schlüssel: ein Neuabruf, dann Sperrfrist
        $this->assertRefused('unknown_key', $this->token([], 'rsa-9'));
        $this->assertRefused('unknown_key', $this->token([], 'rsa-9'));
        $this->assertSame(2, $this->jwksCalls);

        // Schlüsselwechsel nach Ablauf der Sperrfrist: neuer Schlüssel wird nachgeladen
        $this->published = [$this->jwk('rsa-2')];
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(61));
        $this->assertSame('sub-0001', IdTokenVerifier::verify($this->generic(), $this->token([], 'rsa-2'), self::NONCE)->subject);
        $this->assertSame(3, $this->jwksCalls);
    }

    public function test_ohne_kid_abgelehnt(): void
    {
        $token = JWT::encode(['iss' => self::ISSUER], self::privateKey('rsa-1'), 'RS256');

        $this->assertRefused('unknown_key', $token);
    }

    public function test_aussteller_audience_und_azp(): void
    {
        $this->assertRefused('issuer', $this->token(['iss' => 'https://other.example.test']));
        $this->assertRefused('audience', $this->token(['aud' => 'client-2']));
        $this->assertRefused('azp', $this->token(['aud' => ['client-1', 'client-2']]));
        $this->assertRefused('azp', $this->token(['azp' => 'client-2']));
        $this->assertSame('sub-0001', IdTokenVerifier::verify($this->generic(), $this->token(['aud' => ['client-1', 'client-2'], 'azp' => 'client-1']), self::NONCE)->subject);
    }

    public function test_zeit_mit_hoechstens_60_sekunden_toleranz(): void
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $this->assertSame('sub-0001', IdTokenVerifier::verify($this->generic(), $this->token(['exp' => $now - 30]), self::NONCE)->subject);
        $this->assertRefused('expired', $this->token(['exp' => $now - 61]));
        $this->assertRefused('not_yet_valid', $this->token(['nbf' => $now + 61]));
        $this->assertRefused('claims', $this->token(['exp' => null]));
        $this->assertRefused('claims', $this->token(['iat' => null]));

        config(['eduksx.federation.leeway' => 600]);
        $this->assertSame(60, IdTokenVerifier::leeway());
        $this->assertRefused('expired', $this->token(['exp' => $now - 61]));
    }

    public function test_nonce_und_subjekt(): void
    {
        $this->assertRefused('nonce', $this->token(['nonce' => 'nonce-0002']));
        $this->assertRefused('nonce', $this->token(['nonce' => null]));
        $this->assertRefused('nonce', $this->token(), null, '');
        $this->assertRefused('claims', $this->token(['sub' => '']));
        $this->assertRefused('malformed', 'kein.token');
    }

    public function test_entra_prueft_den_mandanten(): void
    {
        $issuer = 'https://login.microsoftonline.com/'.self::TENANT.'/v2.0';
        $this->fakeProvider($issuer);
        $entra = Provider::fromArray('entra', ['kind' => 'entra', 'tenant_id' => self::TENANT, 'client_id' => 'client-1']);

        $identity = IdTokenVerifier::verify($entra, $this->token(['iss' => $issuer, 'tid' => self::TENANT, 'oid' => self::OID]), self::NONCE);
        $this->assertSame(self::TENANT, $identity->tenantId);
        $this->assertSame(self::OID, $identity->objectId);

        $this->assertRefused('tenant', $this->token(['iss' => $issuer, 'tid' => '0193a1b2-0000-7000-8000-00000000e002', 'oid' => self::OID]), $entra);
        $this->assertRefused('tenant', $this->token(['iss' => $issuer, 'oid' => self::OID]), $entra);
        $this->assertRefused('claims', $this->token(['iss' => $issuer, 'tid' => self::TENANT]), $entra);
    }

    public function test_discovery_mit_fremdem_aussteller_wird_abgelehnt(): void
    {
        $this->fakeProvider('https://bad.example.test', 'https://evil.example.test');
        $provider = Provider::fromArray('bad', ['kind' => 'generic', 'issuer' => 'https://bad.example.test', 'client_id' => 'client-1']);

        try {
            Discovery::metadata($provider);
            $this->fail('Erwartet: discovery_failed');
        } catch (FederationFailed $e) {
            $this->assertSame('discovery_failed', $e->reason);
        }
    }

    public function test_discovery_verlangt_https_und_passende_algorithmen(): void
    {
        $this->fakeProvider('https://alg.example.test', null, ['id_token_signing_alg_values_supported' => ['HS256']]);
        $provider = Provider::fromArray('alg', ['kind' => 'generic', 'issuer' => 'https://alg.example.test', 'client_id' => 'c']);
        $this->expectException(FederationFailed::class);
        Discovery::metadata($provider);
    }

    public function test_discovery_wird_vorgehalten(): void
    {
        $first = Discovery::metadata($this->generic());
        Discovery::metadata($this->generic());

        $this->assertSame(self::ISSUER.'/keys', $first->jwksUri);
        $this->assertSame(self::ISSUER.'/logout', $first->endSessionEndpoint);
        Http::assertSentCount(1);

        Discovery::forget($this->generic());
        Discovery::metadata($this->generic());
        Http::assertSentCount(2);
    }

    public function test_anbieter_nicht_erreichbar_mit_sperrfrist(): void
    {
        Http::fake(['https://down.example.test/*' => Http::response('', 503)]);
        $provider = Provider::fromArray('down', ['kind' => 'generic', 'issuer' => 'https://down.example.test', 'client_id' => 'c']);

        foreach ([1, 2, 3] as $attempt) {
            try {
                Discovery::metadata($provider);
                $this->fail('Erwartet: discovery_failed');
            } catch (FederationFailed $e) {
                $this->assertSame('discovery_failed', $e->reason);
            }
        }
        Http::assertSentCount(1);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(61));
        $this->expectException(FederationFailed::class);
        try {
            Discovery::metadata($provider);
        } finally {
            Http::assertSentCount(2);
        }
    }

    public function test_zu_grosse_schluesselmenge_wird_abgewiesen(): void
    {
        $this->published = array_map(fn (int $i): array => ['kid' => 'k'.$i] + $this->jwk('rsa-1'), range(1, 51));

        $this->assertRefused('jwks_failed', $this->token());
        $this->assertRefused('jwks_failed', $this->token([], 'rsa-2'));
        $this->assertSame(1, $this->jwksCalls, 'Sperrfrist nach misslungenem Abruf');
    }
}
