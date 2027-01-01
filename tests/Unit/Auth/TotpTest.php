<?php

namespace EduKSX\Core\Tests\Unit\Auth;

use EduKSX\Core\Auth\Totp;
use PHPUnit\Framework\TestCase;

/** TOTP nach RFC 6238 (Core #41, aus dem Glossary #11): Testwerte aus Anhang B (SHA1, 8 Stellen) und Verhalten der Prüfung. */
final class TotpTest extends TestCase
{
    private const RFC_SECRET = '12345678901234567890';

    public function test_rfc_6238_testwerte(): void
    {
        $key = self::RFC_SECRET;
        $cases = [59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924', 2000000000 => '69279037', 20000000000 => '65353130'];
        foreach ($cases as $time => $expected) {
            $this->assertSame($expected, Totp::codeAt($key, intdiv($time, 30), 8), "Zeit {$time}");
        }
    }

    public function test_base32_hin_und_zurueck(): void
    {
        $secret = Totp::base32Encode(self::RFC_SECRET);
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        $this->assertSame(self::RFC_SECRET, Totp::base32Decode($secret));
        $this->assertSame('287082', Totp::code($secret, 59));
        $this->assertSame(32, strlen(Totp::secret()));
    }

    public function test_pruefung_mit_uhrabweichung_und_ohne_wiederverwendung(): void
    {
        $secret = Totp::base32Encode(self::RFC_SECRET);
        $time = 1111111111;
        $code = Totp::code($secret, $time);

        $step = Totp::verify($secret, $code, null, $time);
        $this->assertSame(intdiv($time, 30), $step);
        $this->assertNotNull(Totp::verify($secret, $code, null, $time + 30));     // eine Periode später noch gültig
        $this->assertNull(Totp::verify($secret, $code, null, $time + 120));       // zu alt
        $this->assertNull(Totp::verify($secret, $code, $step, $time));            // schon verwendet
        $this->assertNull(Totp::verify($secret, '12345', null, $time));           // falsches Format
    }

    /** #662: genau eine Periode vor und nach, nie weiter; ein verwendeter Code sperrt nur sich und frühere. */
    public function test_window_is_exactly_one_period(): void
    {
        $secret = Totp::base32Encode(self::RFC_SECRET);
        $time = 1111111110;
        $now = intdiv($time, 30);
        foreach ([-2 => null, -1 => $now - 1, 0 => $now, 1 => $now + 1, 2 => null] as $offset => $expected) {
            $this->assertSame($expected, Totp::verify($secret, Totp::code($secret, $time + $offset * 30), null, $time), "Abstand {$offset}");
        }
        $this->assertSame($now + 1, Totp::verify($secret, Totp::code($secret, $time + 30), $now, $time), 'der nächste Code gilt nach dem aktuellen');
        $this->assertNull(Totp::verify($secret, Totp::code($secret, $time).'1', null, $time));
        $this->assertSame($now, Totp::verify($secret, ' '.chunk_split(Totp::code($secret, $time), 3, ' '), null, $time), 'Leerzeichen zählen nicht');
    }

    /** #662: Adresse für die App, Zeichen für Zeichen; ein anderer Aufbau wäre in der App erst beim Anmelden aufgefallen. */
    public function test_uri_for_authenticator_apps(): void
    {
        $this->assertSame('otpauth://totp/Schul%20App%3Aperson%40schule.example?secret=GEZDGNBV&issuer=Schul%20App&algorithm=SHA1&digits=6&period=30',
            Totp::uri('GEZDGNBV', 'person@schule.example', 'Schul App'));
    }

    public function test_base32_pads_short_values_and_accepts_typed_keys(): void
    {
        $this->assertSame(['MY', 'MZXQ', 'MZXW6'], array_map(Totp::base32Encode(...), ['f', 'fo', 'foo']));
        $this->assertSame(['f', 'fo', 'foo'], array_map(Totp::base32Decode(...), ['my======', 'mz-xq', 'mzx w6']));
    }
}
