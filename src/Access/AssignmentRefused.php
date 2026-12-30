<?php

namespace EduKSX\Core\Access;

use RuntimeException;

/**
 * Eine lokale Zuweisung oder ein Schritt daran (genehmigen, sperren, entziehen) ist nicht zulässig. Die Verstösse
 * stehen als Texte in `$problems`; sie nennen Regeln, keine Konten und keine IDs, und lassen sich der vergebenden
 * Person zeigen. Folge ist immer: nichts geändert (R34).
 *
 * @experimental
 */
final class AssignmentRefused extends RuntimeException
{
    /**
     * @param  list<string>  $problems
     * @param  StepReason  $reason  Derselbe Grund aus der gemeinsamen Liste (GV3), für den Vertrag {@see AssignmentDesk}
     */
    public function __construct(public readonly array $problems, public readonly StepReason $reason = StepReason::Other)
    {
        parent::__construct('Zuweisung abgewiesen.');
    }
}
