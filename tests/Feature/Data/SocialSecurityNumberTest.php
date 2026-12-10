<?php

namespace EduKSX\Core\Tests\Feature\Data;

use EduKSX\Core\Data\SocialSecurityNumber;
use EduKSX\Core\Data\SocialSecurityNumberRule;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * AHV-Nummer prüfen (#119). Gültig ist nur das öffentliche Beispiel aus Anhang 7 (756.1234.5678.97); alle anderen
 * Nummern sind erfunden und haben absichtlich eine falsche Kontrollziffer oder ein falsches Format.
 */
final class SocialSecurityNumberTest extends TestCase
{
    private const EXAMPLE = '756.1234.5678.97';

    /** @return array<string, array{string}> */
    public static function validSpellings(): array
    {
        return [
            'Punkte' => ['756.1234.5678.97'],
            'ohne Trenner' => ['7561234567897'],
            'Leerzeichen' => ['756 1234 5678 97'],
            'Bindestriche' => ['756-1234-5678-97'],
            'Leerraum aussen' => ['  756.1234.5678.97 '],
        ];
    }

    #[DataProvider('validSpellings')]
    public function test_gueltige_schreibweisen_werden_erkannt_und_einheitlich_formatiert(string $value): void
    {
        $this->assertTrue(SocialSecurityNumber::isValid($value));
        $this->assertNull(SocialSecurityNumber::problem($value));
        $this->assertSame('7561234567897', SocialSecurityNumber::normalize($value));
        $this->assertSame(self::EXAMPLE, SocialSecurityNumber::format($value));
    }

    /** @return array<string, array{string}> */
    public static function wrongFormats(): array
    {
        return [
            'falscher Ländercode' => ['757.1234.5678.97'],
            'zu kurz' => ['756.1234.567'],
            'zu lang' => ['756.1234.5678.977'],
            'Buchstaben' => ['756.1234.5678.9A'],
            'leer' => [''],
            'falsche Blöcke' => ['7561.234.5678.97'],
            'doppelter Trenner' => ['756..1234.5678.97'],
            'anderer Trenner' => ['756/1234/5678/97'],
            'Zeilenumbruch' => ["756\n1234\n5678\n97"],
        ];
    }

    #[DataProvider('wrongFormats')]
    public function test_falsches_format(string $value): void
    {
        $this->assertSame(SocialSecurityNumber::FORMAT, SocialSecurityNumber::problem($value));
        $this->assertFalse(SocialSecurityNumber::isValid($value));
        $this->assertNull(SocialSecurityNumber::normalize($value));
        $this->assertNull(SocialSecurityNumber::format($value));
    }

    public function test_falsche_kontrollziffer(): void
    {
        foreach (['756.1234.5678.98', '756.1234.5678.90', '7561234567896'] as $value) {
            $this->assertSame(SocialSecurityNumber::CHECK_DIGIT, SocialSecurityNumber::problem($value), $value);
            $this->assertFalse(SocialSecurityNumber::isValid($value));
            $this->assertNotNull(SocialSecurityNumber::normalize($value), 'Format bleibt gültig');
        }
    }

    public function test_kontrollziffer_nach_anhang_7(): void
    {
        // Summe 123, nächstes Vielfaches 130 → 7
        $this->assertSame(7, SocialSecurityNumber::checkDigit('756123456789'));
        // Summe ist bereits ein Vielfaches von 10 → 0 (erfundene Ziffernfolge)
        $this->assertSame(0, SocialSecurityNumber::checkDigit('756123456788'));
        $this->assertSame(SocialSecurityNumber::CHECK_DIGIT, SocialSecurityNumber::problem('756.1234.5678.81'));
        $this->assertNull(SocialSecurityNumber::problem('756.1234.5678.80'));
        // Gewichte 1 und 3 von links, je Stelle einzeln geprüft
        $this->assertSame(2, SocialSecurityNumber::checkDigit('756000000000'));
        $this->assertSame(9, SocialSecurityNumber::checkDigit('756000000001'));
        $this->assertSame(1, SocialSecurityNumber::checkDigit('756000000010'));
    }

    public function test_kontrollziffer_braucht_zwoelf_ziffern_und_nennt_den_wert_nicht(): void
    {
        foreach (['75612345678', '7561234567890', '75612345678A'] as $value) {
            try {
                SocialSecurityNumber::checkDigit($value);
                $this->fail('Ausnahme erwartet');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringNotContainsString('756', $e->getMessage());
            }
        }
    }

    public function test_regel_meldet_format_und_kontrollziffer_getrennt_ohne_den_wert(): void
    {
        App::setLocale('de');
        $rule = ['ahv' => [new SocialSecurityNumberRule]];

        $this->assertTrue(Validator::make(['ahv' => self::EXAMPLE], $rule)->passes());

        $format = Validator::make(['ahv' => '757.1234.5678.97'], $rule)->errors()->first('ahv');
        $this->assertStringContainsString('keine AHV-Nummer', $format);
        $this->assertStringNotContainsString('1234', $format);

        $check = Validator::make(['ahv' => '756.1234.5678.98'], $rule)->errors()->first('ahv');
        $this->assertStringContainsString('Prüfziffer', $check);
        $this->assertStringNotContainsString('1234', $check);
        $this->assertNotSame($format, $check);

        $this->assertTrue(Validator::make(['ahv' => 7561234567897], $rule)->fails(), 'nur Zeichenketten');
    }

    public function test_regel_ohne_kontrollziffer_prueft_nur_das_format(): void
    {
        $rule = ['ahv' => [new SocialSecurityNumberRule(checkDigit: false)]];

        $this->assertTrue(Validator::make(['ahv' => '756.1234.5678.98'], $rule)->passes());
        $this->assertTrue(Validator::make(['ahv' => '757.1234.5678.97'], $rule)->fails());
    }

    /** @return array<string, array{string}> */
    public static function locales(): array
    {
        return ['de' => ['de'], 'en' => ['en'], 'fr' => ['fr'], 'it' => ['it']];
    }

    #[DataProvider('locales')]
    public function test_meldungen_in_allen_sprachen(string $locale): void
    {
        App::setLocale($locale);
        foreach ([SocialSecurityNumber::FORMAT, SocialSecurityNumber::CHECK_DIGIT] as $problem) {
            $key = 'eduksx::validation.social_security_number.'.$problem;
            $this->assertNotSame($key, __($key), $locale.': '.$problem);
        }
        $this->assertNotSame(
            trans('eduksx::validation.social_security_number.format', [], 'de'),
            trans('eduksx::validation.social_security_number.format', [], $locale === 'de' ? 'en' : $locale),
        );
    }
}
