<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Eine Einschränkung der Bearbeitung ist aufgehoben (E84 d): Das Modul liefert die Angaben wieder nach seinen Regeln; von Sperren gedeckte Angaben bleiben verborgen (B13 EB7). Nur IDs.
 *
 * @experimental
 */
final class ProcessingRestrictionLifted
{
    use Dispatchable;

    public function __construct(public readonly string $organizationId, public readonly string $restrictionId, public readonly string $resource, public readonly string $recordId) {}
}
