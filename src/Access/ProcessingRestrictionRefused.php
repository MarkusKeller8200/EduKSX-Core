<?php

namespace EduKSX\Core\Access;

use RuntimeException;

/**
 * Ein Schritt der eingeschränkten Bearbeitung ist abgewiesen (E84): fehlendes Recht, ungültige Angaben oder ein
 * Zustand, der ihn nicht zulässt. Die Gründe sind für die handelnde Person bestimmt, ohne Angaben der betroffenen Person.
 *
 * @experimental
 */
final class ProcessingRestrictionRefused extends RuntimeException
{
    /** @param  list<string>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('Eingeschränkte Bearbeitung: Schritt abgewiesen.');
    }
}
