<?php

namespace EduKSX\Core\Retention;

use Carbon\CarbonImmutable;

/**
 * Art von Daten mit einer Aufbewahrungsfrist (#595). Frist, Auswahl und fachliche Sperren bestimmt das Modul, den Ablauf der Core
 * ({@see RetentionRun}): Er zählt, fragt die Sperren ab, löscht und hält den Nachweis fest. Jeder Datensatz gehört zu genau einer Art,
 * sonst nennt die Vorschau ihn doppelt.
 *
 * Mit {@see perOrganization()} laufen alle Methoden im Kontext einer Organisation: Modelle mit `BelongsToOrganization` und Row-Level
 * Security liefern nur deren Zeilen.
 *
 * @experimental
 */
abstract class RetentionCategory
{
    /** Fester Schlüssel, z. B. `enrolments`; steht im Nachweis. */
    abstract public function key(): string;

    /** Name für die Vorschau, z. B. «Austritte». */
    abstract public function label(): string;

    /** Frist in Worten, z. B. «5 Jahre nach dem Austritt». */
    abstract public function deadline(): string;

    /**
     * Ressource wie bei `ProcessingRestrictions::restrict()`; die eingeschränkte Bearbeitung (#523) hält die Löschung dann auf.
     * `null` nur, wenn diese Daten nie eingeschränkt werden können, z. B. technische Protokolle.
     */
    abstract public function resource(): ?string;

    /**
     * Datensätze, deren Frist bis `$asOf` abgelaufen ist, auch im Papierkorb. Liest nur.
     *
     * @return iterable<RetentionItem>
     */
    abstract public function due(CarbonImmutable $asOf): iterable;

    /**
     * Ist die Frist immer noch abgelaufen? Der Lauf fragt das in der Transaktion des Löschens, weil seit {@see due()} Minuten vergangen
     * sein können, z. B. nach einem Wiedereintritt. Die Zeile neu lesen und sperren (`lockForUpdate()`).
     */
    abstract public function stillDue(RetentionItem $item, CarbonImmutable $asOf): bool;

    /**
     * Den Datensatz mit allem, was dazugehört, endgültig löschen, auch Dateien und den Eintrag im Löschregister. Läuft in einer
     * Transaktion je Datensatz.
     *
     * @return bool false: schon weg, zählt nicht
     */
    abstract public function delete(RetentionItem $item): bool;

    /** Fachliche Sperre, z. B. ein offenes Rechtsmittel: Der Datensatz bleibt, der nächste Lauf fragt wieder. Liest nur. */
    public function held(RetentionItem $item): bool
    {
        return false;
    }

    /** false: gilt für die ganze Installation, ohne Organisation. */
    public function perOrganization(): bool
    {
        return true;
    }
}
