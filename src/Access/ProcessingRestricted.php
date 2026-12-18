<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Eine Bearbeitung wurde eingeschränkt (E84 c, B13 EB4): Das Modul entfernt vorhandene Angaben der Person aus Auszug, Suchindex, Zwischenspeicher und Versandwarteschlange und gibt nach aussen nur noch die ID und das Kennzeichen weiter. Nur IDs, keine Geschäftsnummer.
 *
 * @experimental
 */
final class ProcessingRestricted
{
    use Dispatchable;

    public function __construct(public readonly string $organizationId, public readonly string $restrictionId, public readonly string $resource, public readonly string $recordId) {}
}
