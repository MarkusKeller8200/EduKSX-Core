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
     * Organisationen im Modus `mixed` (VK5), ausser ihre Organisation ist auf die lokale Anmeldung zurückgekehrt
     * ({@see AuthMode::returnsToLocal()}, AU4): Dann true, sobald das Konto ein Passwort hat. Bei false löst auch die Kontoverwaltung nicht direkt, sondern stellt zuerst einen
     * Anmeldeweg her, z. B. mit dem Umstellen auf Passwort (#497). Beim eigenen Lösen prüft der Core den Modus `federated`.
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
     * Person benachrichtigen (VK4): Die Kontoverwaltung oder der Bestandsabgleich hat die Verknüpfung gelöst (`unlinked`) oder eine neue freigegeben
     * (`released`), die Verknüpfung nach einer Anfrage bestätigt (`confirmed`) oder ein neues Konto freigegeben (`new_account`; VK4 b, #500).
     * Nach einer irrtümlichen Verknüpfung (VK4 d): `corrected` an die Person des bisherigen Kontos, `target` an jene des Kontos, das sie
     * selbst noch bestätigt; beide Nachrichten ohne Angaben zum anderen Konto. Die Nachricht `unlinked` sagt auch, dass bis zur Freigabe weder neu verknüpft wird noch ein neues Konto entsteht
     * (dies längstens 12 Monate), und nennt die zuständige Stelle und den Weg zur Auskunft; nie die handelnde Person. Aufruf nach dem Abschluss; ein Fehler hier macht nichts rückgängig.
     *
     * @param  'unlinked'|'released'|'confirmed'|'new_account'|'corrected'|'target'  $change
     */
    public function linkChanged(Authenticatable $account, string $provider, string $change): void;
}
