<?php

namespace EduKSX\Core\Federation;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Ergänzung zu `ModeAccounts` für den Modus `mixed` (Architektur KONZEPT-ROLLEN §8h MX8; #442): Selbstregistrierte
 * Externe mit Verwaltungsrechten melden sich nur lokal an, wenn diese Rechte ausschliesslich aus gekennzeichneten
 * fachlichen Plattformrollen (z. B. Moderation) oder aus einer selbst gegründeten Organisation stammen. Der Core prüft
 * seine eigenen Zuweisungen; das Modul bestätigt hier, dass es dem Konto ausserhalb davon keine Verwaltungsrechte gibt.
 *
 * Verbindlich für diese Konten: zweiter Faktor bei jeder lokalen Anmeldung ({@see AuthMode::requiresSecondFactor()}) und
 * höchstens 30 Minuten ohne Aktivität (Middleware `SessionTimeout`).
 *
 * @experimental
 */
interface ExternalPrivileges
{
    /** Hat das Konto im Modul Verwaltungsrechte, die nicht aus Zuweisungen des Core stammen? */
    public function hasOtherPrivileges(Authenticatable $account): bool;
}
