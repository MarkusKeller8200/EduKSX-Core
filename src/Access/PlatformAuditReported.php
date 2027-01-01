<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Export oder Auskunft aus dem Sicherheitsprotokoll der Plattform (Architektur KONZEPT-ROLLEN §8d, PP7; #343). Das
 * Modul meldet es dem Plattformbetrieb und der auftraggebenden Stelle. Nur Art, Zweckkategorie und Anzahl der
 * Einträge: kein Konto, keine Person, keine Geschäftsnummer.
 *
 * @experimental
 */
final class PlatformAuditReported
{
    use Dispatchable;

    /**
     * @param  string  $kind  `export` oder `disclosure`
     * @param  string  $purpose  Zweckkategorie aus {@see PlatformAudit::PURPOSES}, oder `succession` bei der Herausgabe an die Rechtsnachfolge einer gelöschten Organisation ({@see AuditSuccession})
     */
    public function __construct(public readonly string $kind, public readonly string $purpose, public readonly int $entries) {}
}
