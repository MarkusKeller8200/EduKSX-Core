<?php

namespace EduKSX\Core\Tests\Feature\Access;

use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use Illuminate\Support\Facades\DB;

/**
 * Rollen mit dem Recht für den Halt oder die eingeschränkte Bearbeitung werden erst mit einer zweiten Person wirksam
 * (EduKSX-Architektur KONZEPT-ROLLEN HI4, EA1; Core #320). Für die Ausgangslage der Tests: genehmigen durch die
 * erste genannte Person, die es darf.
 */
trait ApprovesSecondPerson
{
    private const NEEDS_SECOND_PERSON = ['governance.security_officer', 'governance.data_protection_officer', 'governance.subject_access'];

    private static function approved(string $id, string $role, string ...$approvers): string
    {
        if (! in_array($role, self::NEEDS_SECOND_PERSON, true)) {
            return $id;
        }
        foreach ($approvers as $approver) {
            if (Assignments::state($id) !== Assignments::REQUESTED) {
                break;
            }
            try {
                // eigene Teiltransaktion: eine Ablehnung bricht unter PostgreSQL die Testtransaktion nicht ab
                DB::transaction(fn () => Assignments::approve($id, $approver));
            } catch (AssignmentRefused) {
                // die nächste Person versuchen
            }
        }

        return $id;
    }
}
