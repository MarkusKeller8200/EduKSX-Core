<?php

namespace EduKSX\Core\Data;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validierungsregel für AHV-Nummern (#119) mit zwei getrennten Meldungen: «Format» und «Kontrollziffer». Die Meldungen
 * nennen nur das Feld, nie den eingegebenen Wert.
 *
 *     $request->validate(['ahv' => ['required', 'string', new SocialSecurityNumberRule]]);
 *
 * Wer eine falsche Kontrollziffer nur als Hinweis behandeln will (z. B. beim Import), prüft das Format mit
 * `new SocialSecurityNumberRule(checkDigit: false)` und fragt `SocialSecurityNumber::problem()` getrennt ab.
 *
 * @api
 */
final class SocialSecurityNumberRule implements ValidationRule
{
    public function __construct(private readonly bool $checkDigit = true) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $problem = is_string($value) ? SocialSecurityNumber::problem($value) : SocialSecurityNumber::FORMAT;

        if ($problem === SocialSecurityNumber::FORMAT || ($problem === SocialSecurityNumber::CHECK_DIGIT && $this->checkDigit)) {
            $fail('eduksx::validation.social_security_number.'.$problem)->translate();
        }
    }
}
