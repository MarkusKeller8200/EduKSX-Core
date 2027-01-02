<?php

namespace EduKSX\Core\Mail;

/**
 * Was nach dem Rücksprung von Microsoft geschieht (#695): Ergebnis, betroffene Verbindung und bei {@see MicrosoftSignInResult::Consented}
 * die Adresse der folgenden Anmeldung.
 *
 * @experimental
 */
final readonly class MicrosoftSignInOutcome
{
    public function __construct(public MicrosoftSignInResult $result, public ?string $connectionId = null, public ?string $nextUrl = null) {}
}
