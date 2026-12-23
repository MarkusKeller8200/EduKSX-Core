<?php

namespace EduKSX\Core\Federation;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Ergänzung zu `ModeAccounts`: Der Core legt die zwei Notfallkonten an, setzt sie zurück, sperrt und entfernt sie mit
 * `eduksx:notfallkonto` (KONZEPT-ANMELDUNG NK1–NK6, #352). Das Modul speichert sie in seinem Kontomodell; Ablauf, Protokoll und
 * Meldung an die Funktionsadressen führt der Core. Herausgelöst aus EduKSX-Registry (#432).
 *
 * Pflichten des Moduls:
 * - Kein anderer Weg ändert ein Notfallkonto: nicht die Benutzerverwaltung, nicht «Passwort vergessen», keine Einladung.
 * - Nach **jeder** Anmeldung eines Notfallkontos, auch mit Passkey, `AuthMode::localLoginSucceeded()` (NK4); nach richtigem Passwort und falschem Faktor
 *   {@see EmergencyAccess::codeFailed()}.
 * - Einen Passkey für ein Notfallkonto nur mit `Passkeys::registrationOptions(…, deviceBoundOnly: true)` einrichten (NK3).
 * - `emergencyAccountsReady()` bleibt der Riegel des Moduls: Solange es falsch meldet, lässt sich der Anmeldemodus nicht umschalten.
 *
 * @experimental
 */
interface EmergencyAccounts extends ModeAccounts
{
    /** Notfallkonto 1 oder 2, auch wenn es gesperrt ist; null, wenn es nicht besteht. */
    public function emergencyAccount(int $number): ?Authenticatable;

    /**
     * Notfallkonto anlegen oder, wenn es besteht, dasselbe Konto mit neuen Zugangsdaten versehen und entsperren. Passwort gehasht und
     * Schlüssel verschlüsselt speichern, `$totpStep` als zuletzt verwendeten Zeitschritt; bisherige Wiederherstellungscodes löschen und alle
     * Sitzungen beenden. Läuft in der Transaktion des Core.
     */
    public function storeEmergencyAccount(int $number, string $login, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $totpSecret, int $totpStep): Authenticatable;

    /** Hat das Konto einen bestätigten Einmalcode (TOTP)? Passkeys prüft der Core selbst. */
    public function hasEmergencyCode(Authenticatable $account): bool;

    /** Sperren und alle Sitzungen beenden. */
    public function lockEmergencyAccount(Authenticatable $account): void;

    /** Löschen wie jedes Konto des Moduls, mit den Pflichten des Core beim Löschen. */
    public function removeEmergencyAccount(Authenticatable $account): void;
}
