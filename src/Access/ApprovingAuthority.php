<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;
use EduKSX\Core\Module;

/**
 * Handelt das Schulpräsidium (docs/KONZEPT-ROLLEN.md E26, E72, E84 h, HI6)? Für die Seite «Schulpräsidium» und ihren
 * Eintrag in der Navigation (#422); jeder Schritt prüft seine Regeln selbst.
 *
 * @internal
 */
final class ApprovingAuthority
{
    /**
     * Lokal: Zuweisung `board.president` für die ganze Organisation, nicht delegiert, mit `access.approvals.approve`.
     * Mit Ident: der Eintrag nach {@see ClaimAuthority::president()} im geprüften Claim dieser Organisation.
     */
    public static function is(string $organizationId, string|RoleClaim $by): bool
    {
        if ($by instanceof RoleClaim) {
            return ClaimAuthority::usable($by, $organizationId) && ClaimAuthority::president($by) !== null;
        }
        $organizationId = strtolower($organizationId);
        $whole = new Assignment(Assignment::PERSON, $by, $organizationId, null, [], ['organization' => $organizationId], new DateTimeImmutable('@0'));
        $held = Assignments::own($organizationId, $by);
        foreach ($held as $assignment) {
            if ($assignment->functionRole === Assignments::PRESIDENT && $assignment->delegatedFrom === null && $assignment->scopes === ['organization' => $organizationId]) {
                return GrantAuthority::problems(AccessAdministration::APPROVALS_APPROVE, $held, $whole, Module::key()) === [];
            }
        }

        return false;
    }
}
