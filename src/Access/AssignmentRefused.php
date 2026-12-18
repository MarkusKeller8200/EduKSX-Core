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
    /** @param  list<string>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('Zuweisung abgewiesen.');
    }
}
