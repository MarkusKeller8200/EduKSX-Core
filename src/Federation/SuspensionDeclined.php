<?php

namespace EduKSX\Core\Federation;

use RuntimeException;

/**
 * Das Modul sperrt dieses Konto absichtlich nicht, etwa das letzte Konto der Verwaltung (EduKSX-Architektur KONZEPT-BESTANDSABGLEICH BA20;
 * Core #496). Zu werfen in {@see AccountReconciliation::suspend()} oder {@see RestsAccounts::rest()}, **bevor** etwas geändert ist:
 *
 *     throw new SuspensionDeclined;                       // Austritt oder keine Zuweisung
 *     throw SuspensionDeclined::lastAdministrator();      // das letzte wirksame Konto der Verwaltung, auch bei `unknown`
 *
 * Kein Fehler: Der Lauf und der Pflichtlauf nach dem Zurückspielen gelten als erledigt. Es entsteht kein Vermerk und kein Schritt 2, das
 * Konto bleibt offen, auch gegenüber einer anderen Organisation folgt kein Schritt 2. Ist Schritt 1 einmal angewendet, fragt der Lauf bei
 * unverändertem Status nicht nochmals. Für die Notbremse zählt eine Ablehnung nicht, weil sie nichts bewirkt. Jede Ablehnung steht im Sicherheitsprotokoll, Lauf und Systemprüfung nennen die Anzahl, bis das Konto geklärt ist.
 *
 * **Kennt Ident das Konto nicht mehr (`unknown`, #623)**, unterbliebe mit der Ablehnung eine verlangte Löschung. Darum gilt dort nur
 * {@see lastAdministrator()}, höchstens ein Konto je Organisation und nur, bis ein Ersatz eingesetzt ist; das Modul prüft das bei jedem
 * Aufruf neu. Jede andere Ablehnung gilt als Fehler, ebenso jede ohne eingerichtetes Sicherheitsprotokoll, weil sie sonst unbemerkt bliebe.
 * Nach einem Fehler folgt für das ganze Konto kein Schritt 2.
 *
 * Welche Konten das sind, hält das Modul in seiner Dokumentation fest. Jede andere Ausnahme gilt weiterhin als Fehler.
 *
 * @experimental
 */
final class SuspensionDeclined extends RuntimeException
{
    /** Ohne Text: Ausnahmen des Abgleichs nennen nie ein Konto. */
    public function __construct(public readonly bool $lastAdministrator = false)
    {
        parent::__construct('Das Modul sperrt dieses Konto absichtlich nicht.');
    }

    /** Das letzte wirksame Konto der Verwaltung dieser Organisation; ohne es käme niemand mehr hinein, um einen Ersatz einzusetzen. */
    public static function lastAdministrator(): self
    {
        return new self(true);
    }
}
