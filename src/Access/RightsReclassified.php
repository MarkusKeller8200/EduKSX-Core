<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Ein Update stuft Felder von «erhöhter Schutz» zu «besonders schützenswert» um (E77 p, #297): Ein Recht `*_protected` ist
 * weggefallen, das passende `*_sensitive` wartet auf die Freigabe der Organisation. Das Modul meldet es den Personen mit
 * `access.mappings.update`, bevor das neue Recht wirkt. Zuweisungen bleiben unverändert; Delegationen der genannten
 * Funktionsrollen enden mit der Freigabe.
 *
 * @experimental
 */
final class RightsReclassified
{
    use Dispatchable;

    /** @param  list<array{from: string, to: string, module_roles: list<string>, function_roles: list<string>}>  $changes */
    public function __construct(public readonly string $organizationId, public readonly array $changes) {}
}
