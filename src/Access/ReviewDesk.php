<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;

/**
 * Vertrag der gemeinsamen Rechteverwaltung für die jährliche Überprüfung (Rollenkonzept F138, Schritt 2; #516). Es gelten
 * dieselben Regeln wie bei {@see AssignmentDesk}; der Trait `Testing\AssertsReviewDesk` prüft sie. Ab Werk gelten die
 * Tabellen des Core ({@see LocalReviewDesk}). Wer eine eigene Umsetzung bindet, bindet beide Verträge.
 *
 * @experimental
 */
interface ReviewDesk
{
    /** Darf die Person die Überprüfung sehen und Zuweisungen anderer bestätigen? */
    public function mayConfirm(AccessActor $who): bool;

    /** Bis wann in diesem Durchgang zu bestätigen ist; danach wird gesperrt. */
    public function deadline(AccessActor $who): DateTimeImmutable;

    /**
     * Was in dieser Organisation noch zu bestätigen ist. Die Einsicht steht im Sicherheitsprotokoll, auch die abgewiesene.
     *
     * @return list<ReviewEntry>
     *
     * @throws StepRefused
     */
    public function due(AccessActor $who): array;

    /**
     * Eine Zuweisung bestätigen, nie die eigene.
     *
     * @param  string  $version  Stand aus {@see ReviewEntry::$version}
     *
     * @throws StepRefused
     */
    public function confirm(AccessActor $who, string $id, string $version): void;
}
