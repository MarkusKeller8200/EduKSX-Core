<?php

namespace EduKSX\Core\Federation;

/**
 * Ergänzung zu `ModeAccounts` für die Passkey-Durchsetzung (KONZEPT-ANMELDUNG §3d PM7, #396). Nur ein Resolver, der auch
 * diese Schnittstelle umsetzt, erlaubt das Einschalten.
 *
 * @experimental
 */
interface PasskeyEnforcementAccounts extends ModeAccounts
{
    /**
     * Anzahl der Notfallkonten, die bereit sind (aktiv, mit bestätigtem zweitem Faktor; NK1, NK3). Eingeschaltet wird nur
     * mit mindestens zwei. Führt das Modul sie über den Core ({@see EmergencyAccounts}), prüft er sie zusätzlich selbst.
     */
    public function readyEmergencyAccounts(): int;
}
