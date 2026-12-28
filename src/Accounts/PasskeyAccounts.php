<?php

namespace EduKSX\Core\Accounts;

use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\StepUp;

/**
 * Brücke zum Kontomodell des Moduls für die Passkey-Pflicht lokaler Konten (#424, KONZEPT-ANMELDUNG §3d). Erst wer sie
 * bindet, nutzt die Pflicht:
 *
 *     $this->app->bind(PasskeyAccounts::class, UserManagement::class);
 *
 * Schreibende Methoden laufen in einer Transaktion des Core. Pflichten ausserhalb dieser Schnittstelle:
 *
 * - Nach **jedem** richtigen Passwort {@see PasskeyRequirement::afterPassword()} fragen und nur bei `Open` und `Prompt` eine
 *   Sitzung öffnen. Das gilt für jeden Weg mit Passwort, auch «Angemeldet bleiben» nach dem Zurücksetzen des Passworts.
 * - Ein Wiederherstellungscode meldet nie an, solange die Pflicht für das Konto gilt (PP3).
 * - In einer Sitzung ohne zweiten Faktor richtet die Person weder Einmalcode noch Passkey ein und ändert die eigene Adresse nicht:
 *   Der erste Passkey entsteht nur über {@see PasskeySetup}. Sonst genügte ein gestohlenes Passwort (PP10).
 * - Einen weiteren Passkey nur nach {@see StepUp::isFreshWithPasskey()} einrichten lassen und beim Entfernen
 *   `secondFactorRequired: PasskeyRequirement::applies($id)` mitgeben, damit der letzte bleibt (PK7).
 * - {@see Passkeys::login()}: `$active` weist gesperrte Konten ab.
 * - Beim Annehmen einer Einladung ein Passwort mit mindestens 15 Zeichen verlangen (`PasswordRules::rule()`).
 * - Den Sperrgrund {@see PasskeyRequirement::LOCK_REASON} in der Verwaltung benennen. Zurück geht es mit Entsperren und danach
 *   Zurücksetzen; Entsperren allein öffnet nichts.
 * - Eine echte Warteschlange: Mit `sync` verrät die Dauer von {@see PasskeySetup::requestRecovery()}, ob es das Konto gibt.
 * - Routen der Einrichtung sperren die Sitzung (`->block()`).
 * - Das Recht `accounts.passkey_exception` im Manifest als privilegiert nennen.
 * - Seite hinter dem Link: `Referrer-Policy: no-referrer`, Drosselung je Adresse, Token im Zugriffsprotokoll unkenntlich.
 *
 * @experimental
 */
interface PasskeyAccounts extends ManagedAccounts
{
    /** Konto nach seiner ID, in jeder Organisation; null, wenn es nicht besteht. */
    public function passkeyAccount(string $accountId): ?PasskeyAccount;

    /**
     * Alle Konten der Installation, auch gesperrte; für den täglichen Lauf. Bei vielen Konten einen Generator liefern.
     *
     * @return iterable<PasskeyAccount>
     */
    public function passkeyAccounts(): iterable;

    /** Einmalcode (TOTP) prüfen und verbrauchen; nie ein Wiederherstellungscode. */
    public function verifyCode(string $accountId, #[\SensitiveParameter] string $code): bool;

    /** Nur den Einmalcode (TOTP) löschen; Wiederherstellungscodes und Sitzungen bleiben. */
    public function forgetCode(string $accountId): void;

    /** @return list<string> Hashes der Wiederherstellungscodes */
    public function recoveryCodes(string $accountId): array;

    /** @param  list<string>  $hashes  ersetzt alle bisherigen */
    public function storeRecoveryCodes(string $accountId, array $hashes): void;

    /** Neues Passwort der Person selbst speichern (gehasht); zählt nicht als «über einen Link zurückgesetzt». */
    public function setPassword(string $accountId, #[\SensitiveParameter] string $password): void;

    /** Alle Sitzungen des Kontos beenden, auch «Angemeldet bleiben». */
    public function endSessions(string $accountId): void;
}
