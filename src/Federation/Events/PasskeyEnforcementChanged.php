<?php

namespace EduKSX\Core\Federation\Events;

/**
 * Stand der Passkey-Durchsetzung gewechselt (KONZEPT-ANMELDUNG §3d PM6, PD3; #396, #413): `off`, `ready` oder `on`.
 * Pflicht des Moduls: Endet die Durchsetzung (`from` ist `on`), geht eine Meldung an die Funktionsadresse. Der Core
 * stösst an, das Modul meldet. Ohne Angabe zur handelnden Person; sie steht nur im Sicherheitsprotokoll.
 *
 * @experimental
 */
final class PasskeyEnforcementChanged
{
    /** @param  string  $reason  einer aus PasskeyEnforcement::CHANGE_REASONS */
    public function __construct(public readonly string $from, public readonly string $to, public readonly string $reason) {}
}
