<?php

namespace EduKSX\Core\Federation;

/**
 * Ergänzung zu {@see AccountReconciliation} für Module, die die Organisation beim Konto nicht speichern (EduKSX-Architektur
 * KONZEPT-BESTANDSABGLEICH BA17, KONZEPT-ROLLEN GR6 und GR8; Core #488). Mit `eduksx.ident_reconciliation.per_account` fragt
 * der Abgleich je Konto ohne Organisation. `memberships()`, `hasLocalAssignment()` und `removeMembership()` ruft er dann nie auf.
 *
 * - `removed` und `unassigned`: Ein aus Ident entstandenes Konto ruht sofort ({@see rest()}). Bestätigen es die folgenden
 *   Läufe, löscht der Core es frühestens nach 30 Tagen mit `delete()`. Ein Konto, das schon vor der Verknüpfung
 *   bestand, ruht nicht: Sitzungen und Token aus Ident enden sofort ({@see ManagesIdentityLinks::endingLink()}, VK5), nach
 *   derselben Frist verliert es nur die Verknüpfung. Gelöscht wird es nie.
 * - `unknown`: wie bisher `suspend()` ohne Organisation und `delete()`.
 *
 * Übernahme durch die Person und Mitteilung nach GR8 führt das Modul. Übernimmt sie das Konto, ruft das Modul in einer Transaktion zuerst
 * `IdentReconciliation::forgetAccount()` auf und ändert danach Herkunft und Verknüpfung: So wartet eine Übernahme auf einen Lauf, der
 * das Ruhen gerade beendet, und umgekehrt. Danach prüft es, ob das Konto noch besteht.
 *
 * Verbindlich: idempotent, keine Personendaten in Ausnahmetexten, kurz halten.
 *
 * @experimental
 */
interface RestsAccounts extends AccountReconciliation
{
    /**
     * Welche dieser Konten sind aus Ident entstanden (GR5) und seither nicht von der Person übernommen? Im Zweifel fehlt ein
     * Konto in der Antwort: Es bleibt dann bestehen und verliert nur die Verknüpfung.
     *
     * @param  list<string>  $accountIds  höchstens 500
     * @return list<string>
     */
    public function createdFromIdent(array $accountIds): array;

    /**
     * Konto ruhen lassen (GR8): Alle Sitzungen und «Angemeldet bleiben» enden sofort, danach keine Anmeldung, auch nicht lokal, keine
     * Anzeige und keine Benachrichtigung ausser der einen Mitteilung an die Person. Ruht das Konto schon, z. B. nach einem
     * Ereignis, ändert der Aufruf nichts und schickt keine zweite Mitteilung.
     */
    public function rest(string $accountId): void;

    /**
     * Ruhen aufheben, weil Ident wieder `active` meldet oder sich die Person mit einer geltenden Rolle für das Modul anmeldet. Der
     * Core ruft es bei jeder solchen Anmeldung vor `isLocked()` auf. Hebt nur das Ruhen auf, nie eine Sperre.
     */
    public function wake(string $accountId): void;
}
