<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * In dieser Organisation warten Zuweisungen auf die Überprüfung zum Schuljahreswechsel (E28). Kommt ab 1. Juni bei
 * jedem Lauf von `eduksx:zuweisungen-pruefen`, solange etwas offen ist; wie oft das Modul erinnert, entscheidet es
 * selbst. Nur Anzahl und Frist, keine Konten.
 *
 * @experimental
 */
final class AssignmentReviewsDue
{
    use Dispatchable;

    public function __construct(public readonly string $organizationId, public readonly int $count, public readonly DateTimeImmutable $deadline) {}
}
