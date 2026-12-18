<?php

namespace EduKSX\Core\Access;

/**
 * Ein Objekt, das seine Geltungsbereiche selbst nennt («Quelle der Geltungsbereiche», docs/KONZEPT-ROLLEN.md
 * «Einheitliche serverseitige Prüfung», #148). Modelle eines Moduls setzen das um, damit `Gate::allows('pupils.read',
 * $pupil)` und Policies ohne weitere Angaben prüfen können ({@see AccessGates}).
 *
 * @experimental
 */
interface AccessScoped
{
    /**
     * Alle Geltungsbereiche, in denen das Objekt liegt: Typ → IDs, auch die umschliessenden (E34). Die Organisation
     * muss nicht genannt werden. Fehlt ein Typ, den eine Zuweisung verlangt, wird verweigert (R34).
     *
     * @return array<string, list<string>>
     */
    public function accessScopes(): array;
}
