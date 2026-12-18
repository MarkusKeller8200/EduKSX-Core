<?php

namespace EduKSX\Core\Tests\Unit\Auth;

use EduKSX\Core\Auth\PasskeyCeremony;
use EduKSX\Core\Auth\PasskeyFailed;
use EduKSX\Core\Tests\Fixtures\SoftAuthenticator;
use PHPUnit\Framework\TestCase;

/** Kapsel um web-auth/webauthn-lib (#351, KONZEPT-ANMELDUNG §3a): Optionen und Prüfung ohne Laravel und ohne Netzwerk. */
final class PasskeyCeremonyTest extends TestCase
{
    private PasskeyCeremony $ceremony;

    private string $userHandle;

    protected function setUp(): void
    {
        $this->ceremony = new PasskeyCeremony('schule.example', 'Testschule', ['https://schule.example']);
        $this->userHandle = PasskeyCeremony::encode(random_bytes(32));
    }

    private function creation(): string
    {
        return $this->ceremony->creationOptions(random_bytes(32), $this->userHandle, 'person@schule.example', 'Testperson', []);
    }

    /** @return array{credential_id: string, public_key: string, user_handle: string, sign_count: int, transports: list<string>, backup_eligible: bool, user_verified: bool} */
    private function registered(SoftAuthenticator $device): array
    {
        $options = $this->creation();

        return $this->ceremony->verifyRegistration($device->register(json_decode($options, true)), $options);
    }

    public function test_optionen_zum_einrichten_ohne_attestation_mit_auffindbarem_schluessel(): void
    {
        $options = json_decode($this->creation(), true);

        $this->assertSame('none', $options['attestation']);
        $this->assertSame('schule.example', $options['rp']['id']);
        $this->assertSame($this->userHandle, $options['user']['id']);
        $this->assertSame('required', $options['authenticatorSelection']['residentKey']);
        $this->assertSame([-7, -257], array_column($options['pubKeyCredParams'], 'alg'));
    }

    public function test_einrichten_gibt_nur_die_felder_aus_pk2_zurueck(): void
    {
        $result = $this->registered(new SoftAuthenticator);

        $this->assertSame(['credential_id', 'public_key', 'user_handle', 'sign_count', 'transports', 'backup_eligible', 'user_verified'], array_keys($result));
        $this->assertSame($this->userHandle, $result['user_handle']);
        $this->assertSame(['hybrid', 'internal'], $result['transports']);
        $this->assertFalse($result['backup_eligible']);
        $this->assertTrue($result['user_verified']);
    }

    public function test_aaguid_des_geraets_gelangt_nicht_in_das_ergebnis(): void
    {
        $device = new SoftAuthenticator;
        $options = $this->creation();
        $result = $this->ceremony->verifyRegistration($device->register(json_decode($options, true), withAaguid: true), $options);

        $this->assertStringNotContainsString(SoftAuthenticator::b64(SoftAuthenticator::AAGUID), json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('aaguid', $result);
    }

    public function test_synchronisierbarer_passkey_wird_erkannt(): void
    {
        $this->assertTrue($this->registered(new SoftAuthenticator(backupEligible: true))['backup_eligible']);
    }

    public function test_andere_attestation_als_none_wird_abgewiesen(): void
    {
        $options = $this->creation();

        $this->expectException(PasskeyFailed::class);
        $this->ceremony->verifyRegistration((new SoftAuthenticator)->register(json_decode($options, true), 'packed'), $options);
    }

    public function test_fremde_herkunft_wird_beim_einrichten_abgewiesen(): void
    {
        $options = $this->creation();

        try {
            $this->ceremony->verifyRegistration((new SoftAuthenticator)->register(json_decode($options, true), origin: 'https://andere.example'), $options);
            $this->fail('fremde Herkunft angenommen');
        } catch (PasskeyFailed $e) {
            $this->assertSame('invalid_response', $e->reason);
        }
    }

    public function test_anmelden_ohne_liste_und_mit_benutzerverifikation(): void
    {
        $device = new SoftAuthenticator;
        $stored = $this->registered($device);
        $options = $this->ceremony->requestOptions(random_bytes(32), [], 'required');
        $decoded = json_decode($options, true);

        $this->assertSame([], $decoded['allowCredentials'] ?? []);
        $this->assertSame('required', $decoded['userVerification']);
        $this->assertSame($stored['credential_id'], $this->ceremony->credentialId($device->assert($decoded)));
        $device->counter = 0;
        $this->assertSame(['sign_count' => 1, 'user_verified' => true], $this->ceremony->verifyAssertion($device->assert($decoded), $options, $stored, false));
    }

    public function test_ohne_benutzerverifikation_scheitert_die_anmeldung_ohne_passwort(): void
    {
        $device = new SoftAuthenticator;
        $stored = $this->registered($device);
        $device->userVerified = false;
        $options = $this->ceremony->requestOptions(random_bytes(32), [], 'required');

        $this->expectException(PasskeyFailed::class);
        $this->ceremony->verifyAssertion($device->assert(json_decode($options, true)), $options, $stored, false);
    }

    public function test_zweiter_faktor_ohne_benutzerverifikation_und_ohne_benutzerkennung(): void
    {
        $device = new SoftAuthenticator;
        $stored = $this->registered($device);
        $device->userVerified = false;
        $options = $this->ceremony->requestOptions(random_bytes(32), [['id' => $stored['credential_id'], 'transports' => $stored['transports']]], 'preferred');

        $this->assertSame($stored['credential_id'], json_decode($options, true)['allowCredentials'][0]['id']);
        $this->assertFalse($this->ceremony->verifyAssertion($device->assert(json_decode($options, true), withUserHandle: false), $options, $stored, true)['user_verified']);
    }

    public function test_ohne_benutzerkennung_scheitert_die_anmeldung_ohne_passwort(): void
    {
        $device = new SoftAuthenticator;
        $stored = $this->registered($device);
        $options = $this->ceremony->requestOptions(random_bytes(32), [], 'required');

        $this->expectException(PasskeyFailed::class);
        $this->ceremony->verifyAssertion($device->assert(json_decode($options, true), withUserHandle: false), $options, $stored, false);
    }

    public function test_fremde_herkunft_falsche_aufgabe_und_zaehler_rueckschritt_werden_abgewiesen(): void
    {
        $device = new SoftAuthenticator;
        $stored = $this->registered($device);
        $options = $this->ceremony->requestOptions(random_bytes(32), [], 'required');
        $other = $this->ceremony->requestOptions(random_bytes(32), [], 'required');
        $cases = [
            'Herkunft' => fn () => $this->ceremony->verifyAssertion($device->assert(json_decode($options, true), 'https://andere.example'), $options, $stored, false),
            'Aufgabe' => fn () => $this->ceremony->verifyAssertion($device->assert(json_decode($other, true)), $options, $stored, false),
            'Zähler' => fn () => $this->ceremony->verifyAssertion($device->assert(json_decode($options, true), counter: 3), $options, ['sign_count' => 7] + $stored, false),
            'anderer Passkey' => fn () => $this->ceremony->verifyAssertion((new SoftAuthenticator)->assert(json_decode($options, true)), $options, $stored, false),
            'Unsinn' => fn () => $this->ceremony->verifyAssertion('{"id":1}', $options, $stored, false),
        ];
        foreach ($cases as $name => $case) {
            try {
                $case();
                $this->fail("{$name}: angenommen");
            } catch (PasskeyFailed $e) {
                $this->assertSame('invalid_response', $e->reason, $name);
            }
        }
        $this->assertNull($this->ceremony->credentialId('kein JSON'));
    }

    public function test_kodierung_und_transportwege(): void
    {
        $this->assertSame("\x00\xff\xfe", PasskeyCeremony::decode(PasskeyCeremony::encode("\x00\xff\xfe")));
        $this->assertStringNotContainsString('=', PasskeyCeremony::encode('ab'));
        $this->assertSame('', PasskeyCeremony::decode('!!'));
        $this->assertSame(['internal', 'usb'], PasskeyCeremony::transports(['usb', 'erfunden', 'internal']));
        $this->assertTrue(PasskeyCeremony::available());
        $this->assertSame('label', PasskeyFailed::because('label')->reason);
        $this->assertSame('invalid_response', PasskeyFailed::because('erfunden')->reason);
    }
}
