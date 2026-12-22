<?php

namespace EduKSX\Core\Federation;

use RuntimeException;

/**
 * Schalten der Passkey-Durchsetzung abgewiesen (#396). `reason` ist immer ein fester Code aus REASONS; {@see message()}
 * liefert den Text für die Oberfläche.
 *
 * @experimental
 */
final class PasskeyEnforcementRefused extends RuntimeException
{
    public const REASONS = [
        'not_available', 'resolver_missing', 'not_privileged', 'wrong_stage', 'recognition_off', 'passkey_missing',
        'claim_missing', 'emergency_missing', 'account_missing',
    ];

    private function __construct(public readonly string $reason)
    {
        parent::__construct('Schalten der Passkey-Durchsetzung abgewiesen: '.$reason);
    }

    public static function because(string $reason): self
    {
        return new self(in_array($reason, self::REASONS, true) ? $reason : 'not_available');
    }

    /** Text in einfacher Sprache für die Oberfläche des Moduls. */
    public function message(): string
    {
        return (string) __('eduksx::auth.passkey_enforcement_refused.'.$this->reason);
    }
}
