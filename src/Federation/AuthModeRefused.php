<?php

namespace EduKSX\Core\Federation;

use RuntimeException;

/**
 * Moduswechsel abgewiesen (Core #189). `reason` ist immer ein fester Code aus REASONS.
 *
 * @experimental
 */
final class AuthModeRefused extends RuntimeException
{
    public const REASONS = ['unknown_mode', 'mixed_not_allowed', 'resolver_missing', 'not_privileged', 'step_up_missing', 'probe_missing', 'provider_unknown', 'emergency_missing', 'command_only_local', 'account_missing', 'passkey_missing'];

    private function __construct(public readonly string $reason)
    {
        parent::__construct('Moduswechsel abgewiesen: '.$reason);
    }

    public static function because(string $reason): self
    {
        return new self(in_array($reason, self::REASONS, true) ? $reason : 'unknown_mode');
    }
}
