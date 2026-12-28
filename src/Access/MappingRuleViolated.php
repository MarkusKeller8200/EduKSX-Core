<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Die veröffentlichte Zuordnung einer Organisation gibt einer Rolle das Recht für die eingeschränkte Bearbeitung,
 * obwohl sie es nie erhält (E84 f, F126), zum Beispiel einer eigenen Rolle unter der Systemadministration. Die Zuordnung
 * bleibt unverändert wirksam; das Modul meldet das der Rechteverwaltung der Schule, die eine neue veröffentlicht. Kommt
 * je Version einmal. Nur IDs, keine Namen.
 *
 * @experimental
 */
final class MappingRuleViolated
{
    use Dispatchable;

    public function __construct(public readonly string $organizationId, public readonly string $mappingId) {}
}
