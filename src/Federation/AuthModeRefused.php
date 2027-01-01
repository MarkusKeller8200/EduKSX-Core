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
    public const REASONS = ['unknown_mode', 'mixed_not_allowed', 'resolver_missing', 'not_privileged', 'step_up_missing', 'probe_missing', 'provider_unknown', 'emergency_missing', 'command_only_local', 'account_missing', 'passkey_missing',
        // Wechsel zu Ident ohne Freigabe des Betriebs oder ohne zwei bestätigte Betriebsrollen (KONZEPT-ROLLEN §8p PE2, PE3; #563)
        'release_missing', 'operators_missing', 'services_unannounced',
        // Ident führt eine Organisation: zurück auf local nur mit eduksx:ident-rueckweg; eine zurückgekehrte verlöre im Modus federated jede Anmeldung (AU4, #632)
        'organization_led', 'organization_returned',
        // Modul ohne diesen Rückweg: nur der Notausgang auf dem Server, mit Feststellung und Entscheid (AU4, #645)
        'exit_on_server'];

    private function __construct(public readonly string $reason)
    {
        parent::__construct('Moduswechsel abgewiesen: '.$reason);
    }

    public static function because(string $reason): self
    {
        return new self(in_array($reason, self::REASONS, true) ? $reason : 'unknown_mode');
    }
}
