<?php

namespace EduKSX\Core\Accounts;

/**
 * Wie es nach dem richtigen Passwort weitergeht (#424, KONZEPT-ANMELDUNG §3d PP2, PP10).
 *
 * @experimental
 */
enum PasskeyStep: string
{
    /** Anmelden wie bisher. */
    case Open = 'open';

    /** Anmelden und zur Einrichtung auffordern; bis wann, sagt {@see PasskeyRequirement::dueAt()}. */
    case Prompt = 'prompt';

    /** Keine Sitzung, nur die Einrichtung ({@see PasskeySetup}). */
    case Setup = 'setup';

    /** Keine Sitzung: Das Konto hat einen Passkey und meldet sich damit an. */
    case Passkey = 'passkey';

    /** Keine Sitzung: Weiter geht es nur mit einem Link der Verwaltung ({@see AccountManagement::resetFactor()}). */
    case Link = 'link';

    public function opensSession(): bool
    {
        return $this === self::Open || $this === self::Prompt;
    }
}
