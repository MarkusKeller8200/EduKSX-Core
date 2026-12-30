<?php

namespace EduKSX\Core\Access;

/**
 * Schritte an einem Eintrag der Rechteverwaltung, die {@see AssignmentDesk} anbieten kann.
 *
 * @experimental
 */
enum AssignmentStep: string
{
    case Approve = 'approve';
    case Reject = 'reject';
    case Suspend = 'suspend';
    case Resume = 'resume';
    case Reinstate = 'reinstate';
    case Revoke = 'revoke';

    /** Endgültig: Die Seite verlangt eine ausdrückliche Bestätigung (WCAG 3.3.4). */
    public function final(): bool
    {
        return $this === self::Reject || $this === self::Revoke;
    }
}
