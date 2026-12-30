<?php

namespace EduKSX\Core\Access;

/**
 * Eine Zuweisung, die in diesem Durchgang der jährlichen Überprüfung noch zu bestätigen ist, wie {@see ReviewDesk} sie
 * liefert. Für Geltungsbereiche und Namen gilt dasselbe wie bei {@see AssignmentEntry}.
 *
 * @experimental
 */
final readonly class ReviewEntry
{
    /**
     * @param  string  $id  ID des Eintrags in der Umsetzung (UUID)
     * @param  string  $version  Stand des Eintrags; die Bestätigung gibt ihn zurück (GV7)
     * @param  string  $account  Stabile Referenz des Kontos
     * @param  string|null  $role  Schlüssel der Funktionsrolle
     * @param  array<string, string>  $scopes  Typ → Wert oder {@see AssignmentEntry::NOT_SHOWN}
     * @param  bool  $locked  Zurzeit gesperrt; die Bestätigung hebt die Sperre nicht auf
     * @param  bool  $confirmable  Kann diese Person den Eintrag bestätigen (GV2)? Den eigenen nie
     * @param  string|null  $name  Name der Person, freiwillig (GV4) und nur zum Anzeigen
     */
    public function __construct(
        public string $id,
        public string $version,
        public string $account,
        public ?string $role,
        public array $scopes,
        public bool $locked,
        public bool $confirmable,
        public ?string $name = null,
    ) {}
}
