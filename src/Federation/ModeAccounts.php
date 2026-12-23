<?php

namespace EduKSX\Core\Federation;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Ergänzung zum `AccountResolver` für den Moduswechsel (KONZEPT-ANMELDUNG §2, Core #189). Nur ein Resolver, der auch
 * diese Schnittstelle umsetzt, erlaubt das Umschalten auf `federated` oder `mixed`; sonst bleibt das Modul bei `local`.
 * Verbindlich: Konto-IDs sind UUIDs, damit das Sicherheitsprotokoll die handelnde Person nachweist. Wer den Resolver
 * nach dem Umschalten nicht mehr einbindet, sperrt auch die Notfallkonten: dann zuerst `eduksx:anmeldemodus local`.
 *
 * @experimental
 */
interface ModeAccounts
{
    /**
     * Notfallkonto (Break-Glass, KONZEPT-ANMELDUNG §2)? Verbindlich: ein Notfallkonto hat einen zweiten Faktor (Passkey
     * oder TOTP) und wird nur per Befehl auf dem Server angelegt oder zurückgesetzt.
     */
    public function isEmergency(Authenticatable $account): bool;

    /** Konto aus der öffentlichen Selbstregistrierung (nur im Modus `mixed` von Bedeutung)? */
    public function isExternal(Authenticatable $account): bool;

    /**
     * Stehen beide Notfallkonten mit bestätigtem zweitem Faktor bereit (NK1)? Ohne das kein Umschalten. Der Core verlangt zusätzlich, dass er
     * die zwei Konten zählen kann: mit {@see EmergencyAccounts} oder {@see PasskeyEnforcementAccounts::readyEmergencyAccounts()} (#352).
     */
    public function emergencyAccountsReady(): bool;

    /**
     * Lokale Sitzungen und «Angemeldet bleiben» aller normalen Konten beenden (Entscheid 18.12.2026: beim Umschalten
     * sofort). Ausgenommen: Notfallkonten und `$except` (die Admin, die umschaltet). Zurücksetzen des Passworts darf ab
     * dann nicht mehr in eine Anmeldung münden.
     */
    public function revokeLocalSessions(Authenticatable $except): void;

    /**
     * Interne IDs aller aktiven (nicht gesperrten, nicht deaktivierten) Konten; nur IDs, nie Namen.
     *
     * @return iterable<string>
     */
    public function activeAccountIds(): iterable;

    /** Konto deaktivieren (nicht löschen), nach der Übergangsfrist; Löschfrist regelt das Löschkonzept des Moduls. */
    public function deactivate(string $accountId): void;
}
