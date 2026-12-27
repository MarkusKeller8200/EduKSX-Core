<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Eine bestehende Zuweisung verstösst gegen eine Regel der Vergabe (F125), zum Beispiel weil eigene Rollen seit #429
 * ihrer Elternkette folgen. Sie bleibt unverändert wirksam; das Modul meldet das der Rechteverwaltung der Schule, die
 * sie entzieht oder mit Enddatum neu vergibt. Kommt je Zuweisung und Grund einmal. Nur IDs, keine Namen.
 *
 * @experimental
 */
final class AssignmentRuleViolated
{
    use Dispatchable;

    /** Das nötige Enddatum fehlt (R9). */
    public const EXPIRY = 'expiry_missing';

    /** Die Rolle verträgt sich nicht mit einer anderen Rolle des Kontos, oder ihr fehlt die vorausgesetzte Rolle (E47). */
    public const COMBINATION = 'combination_forbidden';

    public function __construct(public readonly string $organizationId, public readonly string $assignmentId, public readonly string $reason) {}
}
