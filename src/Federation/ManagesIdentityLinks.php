<?php

namespace EduKSX\Core\Federation;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Optionale Ergänzung zum `AccountResolver` (KONZEPT-ANMELDUNG §4a, VK12; #453): was nur das Modul weiss, wenn eine
 * Verknüpfung gelöst wird. Ohne diese Schnittstelle lässt sich über `Access\LinkManagement` nichts lösen.
 *
 * @experimental
 */
interface ManagesIdentityLinks
{
    /**
     * Bleibt dem Konto ohne diesen Anbieter ein anderer zulässiger Anmeldeweg? Verbindlich false für Konten zugeordneter
     * Organisationen im Modus `mixed`: Dort löst nur die Kontoverwaltung (VK5). Den Modus `federated` prüft der Core.
     */
    public function hasOtherLogin(Authenticatable $account, string $provider): bool;

    /** Hat die handelnde Person das Recht zur Benutzerverwaltung der Organisation dieses Kontos (VK6)? */
    public function mayManageLinks(Authenticatable $manager, Authenticatable $account): bool;

    /**
     * Alle Sitzungen des Kontos aus diesem Anbieter und «Angemeldet bleiben» sofort beenden, auch die laufende. Kann das
     * Modul sie nicht unterscheiden, beendet es alle Sitzungen des Kontos. Idempotent halten; wirft die Methode, bleibt
     * die Verknüpfung bestehen.
     */
    public function endingLink(string $accountId, string $provider): void;

    /**
     * Person benachrichtigen (VK4): Die Kontoverwaltung hat die Verknüpfung gelöst (`unlinked`) oder eine neue freigegeben
     * (`released`). Aufruf nach dem Abschluss; ein Fehler hier macht nichts rückgängig.
     *
     * @param  'unlinked'|'released'  $change
     */
    public function linkChanged(Authenticatable $account, string $provider, string $change): void;
}
