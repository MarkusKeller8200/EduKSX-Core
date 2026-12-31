<?php

namespace EduKSX\Core\Access;

use RuntimeException;

/**
 * Ein Schritt oder eine Einsicht über {@see AssignmentDesk} ist nicht möglich; geändert ist nichts. Der Grund stammt
 * aus der gemeinsamen Liste (GV3).
 *
 * @experimental
 */
final class StepRefused extends RuntimeException
{
    /** Adresse in derselben Anwendung für die frische Anmeldung (GV6), sonst null. */
    public readonly ?string $signIn;

    /** @param  string|null  $signIn  Pfad der Anwendung, beginnt mit einem einzelnen «/»; etwas anderes fällt weg */
    public function __construct(public readonly StepReason $reason, ?string $signIn = null)
    {
        parent::__construct('Schritt der Rechteverwaltung abgewiesen: '.$reason->value);
        // nie in eine fremde Anwendung weiterleiten
        $this->signIn = $reason === StepReason::SignInRequired && $signIn !== null && preg_match('~^/(?![/\\\\])[^\s\\\\\x00-\x1f]*$~D', $signIn) === 1 ? $signIn : null;
    }
}
