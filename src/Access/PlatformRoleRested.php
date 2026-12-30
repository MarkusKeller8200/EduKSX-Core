<?php

namespace EduKSX\Core\Access;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Eine lokale Plattformrolle ruht mit dem Anschluss an Ident (Architektur KONZEPT-ROLLEN §8p PE8; #563). Das Modul meldet es der
 * Person; die Meldung nennt nur Rolle, Datum und Kontaktstelle. Bei einem Servicekonto geht sie an die verantwortliche
 * Person. Kommt einmal je Zuweisung, nicht beim eigenen Verknüpfen. Nur Kennungen, keine Namen.
 *
 * @experimental
 */
final class PlatformRoleRested
{
    use Dispatchable;

    /**
     * @param  string  $actor  {@see Assignment::PERSON} oder {@see Assignment::SERVICE}
     * @param  string  $subject  Konto-ID im Modul oder ID des Servicekontos
     * @param  string  $at  Zeitpunkt (`Y-m-d\TH:i:s\Z`)
     */
    public function __construct(
        public readonly string $assignmentId,
        public readonly string $actor,
        public readonly string $subject,
        public readonly string $role,
        public readonly string $at,
    ) {}
}
