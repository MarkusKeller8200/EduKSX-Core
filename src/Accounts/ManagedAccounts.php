<?php

namespace EduKSX\Core\Accounts;

use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Brücke zum Kontomodell des Moduls für die Benutzerverwaltung (#95). Core führt keine Konten; das Modul bindet eine
 * Umsetzung im ServiceProvider:
 *
 *     $this->app->bind(ManagedAccounts::class, UserManagement::class);
 *
 * Schreibende Methoden laufen in einer Transaktion des Core. Pflichten ausserhalb dieser Schnittstelle:
 *
 * - Vor **jeder** Änderung von Adresse oder Passwort durch eine andere Person {@see AccountManagement::mayChangeCredentials()}
 *   fragen (ZF6).
 * - Bei **jeder** Anmeldung und vor jedem Einrichten eines Faktors {@see AccountManagement::mustUseLink()} fragen: Bei true
 *   öffnet das Passwort keine Sitzung, und einrichten geht nur über den Link. Das gilt auch für den Zwang zum Einrichten.
 * - Die Seite hinter dem Link: `Referrer-Policy: no-referrer`, Drosselung je Adresse, das Token im Zugriffsprotokoll des
 *   Webservers unkenntlich machen, den neuen Faktor in `$setup` von {@see AccountManagement::completeReset()} speichern.
 *
 * @experimental
 */
interface ManagedAccounts
{
    /**
     * Organisation, in der die handelnde Person Konten verwaltet (UUID). null heisst Plattform und nie «unbekannt»: Fehlt
     * einem anderen Konto die Organisation, eine Ausnahme werfen.
     */
    public function organizationId(Authenticatable $actor): ?string;

    /** Handelnde Person aktiv (nicht gesperrt, nicht gelöscht)? */
    public function isActive(Authenticatable $actor): bool;

    /**
     * Konten dieser Organisation in der Reihenfolge der Anzeige.
     *
     * @return iterable<ManagedAccount>
     */
    public function accounts(?string $organizationId): iterable;

    /**
     * Ist dieses Konto aktiv und hat es dieses Recht in dieser Organisation noch? Gefragt beim Bestätigen, ob die erste
     * Person noch handeln dürfte.
     */
    public function hasRight(string $accountId, string $right, ?string $organizationId): bool;

    /** Konto dieser Organisation; null, wenn es dort nicht besteht. */
    public function account(string $accountId, ?string $organizationId): ?ManagedAccount;

    /**
     * Rang der handelnden Person verglichen mit dem Rang des Kontos ({@see AccountRank}, ZF8): 1 = höher, 0 = gleich,
     * -1 = tiefer oder nicht vergleichbar. Nicht «wer hat mehr Rechte»: Die Kontoverwaltung steht auf Rang 3, auch ohne ein
     * Fachrecht. Es zählt der höchste Rang der letzten 7 Tage über **alle** Organisationen und die Plattform:
     *
     *     return AccountRank::of($actor->id, $actor->rights()) <=> AccountRank::of($accountId, $rightsOfLast7Days);
     *
     * Ob ein tieferes Konto auf Rang 1 oder 2 steht, sagt {@see ManagedAccount::$privileged}; beide Angaben aus denselben Rechten ableiten.
     * -1 auch bei einem Konto mit Rechten in mehreren Organisationen, wenn das Modul sie nicht als Zuweisungen des Core führt, und im
     * Zweifel: Dann bleibt es beim Befehl auf dem Server.
     */
    public function compareRights(Authenticatable $actor, string $accountId): int;

    /**
     * Ist es das letzte aktive Konto, das die Verwaltung dieser Organisation führen kann? Läuft in der Transaktion des
     * Sperrens: Die Verwaltungskonten dabei mit `lockForUpdate()` lesen, sonst sperren zwei Personen einander zugleich.
     */
    public function isLastAdministrator(string $accountId, ?string $organizationId): bool;

    /**
     * Konto sperren, Grund festhalten (auch wenn es schon gesperrt ist: Ein Verdacht ersetzt einen harmlosen Grund) und alle Sitzungen beenden, auch «Angemeldet bleiben». Die Sperre gilt für jeden
     * Zugang: Passwort, Passkey, Ident, andere Anbieter und Zugriffstoken.
     */
    public function lock(string $accountId, string $reason): void;

    public function unlock(string $accountId): void;

    /**
     * Einmalcode (TOTP) und Wiederherstellungscodes löschen und alle Sitzungen beenden (ZF3, ZF5). Passkeys löscht der Core.
     */
    public function clearSecondFactor(string $accountId): void;

    /** Stimmt das Passwort dieses Kontos? Mit gleicher Antwortzeit wie bei der Anmeldung. */
    public function verifyPassword(string $accountId, #[\SensitiveParameter] string $password): bool;

    /**
     * Wann wurde das Passwort zuletzt über einen Link per Mail zurückgesetzt oder von einer anderen Person gesetzt? null =
     * nie. Ist es nicht bekannt (z. B. vor der Einführung des Feldes), den jetzigen Zeitpunkt nennen: Dann geht es nur mit Code.
     */
    public function passwordResetByLinkAt(string $accountId): ?DateTimeInterface;

    /**
     * Wann hat zuletzt eine andere Person die Adresse dieses Kontos geändert, auch durch einen Import oder Abgleich? null =
     * nie. Ist es nicht bekannt, den jetzigen Zeitpunkt nennen.
     */
    public function addressChangedByOtherAt(string $accountId): ?DateTimeInterface;
}
