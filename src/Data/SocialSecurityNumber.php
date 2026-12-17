<?php

namespace EduKSX\Core\Data;

/**
 * AHV-Nummer (AHVN13, `756.XXXX.XXXX.XP`): Format und Kontrollziffer nach EAN-13 (#119). Der Baustein prüft nur und
 * speichert nichts. Leitplanken: die Nummer nie in Meldungen, Ausnahmen, Protokollen oder Logs ausgeben (auch nicht
 * teilweise) und nie als Schlüssel, Suche oder Dublettenprüfung verwenden; verschlüsselt speichern ist Sache des Moduls.
 *
 *     SocialSecurityNumber::normalize('756 1234 5678 97'); // '7561234567897'
 *     SocialSecurityNumber::format('7561234567897');      // '756.1234.5678.97'
 *     SocialSecurityNumber::problem('756.1234.5678.98');  // SocialSecurityNumber::CHECK_DIGIT
 *
 * @api
 */
final class SocialSecurityNumber
{
    public const COUNTRY_CODE = '756';

    /** Fehlerart: kein AHV-Format (Länge, Zeichen, Ländercode). */
    public const FORMAT = 'format';

    /** Fehlerart: Format stimmt, Kontrollziffer nicht. */
    public const CHECK_DIGIT = 'check_digit';

    /** Erlaubte Schreibweisen: 13 Ziffern, zwischen den Blöcken 3-4-4-2 je ein Punkt, Leerzeichen oder Bindestrich. */
    private const PATTERN = '/^756[. -]?\d{4}[. -]?\d{4}[. -]?\d{2}$/';

    /** Nur die 13 Ziffern, oder null, wenn der Wert kein AHV-Format hat. */
    public static function normalize(string $value): ?string
    {
        $value = trim($value);
        if (preg_match(self::PATTERN, $value) !== 1) {
            return null;
        }

        return (string) preg_replace('/\D/', '', $value);
    }

    /** Schreibweise `756.1234.5678.97`; null, wenn der Wert kein AHV-Format hat. */
    public static function format(string $value): ?string
    {
        $digits = self::normalize($value);

        return $digits === null ? null
            : substr($digits, 0, 3).'.'.substr($digits, 3, 4).'.'.substr($digits, 7, 4).'.'.substr($digits, 11, 2);
    }

    /**
     * Kontrollziffer zu den ersten 12 Ziffern: von links abwechselnd ×1 und ×3 addieren, auf das nächste Vielfache von
     * 10 ergänzen, also `(10 − Summe mod 10) mod 10`.
     *
     * @throws \InvalidArgumentException wenn nicht genau 12 Ziffern übergeben werden (ohne den Wert zu nennen)
     */
    public static function checkDigit(string $first12): int
    {
        if (preg_match('/^\d{12}$/', $first12) !== 1) {
            throw new \InvalidArgumentException('Für die Kontrollziffer braucht es genau 12 Ziffern.');
        }
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $first12[$i] * ($i % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10;
    }

    /** Fehlerart (FORMAT oder CHECK_DIGIT), oder null, wenn die Nummer gültig ist. */
    public static function problem(string $value): ?string
    {
        $digits = self::normalize($value);
        if ($digits === null) {
            return self::FORMAT;
        }

        return self::checkDigit(substr($digits, 0, 12)) === (int) $digits[12] ? null : self::CHECK_DIGIT;
    }

    /** Format und Kontrollziffer stimmen. */
    public static function isValid(string $value): bool
    {
        return self::problem($value) === null;
    }
}
