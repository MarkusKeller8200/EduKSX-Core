<?php

namespace EduKSX\Core\Security;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Die Überprüfung eines Halts im Sicherheitsprotokoll ist seit {@see SecurityHolds::ESCALATE_DAYS} Tagen überfällig
 * (Rollenkonzept F78 b): Der Halt wirkt weiter; das Modul benachrichtigt das Schulpräsidium (Mails gehören dem
 * Modul). Nur IDs und das Datum, keine Geschäftsnummer und keine Namen.
 *
 * @experimental
 */
final class SecurityHoldOverdue
{
    use Dispatchable;

    public function __construct(public readonly string $organizationId, public readonly string $holdId, public readonly string $reviewOn) {}
}
