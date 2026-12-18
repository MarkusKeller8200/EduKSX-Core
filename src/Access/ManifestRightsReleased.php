<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Normale Rechte eines Updates sind auf Einstellung der Organisation von selbst wirksam geworden (E39). Das Modul
 * meldet es den Personen mit `access.mappings.update`.
 *
 * @experimental
 */
final class ManifestRightsReleased
{
    use Dispatchable;

    /** @param  array<string, list<string>>  $rights  Modulrolle → neu wirksame Rechte */
    public function __construct(public readonly string $organizationId, public readonly array $rights) {}
}
