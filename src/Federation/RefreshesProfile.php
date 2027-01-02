<?php

namespace EduKSX\Core\Federation;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Geänderte Namen und Adressen aus Ident nachführen (KONZEPT-ANMELDUNG FA9, #686). Setzt ein Modul diese Ergänzung um, fragt
 * `Accounts\ProfileRefresh` die Person nach einer Meldung aus Ident bei der nächsten Anmeldung, ob es die neuen Angaben übernehmen soll.
 *
 * Pflege im Modul meldet das Modul selbst: `ProfileRefresh::maintained()`, sobald die Person oder die Kontoverwaltung Name oder
 * Adresse hier ändert. Sonst böte der Core an, sie mit den Angaben aus Ident zu überschreiben.
 *
 * `isPrivileged()` nennt hier jedes Konto ab Rang 2, auch mit nur lokal geführten Rollen (`ManagedAccount::$privileged`): Sonst übernähme ein
 * geschütztes Konto eine neue Adresse ohne Prüfung durch die Kontoverwaltung (ZF11).
 *
 * @experimental seit #686
 */
interface RefreshesProfile extends AccountResolver, OffersAccount
{
    /**
     * Von der Person bestätigte Angaben beim Konto speichern; enthält nur, was sich ändert, nie null. Kein Anlass zum Lösen der
     * Verknüpfung (VK14), und die bisherigen Werte nicht aufbewahren oder protokollieren. Läuft in einer Transaktion des Core.
     *
     * @param  array<string, string>  $profile
     */
    public function applyProfile(Authenticatable $account, #[\SensitiveParameter] array $profile): void;

    /** Wo die Person falsche Angaben berichtigen lässt und eine Änderung beanstandet, z. B. «Sekretariat, Telefon …». Steht auch in der Mail an die bisherige Adresse. */
    public function profileCorrection(Authenticatable $account): string;
}
