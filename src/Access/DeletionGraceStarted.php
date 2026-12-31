<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Nach dem Aufheben einer Einschränkung läuft die einmalige Nachfrist, weil die Löschfrist abgelaufen ist (DB-Standard B13 EB6 c, #523):
 * Führt das Modul eine bestätigte Adresse, teilt es der Person das Datum der Löschung mit. Nur IDs und das Datum, keine Geschäftsnummer.
 *
 * @experimental
 */
final class DeletionGraceStarted
{
    use Dispatchable;

    /** @param  string  $deleteOn  frühester Tag der Löschung (JJJJ-MM-TT) */
    public function __construct(public readonly string $organizationId, public readonly string $resource, public readonly string $recordId, public readonly string $deleteOn) {}
}
