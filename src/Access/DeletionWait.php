<?php

namespace EduKSX\Core\Access;

/**
 * Antwort auf die Frage, ob die Löschung eines Datensatzes wartet ({@see RestrictedDeletions::check()}; DB-Standard B13 EB6, #523).
 *
 * @experimental
 */
final readonly class DeletionWait
{
    /** Die Bearbeitung ist eingeschränkt. */
    public const RESTRICTED = 'restricted';

    /** Die einmalige Nachfrist nach dem Aufheben läuft. */
    public const GRACE = 'grace';

    /**
     * @param  bool  $waits  true: nicht löschen
     * @param  string|null  $reason  {@see RESTRICTED}, {@see GRACE} oder null
     * @param  string|null  $deleteOn  frühester Tag der Löschung (JJJJ-MM-TT) während der Nachfrist; bei einer Einschränkung unbekannt
     */
    public function __construct(public bool $waits, public ?string $reason = null, public ?string $deleteOn = null) {}
}
