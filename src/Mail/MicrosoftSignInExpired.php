<?php

namespace EduKSX\Core\Mail;

/**
 * Ereignis (#695): Microsoft nimmt die Anmeldung des Versandkontos nicht mehr an, es gehen keine Mails mehr über diese Verbindung hinaus.
 * Kommt einmal je Ausfall. Nicht per Mail über dieselbe Verbindung melden.
 *
 * @experimental
 */
final readonly class MicrosoftSignInExpired
{
    public function __construct(public string $connectionId) {}
}
