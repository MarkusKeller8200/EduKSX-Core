<?php

namespace EduKSX\Core\Access;

use RuntimeException;

/**
 * Ein Schritt an der anpassbaren Zuordnung ist nicht zulässig ({@see RoleMappings}). Die Gründe nennen nur Regeln,
 * keine Personen.
 *
 * @experimental
 */
final class MappingRefused extends RuntimeException
{
    /** @param  list<string>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('Zuordnung abgewiesen.');
    }
}
