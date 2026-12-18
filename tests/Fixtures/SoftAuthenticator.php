<?php

namespace EduKSX\Core\Tests\Fixtures;

use RuntimeException;

/**
 * Passkey-Gerät für Tests (#351): erzeugt Antworten auf `create()` und `get()` wie ein Browser, mit einem
 * ES256-Schlüssel aus OpenSSL. Attestation `none`; auf Wunsch mit anderem Format, AAGUID, ohne Benutzerverifikation
 * oder als synchronisierbarer Passkey. Nur erfundene Werte.
 */
final class SoftAuthenticator
{
    public const AAGUID = "\x0e\xa2\x42\xb4\x43\xc4\x4a\x1b\x8b\x17\xdd\x6d\x0b\x6b\xaa\xc2";   // erfunden

    /** @var \OpenSSLAsymmetricKey */
    private $key;

    public string $credentialId;

    public int $counter = 0;

    public ?string $userHandle = null;

    public function __construct(
        public string $origin = 'https://schule.example',
        public string $rpId = 'schule.example',
        public bool $userVerified = true,
        public bool $backupEligible = false,
    ) {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($key === false) {
            throw new RuntimeException('Schlüssel nicht erzeugt');
        }
        $this->key = $key;
        $this->credentialId = random_bytes(32);
    }

    /**
     * Antwort auf `navigator.credentials.create()` als JSON (wie `PublicKeyCredential.toJSON()`).
     *
     * @param  array<string, mixed>  $options  Optionen aus `Passkeys::registrationOptions()`
     */
    public function register(array $options, string $format = 'none', ?string $origin = null, bool $withAaguid = false): string
    {
        $this->userHandle = self::b64d((string) $options['user']['id']);
        $clientData = $this->clientData('webauthn.create', (string) $options['challenge'], $origin);
        $details = $this->ec2();
        $attested = ($withAaguid ? self::AAGUID : str_repeat("\0", 16)).pack('n', strlen($this->credentialId)).$this->credentialId.self::cbor($details);
        $authData = $this->authData(0x40, $attested);
        $statement = $format === 'none' ? [] : ['alg' => -7, 'sig' => ['__bytes' => $this->sign($authData.hash('sha256', $clientData, true))]];
        $attestation = self::cbor(['fmt' => $format, 'attStmt' => $statement, 'authData' => ['__bytes' => $authData]]);

        return json_encode([
            'id' => self::b64($this->credentialId),
            'rawId' => self::b64($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::b64($clientData),
                'attestationObject' => self::b64($attestation),
                'transports' => ['internal', 'hybrid'],
            ],
            'clientExtensionResults' => new \stdClass,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Antwort auf `navigator.credentials.get()` als JSON.
     *
     * @param  array<string, mixed>  $options  Optionen aus `Passkeys::loginOptions()` usw.
     */
    public function assert(array $options, ?string $origin = null, ?int $counter = null, bool $withUserHandle = true): string
    {
        $this->counter = $counter ?? $this->counter + 1;
        $clientData = $this->clientData('webauthn.get', (string) $options['challenge'], $origin);
        $authData = $this->authData(0, '');

        return json_encode([
            'id' => self::b64($this->credentialId),
            'rawId' => self::b64($this->credentialId),
            'type' => 'public-key',
            'response' => array_filter([
                'clientDataJSON' => self::b64($clientData),
                'authenticatorData' => self::b64($authData),
                'signature' => self::b64($this->sign($authData.hash('sha256', $clientData, true))),
                'userHandle' => $withUserHandle && $this->userHandle !== null ? self::b64($this->userHandle) : null,
            ]),
            'clientExtensionResults' => new \stdClass,
        ], JSON_THROW_ON_ERROR);
    }

    private function clientData(string $type, string $challenge, ?string $origin): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $origin ?? $this->origin, 'crossOrigin' => false], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function authData(int $extraFlags, string $attested): string
    {
        $flags = 0x01 | ($this->userVerified ? 0x04 : 0) | ($this->backupEligible ? 0x08 : 0) | $extraFlags;

        return hash('sha256', $this->rpId, true).chr($flags).pack('N', $this->counter).$attested;
    }

    /** @return array<int, mixed> COSE-Schlüssel EC2 P-256 */
    private function ec2(): array
    {
        $details = openssl_pkey_get_details($this->key);
        if ($details === false) {
            throw new RuntimeException('Schlüssel nicht lesbar');
        }

        // OpenSSL kürzt führende Nullen der Koordinaten: auf 32 Bytes auffüllen (vgl. #250)
        return [1 => 2, 3 => -7, -1 => 1,
            -2 => ['__bytes' => str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)],
            -3 => ['__bytes' => str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)]];
    }

    private function sign(string $data): string
    {
        openssl_sign($data, $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $signature;
    }

    /** Kleiner CBOR-Kodierer: Map, ganze Zahl, Text, Bytes (`['__bytes' => …]`). */
    private static function cbor(mixed $value): string
    {
        if (is_int($value)) {
            return $value >= 0 ? self::head(0, $value) : self::head(1, -1 - $value);
        }
        if (is_string($value)) {
            return self::head(3, strlen($value)).$value;
        }
        if (is_array($value) && array_key_exists('__bytes', $value)) {
            return self::head(2, strlen($value['__bytes'])).$value['__bytes'];
        }
        if (is_array($value)) {
            $out = self::head(5, count($value));
            foreach ($value as $k => $v) {
                $out .= self::cbor($k).self::cbor($v);
            }

            return $out;
        }

        throw new RuntimeException('CBOR: Typ nicht unterstützt');
    }

    private static function head(int $major, int $length): string
    {
        $m = $major << 5;

        return match (true) {
            $length < 24 => chr($m | $length),
            $length < 256 => chr($m | 24).chr($length),
            $length < 65536 => chr($m | 25).pack('n', $length),
            default => chr($m | 26).pack('N', $length),
        };
    }

    public static function b64(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private static function b64d(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}
