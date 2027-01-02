<?php

namespace EduKSX\Core\Trash;

use EduKSX\Core\Eloquent\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * Art von Einträgen im Papierkorb (#657). Das Modul bestimmt Recht, Bezeichnung und was beim endgültigen Löschen dazugehört; Frist, Liste
 * und Löschlauf kommen aus dem Core ({@see Trash}).
 *
 *     final class TrashedTerms extends TrashKind
 *     {
 *         public function key(): string { return 'terms'; }
 *         public function label(): string { return 'Begriffe'; }
 *         public function model(): string { return Term::class; }
 *         public function title(Model $entry): string { return $entry->name; }
 *         public function allowed(): bool { return Gate::allows('terms.trash'); }
 *         public function resource(): ?string { return null; }
 *     }
 *
 * @experimental
 */
abstract class TrashKind
{
    /** Fester Schlüssel, z. B. `terms`; im Löschlauf heisst die Art `trash_terms`. */
    abstract public function key(): string;

    /** Name in der Liste, z. B. «Begriffe». */
    abstract public function label(): string;

    /** @return class-string<Model> Modell mit {@see Trashable}; gehört es einer Organisation, auch mit {@see BelongsToOrganization} */
    abstract public function model(): string;

    /** Bezeichnung des Eintrags für die Liste. */
    abstract public function title(Model $entry): string;

    /** Darf die handelnde Person Einträge dieser Art im Papierkorb sehen? Ohne das Recht fehlt die Art ganz. Wiederherstellen verlangt zusätzlich `eduksx.trash.restore_ability` (E4-8). */
    abstract public function allowed(): bool;

    /**
     * Ressource wie bei `ProcessingRestrictions::restrict()`; die eingeschränkte Bearbeitung hält das endgültige Löschen dann auf.
     * `null` nur, wenn diese Daten nie eingeschränkt werden können.
     */
    abstract public function resource(): ?string;

    /** Zusätzlich zu {@see allowed()} je Eintrag, z. B. nur eigene Einträge. Gilt für Liste und Wiederherstellen. */
    public function allowedFor(Model $entry): bool
    {
        return true;
    }

    /** Fachliche Sperre: Der Eintrag bleibt auch nach der Frist. Liest nur. */
    public function held(Model $entry): bool
    {
        return false;
    }

    /**
     * Endgültig löschen, mit Unterdaten, Dateien und bei Personendaten dem Eintrag im Löschregister. Läuft in einer Transaktion.
     */
    public function purge(Model $entry): void
    {
        $entry->forceDelete();
    }
}
