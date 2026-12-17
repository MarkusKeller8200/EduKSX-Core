<?php

namespace EduKSX\Core\Access;

use RuntimeException;

/**
 * Der Claim `eduksx_roles` ist ungültig oder passt nicht zu Modul, Organisation oder Zeit. Folge ist immer: kein
 * Zugriff (R34). Die Gründe sind für das Protokoll gedacht, nicht für die Antwort an den Aufrufer.
 *
 * @experimental
 */
final class InvalidRoleClaim extends RuntimeException
{
    /** @param  list<string>  $reasons */
    public function __construct(public readonly array $reasons)
    {
        parent::__construct('Claim eduksx_roles abgewiesen: '.implode(' ', $reasons));
    }
}
