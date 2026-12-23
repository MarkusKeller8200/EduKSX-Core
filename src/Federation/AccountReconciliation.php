<?php

namespace EduKSX\Core\Federation;

/**
 * Ergänzung zu {@see AccountLifecycle} für den Bestandsabgleich mit Ident (EduKSX-Architektur
 * `docs/KONZEPT-BESTANDSABGLEICH.md`, BA1–BA16; Core #310). Der Core fragt mit den Konten, die das Modul aus Ident führt,
 * bei Ident nach und holt verpasste Löschungen und Entzüge in zwei Schritten nach:
 *
 * 1. **sofort und umkehrbar:** `suspend()` sperrt das Konto (Status `unknown`) bzw. lässt die Zugehörigkeit ruhen
 *    (`removed`, `unassigned` ohne lokale Zuweisung);
 * 2. **nach Bestätigung** frühestens 24 Stunden später: dieselben Wege wie die Ereignisse, also `delete()` bzw.
 *    `removeMembership()` aus {@see AccountLifecycle}.
 *
 * Den Vermerk aus Schritt 1 führt der Core (`ident_reconciliation_marks`); das Modul fragt ihn mit
 * `IdentReconciliation::isSuspended()` ab. So hebt `release()` nie eine andere Sperre auf (§4.2): Das Modul darf den
 * Vermerk nicht mit seiner eigenen Sperre zusammenlegen.
 *
 * Verbindlich wie bei {@see AccountLifecycle}: idempotent, keine Personendaten in Ausnahmetexten, kurz halten.
 *
 * @experimental
 */
interface AccountReconciliation extends AccountLifecycle
{
    /**
     * Organisationen, zu denen die Konten im Modul gehören (nur Zugehörigkeiten aus Ident), je Konto-ID. Verbindlich:
     * auch ruhende Zugehörigkeiten (Schritt 1) gehören dazu; fehlt eine, gilt sie als im Modul entfernt, und der Core
     * löscht nur seinen Vermerk. Konten ohne
     * Zugehörigkeit dürfen fehlen; sie fragt der Abgleich nicht an (sie sind nach K2 gesperrt und werden nach der Frist
     * des Moduls gelöscht).
     *
     * @param  list<string>  $accountIds  höchstens 500
     * @return array<string, list<string>> Konto-ID → Organisations-IDs (UUID)
     */
    public function memberships(array $accountIds): array;

    /**
     * Führt das Modul für die Person in dieser Organisation eine eigene, lokale Zuweisung (Rollenkonzept im Core)? Dann
     * hat `unassigned` keine Wirkung (BA10). Eine ruhende lokale Zuweisung (KONZEPT-ROLLEN MX6) zählt nicht (#497).
     */
    public function hasLocalAssignment(string $accountId, string $organizationId): bool;

    /**
     * Schritt 1: ohne Organisation das Konto sperren, mit Organisation die Zugehörigkeit ruhen lassen. Verbindlich (Auflage
     * C2 und A11): Sitzungen und «Angemeldet bleiben» enden sofort, ohne Organisation alle, mit Organisation die in dieser
     * Organisation. Danach gilt der Vermerk bei jeder Anmeldung und jedem Zugriff (`Events\IdentReconciliation::isSuspended()`).
     */
    public function suspend(string $accountId, ?string $organizationId): void;

    /**
     * Den Vermerk aus Schritt 1 aufheben, weil Ident wieder `active` meldet. Hebt nur diesen Vermerk auf, nie eine
     * Sperre des Moduls oder eine aus einem Ereignis.
     */
    public function release(string $accountId, ?string $organizationId): void;
}
