<?php

namespace EduKSX\Core\Auth;

use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * Kapselt `web-auth/webauthn-lib` (KONZEPT-CORE 4.3, KONZEPT-ANMELDUNG §3a, #351): Optionen für den Browser bauen und
 * Antworten prüfen. Ohne Laravel, ohne Datenbank, ohne Netzwerk (PK8: kein Metadatendienst, keine Zertifikatskette).
 *
 * - Attestation nur `none` (PK2): andere Formate weist die Bibliothek ab, AAGUID und Trust-Path werden nie
 *   herausgegeben.
 * - Algorithmen ES256 und RS256 (Vorgabe der Bibliothek), erlaubte Herkunft fest aus der Konfiguration.
 * - Kennungen (Credential-ID, Benutzerkennung) gehen binär an die Bibliothek und base64url an den Aufrufer.
 *
 * @internal
 */
final class PasskeyCeremony
{
    private ?SerializerInterface $serializer = null;

    private ?AttestationStatementSupportManager $attestation = null;

    /**
     * @param  string  $rpId  Domain der vertrauenden Stelle (ohne Schema und Port)
     * @param  list<string>  $origins  erlaubte Herkunft, z. B. `https://schule.example`
     */
    public function __construct(
        private readonly string $rpId,
        private readonly string $rpName,
        private readonly array $origins,
        private readonly int $timeoutMs = 300_000,
    ) {}

    /** Ist die optionale Bibliothek installiert? */
    public static function available(): bool
    {
        return class_exists(AuthenticatorAttestationResponseValidator::class);
    }

    /**
     * Optionen für `navigator.credentials.create()` als JSON (WebAuthn Level 3, `parseCreationOptionsFromJSON`).
     * Auffindbarer Schlüssel (resident key) bevorzugt, Benutzerverifikation bevorzugt, Attestation `none`.
     *
     * @param  string  $userHandle  zufällige Benutzerkennung, base64url (nie die Konto-ID, PK2)
     * @param  list<array{id: string, transports: list<string>}>  $exclude  vorhandene Passkeys des Kontos
     */
    public function creationOptions(string $challenge, string $userHandle, string $userName, string $displayName, array $exclude): string
    {
        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create($this->rpName, $this->rpId),
            PublicKeyCredentialUserEntity::create($userName, self::decode($userHandle), $displayName),
            $challenge,
            [PublicKeyCredentialParameters::createPk(-7), PublicKeyCredentialParameters::createPk(-257)],
            AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            array_map(fn (array $c) => PublicKeyCredentialDescriptor::create('public-key', self::decode($c['id']), $c['transports']), $exclude),
            $this->timeoutMs,
        );

        return $this->serialize($options);
    }

    /**
     * Optionen für `navigator.credentials.get()` als JSON. Ohne `$allow` ist die Liste leer (Anmeldung ohne Passwort,
     * PK6: verrät keine Passkeys); mit `$allow` nur nach geprüftem Passwort bzw. in der Sitzung (zweiter Faktor, Step-up).
     *
     * @param  list<array{id: string, transports: list<string>}>  $allow
     * @param  'required'|'preferred'  $userVerification
     */
    public function requestOptions(string $challenge, array $allow, string $userVerification): string
    {
        $options = PublicKeyCredentialRequestOptions::create(
            $challenge,
            $this->rpId,
            array_map(fn (array $c) => PublicKeyCredentialDescriptor::create('public-key', self::decode($c['id']), $c['transports']), $allow),
            $userVerification,
            $this->timeoutMs,
        );

        return $this->serialize($options);
    }

    /**
     * Antwort auf `create()` prüfen. Gibt nur die Felder aus PK2 zurück, nie AAGUID, Attestationstyp oder Trust-Path.
     *
     * @return array{credential_id: string, public_key: string, user_handle: string, sign_count: int, transports: list<string>, backup_eligible: bool, user_verified: bool}
     */
    public function verifyRegistration(string $responseJson, string $optionsJson): array
    {
        try {
            $credential = $this->serializer()->deserialize($responseJson, PublicKeyCredential::class, 'json');
            $options = $this->serializer()->deserialize($optionsJson, PublicKeyCredentialCreationOptions::class, 'json');
            if (! $credential instanceof PublicKeyCredential || ! $credential->response instanceof AuthenticatorAttestationResponse
                || ! $options instanceof PublicKeyCredentialCreationOptions) {
                throw PasskeyFailed::because('invalid_response');
            }
            if ($credential->response->attestationObject->attStmt->fmt !== 'none') {
                throw PasskeyFailed::because('attestation');
            }
            $record = AuthenticatorAttestationResponseValidator::create($this->ceremonies()->creationCeremony())
                ->check($credential->response, $options, $this->rpId);
            $flags = $credential->response->attestationObject->authData;
        } catch (PasskeyFailed $e) {
            throw $e;
        } catch (Throwable) {
            throw PasskeyFailed::because('invalid_response');
        }

        return [
            'credential_id' => self::encode($record->publicKeyCredentialId),
            'public_key' => self::encode($record->credentialPublicKey),
            'user_handle' => self::encode($record->userHandle),
            'sign_count' => $record->counter,
            'transports' => self::transports($record->transports),
            'backup_eligible' => $flags->isBackupEligible(),
            'user_verified' => $flags->isUserVerified(),
        ];
    }

    /** Credential-ID (base64url) aus einer Antwort auf `get()`, ohne Prüfung; null bei ungültiger Antwort. */
    public function credentialId(string $responseJson): ?string
    {
        try {
            $credential = $this->serializer()->deserialize($responseJson, PublicKeyCredential::class, 'json');
        } catch (Throwable) {
            return null;
        }

        return $credential instanceof PublicKeyCredential && $credential->response instanceof AuthenticatorAssertionResponse
            ? self::encode($credential->rawId) : null;
    }

    /**
     * Antwort auf `get()` gegen einen gespeicherten Passkey prüfen (Signatur, Herkunft, Challenge, Zähler,
     * Benutzerkennung, bei `required` die Benutzerverifikation). `$identified`: Die Person war vorher bekannt (zweiter
     * Faktor, Step-up); sonst muss die Antwort die Benutzerkennung des Passkeys tragen (Anmeldung ohne Passwort).
     *
     * @param  array{credential_id: string, public_key: string, user_handle: string, sign_count: int, transports: list<string>, backup_eligible: bool}  $stored
     * @return array{sign_count: int, user_verified: bool}
     */
    public function verifyAssertion(string $responseJson, string $optionsJson, array $stored, bool $identified): array
    {
        try {
            $credential = $this->serializer()->deserialize($responseJson, PublicKeyCredential::class, 'json');
            $options = $this->serializer()->deserialize($optionsJson, PublicKeyCredentialRequestOptions::class, 'json');
            if (! $credential instanceof PublicKeyCredential || ! $credential->response instanceof AuthenticatorAssertionResponse
                || ! $options instanceof PublicKeyCredentialRequestOptions || ! hash_equals($stored['credential_id'], self::encode($credential->rawId))) {
                throw PasskeyFailed::because('invalid_response');
            }
            $record = CredentialRecord::create(
                self::decode($stored['credential_id']),
                'public-key',
                $stored['transports'],
                'none',
                EmptyTrustPath::create(),
                Uuid::fromString('00000000-0000-0000-0000-000000000000'),   // AAGUID wird nie gespeichert (PK2)
                self::decode($stored['public_key']),
                self::decode($stored['user_handle']),
                $stored['sign_count'],
                backupEligible: $stored['backup_eligible'],   // ein Wechsel des Merkmals weist die Anmeldung ab
            );
            $checked = AuthenticatorAssertionResponseValidator::create($this->ceremonies()->requestCeremony())
                ->check($record, $credential->response, $options, $this->rpId, $identified ? $record->userHandle : null);
        } catch (PasskeyFailed $e) {
            throw $e;
        } catch (Throwable) {
            throw PasskeyFailed::because('invalid_response');
        }

        return ['sign_count' => $checked->counter, 'user_verified' => $credential->response->authenticatorData->isUserVerified()];
    }

    /** base64url ohne Auffüllen. */
    public static function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function decode(string $base64url): string
    {
        $binary = base64_decode(strtr($base64url, '-_', '+/'), true);

        return $binary === false ? '' : $binary;
    }

    /**
     * Nur bekannte Transportwege, sortiert (Spalte `transports`).
     *
     * @param  array<mixed>  $transports
     * @return list<string>
     */
    public static function transports(array $transports): array
    {
        $known = array_values(array_intersect(['ble', 'hybrid', 'internal', 'nfc', 'smart-card', 'usb'], $transports));
        sort($known);

        return $known;
    }

    private function ceremonies(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory;
        $factory->setAllowedOrigins($this->origins);
        $factory->setAttestationStatementSupportManager($this->attestation());

        return $factory;
    }

    private function attestation(): AttestationStatementSupportManager
    {
        return $this->attestation ??= AttestationStatementSupportManager::create([NoneAttestationStatementSupport::create()]);
    }

    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory($this->attestation()))->create();
    }

    private function serialize(object $options): string
    {
        return $this->serializer()->serialize($options, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
            JsonEncode::OPTIONS => JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ]);
    }
}
