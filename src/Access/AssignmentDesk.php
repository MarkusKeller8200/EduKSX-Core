<?php

namespace EduKSX\Core\Access;

/**
 * Vertrag der gemeinsamen Rechteverwaltung für Zuweisungen und Anträge (Rollenkonzept E55, F138; #516). Die Seiten und
 * die Bausteine aus EduKSX-UI sprechen nur mit diesem Vertrag; woher die Zuweisungen kommen, sagt die Umsetzung: die
 * Tabellen des Core ({@see LocalAssignmentDesk}, ab Werk) oder eine andere Anwendung wie EduKSX-Ident.
 *
 *     $this->app->bind(AssignmentDesk::class, PortalAssignmentDesk::class);   // im Modul, das selbst führt
 *
 * Regeln für jede Umsetzung; der Trait `Testing\AssertsAssignmentDesk` prüft sie:
 *
 * - **GV1:** Organisation und handelndes Konto stehen in {@see AccessActor} und kommen aus der Anmeldung.
 * - **GV2:** Jeder Schritt prüft Recht, eigenes Konto und zweite Person selbst. Was die Person tun kann, steht in
 *   {@see AssignmentEntry::$steps}; die Seite entscheidet nichts.
 * - **GV3:** Abgewiesen wird nur mit {@see StepRefused} und einem Grund aus {@see StepReason}.
 * - **GV4:** Der Name einer Person ist freiwillig und nur zum Anzeigen da.
 * - **GV6:** Braucht ein Schritt eine frische Anmeldung, meldet das {@see StepReason::SignInRequired}.
 * - **GV7:** Jeder Schritt nennt den Stand, den die Person gesehen hat. Ist er veraltet, geschieht nichts
 *   ({@see StepReason::Changed}).
 * - Einträge einer anderen Organisation gibt es nicht ({@see StepReason::NotFound}). Einsichten und Schritte stehen im
 *   Sicherheitsprotokoll, auch abgewiesene Einsichten.
 *
 * Bis die zweite Umsetzung in EduKSX-Ident läuft, kann sich der Vertrag noch ändern.
 *
 * @experimental
 */
interface AssignmentDesk
{
    /** Darf die Person Zuweisungen eines Kontos ansehen? */
    public function mayRead(AccessActor $who): bool;

    /** Darf die Person offene Anträge sehen? */
    public function mayReview(AccessActor $who): bool;

    /** Kann die Person hier zurzeit Rollen vergeben oder beantragen? */
    public function mayRequest(AccessActor $who): bool;

    /**
     * Funktionsrollen, die sich in dieser Organisation vergeben lassen.
     *
     * @return array<string, string> Schlüssel → Bezeichnung
     */
    public function roles(AccessActor $who): array;

    /** @return list<string> Arten des Geltungsbereichs, die sich wählen lassen; nie einzelne Lernende oder Beziehungen */
    public function scopeTypes(AccessActor $who): array;

    /**
     * Offene Anträge der Organisation, älteste zuerst.
     *
     * @return list<AssignmentEntry>
     *
     * @throws StepRefused
     */
    public function pending(AccessActor $who): array;

    /**
     * Zuweisungen eines Kontos in dieser Organisation.
     *
     * @return list<AssignmentEntry>
     *
     * @throws StepRefused
     */
    public function assignments(AccessActor $who, string $account): array;

    /**
     * Rolle vergeben.
     *
     * @return bool true: sofort vergeben; false: beantragt, eine zweite Person entscheidet
     *
     * @throws StepRefused
     */
    public function request(AccessActor $who, AssignmentWish $wish): bool;

    /**
     * Schritt an einem Eintrag.
     *
     * @param  string  $version  Stand aus {@see AssignmentEntry::$version}
     *
     * @throws StepRefused
     */
    public function step(AccessActor $who, string $id, AssignmentStep $step, string $version): void;
}
