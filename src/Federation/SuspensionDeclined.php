<?php

namespace EduKSX\Core\Federation;

use RuntimeException;

/**
 * Das Modul sperrt dieses Konto absichtlich nicht, etwa das letzte Konto der Verwaltung (EduKSX-Architektur KONZEPT-BESTANDSABGLEICH BA20;
 * Core #496). Zu werfen in {@see AccountReconciliation::suspend()} oder {@see RestsAccounts::rest()}, **bevor** etwas geändert ist:
 *
 *     throw new SuspensionDeclined;
 *
 * Kein Fehler: Der Lauf und der Pflichtlauf nach dem Zurückspielen gelten als erledigt. Es entsteht kein Vermerk und kein Schritt 2, das
 * Konto bleibt offen, auch gegenüber einer anderen Organisation folgt kein Schritt 2. Ist Schritt 1 einmal angewendet, fragt der Lauf bei
 * unverändertem Status nicht nochmals. Für die Notbremse zählt eine Ablehnung nicht, weil sie nichts bewirkt. Jede Ablehnung steht im Sicherheitsprotokoll, Lauf und Systemprüfung nennen die Anzahl, bis das Konto geklärt ist.
 * Welche Konten das sind, hält das Modul in seiner Dokumentation fest. Jede andere Ausnahme gilt weiterhin als Fehler.
 *
 * @experimental
 */
final class SuspensionDeclined extends RuntimeException
{
    /** Ohne Text: Ausnahmen des Abgleichs nennen nie ein Konto. */
    public function __construct()
    {
        parent::__construct('Das Modul sperrt dieses Konto absichtlich nicht.');
    }
}
