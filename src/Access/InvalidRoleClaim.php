<?php

namespace EduKSX\Core\Access;

use RuntimeException;

/**
 * Der Claim `eduksx_roles` oder `eduksx_platform` ist ungültig oder passt nicht zu Modul, Organisation oder Zeit. Folge ist immer: kein
 * Zugriff (R34). Die Gründe stehen nur in `$reasons`, nie in der Meldung:
 * Sie können Zuweisungs-IDs nennen und gehören weder in die Antwort an den Aufrufer noch ungefiltert ins Protokoll.
 *
 * @experimental
 */
final class InvalidRoleClaim extends RuntimeException
{
    /** @param  list<string>  $reasons */
    public function __construct(public readonly array $reasons)
    {
        parent::__construct('Claim abgewiesen.');
    }
}
