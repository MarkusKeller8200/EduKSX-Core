<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Die letzte wirksame Zuweisung des Organisations-Admins einer Organisation wurde gesperrt (E69): Die Organisation hat
 * bis zum Entsperren keinen wirksamen Organisations-Admin. Das Modul meldet das dem Schulpräsidium, der ISV und der
 * bzw. dem Datenschutzbeauftragten (Mails gehören dem Modul). Nur IDs, keine Namen.
 *
 * @experimental
 */
final class LastOrgAdminSuspended
{
    use Dispatchable;

    public function __construct(public readonly string $organizationId, public readonly string $assignmentId) {}
}
