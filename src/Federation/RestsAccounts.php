<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;

/**
 * Ergänzung zu {@see AccountReconciliation} für Module, die die Organisation beim Konto nicht speichern (EduKSX-Architektur
 * KONZEPT-BESTANDSABGLEICH BA17, KONZEPT-ROLLEN GR6 und GR8; Core #488). Mit `eduksx.ident_reconciliation.per_account` fragt
 * der Abgleich je Konto ohne Organisation. `memberships()`, `hasLocalAssignment()` und `removeMembership()` ruft er dann nie auf:
 * Lokale Zuweisungen eines verknüpften Kontos ruhen immer (MX5, MX6) und zählen nicht.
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
     * Ereignis, schickt der Aufruf keine zweite Mitteilung und lässt die Frist weiterlaufen; nur der Zeitpunkt des letzten Anlasses
     * ({@see wakeResting()}) ändert sich.
     */
    public function rest(string $accountId): void;

    /**
     * Von diesen Konten jene wecken, die ruhen und seit `$before` keinen neuen Anlass dafür hatten; Antwort: die geweckten. Gemeint ist
     * jedes Ruhen nach GR8, auch nach einem Ereignis von Ident; eine Sperre bleibt, ebenso eine
     * verlangte Löschung und das Ende nach der Frist ohne Anmeldung. Der Core ruft es im Bestandsabgleich für
     * Konten auf, die Ident als `active` bestätigt (#495).
     *
     * Es zählt der **letzte** Anlass, nicht der Beginn des Ruhens: Endet auch die zweite Schule, während der Lauf fragt, ist die Auskunft
     * überholt. Das Modul hält darum je Anlass den Zeitpunkt fest, auch wenn das Konto schon ruht, und prüft und weckt in einem
     * Schritt (ein `UPDATE` mit beiden Bedingungen), nicht nacheinander.
     *
     * @param  list<string>  $accountIds  höchstens 500
     * @return list<string>
     */
    public function wakeResting(array $accountIds, CarbonImmutable $before): array;

    /**
     * Ruhen aufheben, weil Ident wieder `active` meldet oder sich die Person mit einer geltenden Rolle für das Modul anmeldet. Der
     * Core ruft es bei jeder solchen Anmeldung vor `isLocked()` auf. Hebt nur das Ruhen auf, nie eine Sperre.
     */
    public function wake(string $accountId): void;
}
