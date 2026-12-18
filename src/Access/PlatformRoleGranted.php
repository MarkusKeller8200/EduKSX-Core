<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Eine fachliche Plattformrolle wurde in der leichten Stufe vergeben (docs/KONZEPT-ROLLEN.md E88; Architektur
 * KONZEPT-ROLLEN RO13 FP6). Das Modul meldet es dem Plattformbetrieb, der die Vergabe nachträglich sichtet
 * ({@see PlatformAssignments::sight()}). Nur die ID der Zuweisung, keine Namen und keine Rolle im Text der Meldung
 * nötig: Der Plattformbetrieb sieht die Einzelheiten in der Übersicht.
 *
 * @experimental
 */
final class PlatformRoleGranted
{
    use Dispatchable;

    public function __construct(public readonly string $assignmentId) {}
}
