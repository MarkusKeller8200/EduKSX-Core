<?php

namespace EduKSX\Core\Access;

use RuntimeException;

/**
 * Ein Schritt an einer eigenen Rolle der Schule wurde abgewiesen ({@see CustomRoles}). Die Gründe nennen nur Regeln, keine Personen.
 *
 * @experimental
 */
final class CustomRoleRefused extends RuntimeException
{
    /** @param  list<string>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('Eigene Rolle abgewiesen.');
    }
}
