<?php

namespace EduKSX\Core\Access;

/**
 * Objekt, das seine stabile Referenz für das Sicherheitsprotokoll nennt (docs/KONZEPT-ROLLEN.md «Entscheide 1.22»,
 * E77 k, #282). Das Gate ({@see AccessGates}) gibt sie bei Rechten mit erhöhtem Schutz an die Prüfung weiter; ohne
 * sie wird ein solches Recht verweigert.
 *
 * @experimental
 */
interface AccessRecord
{
    /**
     * Stabile Referenz des Datensatzes (DB-Standard B11) als UUID oder ULID: nie ein Name, nie ein Feldinhalt.
     */
    public function accessRecord(): string;
}
