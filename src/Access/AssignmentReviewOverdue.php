<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Die Zuweisung des letzten Organisations-Admins oder der letzten genehmigenden Stelle wurde zum Schuljahreswechsel
 * nicht bestätigt (E37, E48). Sie bleibt wirksam; das Modul meldet das dem Schulpräsidium, der ISV und der bzw. dem
 * Datenschutzbeauftragten. Mit `$escalated` sind auch die 30 weiteren Tage vorbei: Im lokalen Betrieb entscheidet
 * dann das Schulpräsidium. Kommt je Stufe einmal. Nur IDs, keine Namen.
 *
 * @experimental
 */
final class AssignmentReviewOverdue
{
    use Dispatchable;

    public function __construct(public readonly string $organizationId, public readonly string $assignmentId, public readonly bool $escalated) {}
}
