<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Die letzte wirksame Betriebsrolle der Plattform wurde nicht innert Frist überprüft (E41, E82). Sie bleibt wirksam,
 * damit der Plattformbetrieb handlungsfähig bleibt; das Modul meldet es der Stelle, die den Betrieb beauftragt hat.
 * Kommt höchstens einmal am Tag. Nur die ID der Zuweisung, keine Namen.
 *
 * @experimental
 */
final class PlatformReviewOverdue
{
    use Dispatchable;

    public function __construct(public readonly string $assignmentId) {}
}
