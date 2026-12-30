<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;

/**
 * Was eine Person über die Rechteverwaltung vergeben will. Organisation und vergebende Person stehen nicht darin: Sie
 * kommen aus der Anmeldung ({@see AccessActor}, GV1).
 *
 * @experimental
 */
final readonly class AssignmentWish
{
    /**
     * @param  string  $account  Konto, das die Rolle erhält (stabile Referenz)
     * @param  string  $role  Schlüssel der Funktionsrolle
     * @param  string  $scopeType  Art des Geltungsbereichs aus {@see AssignmentDesk::scopeTypes()}
     * @param  string|null  $scopeValue  Wert dazu; bei `organization` ohne Bedeutung
     * @param  string|null  $basis  Grundlage, etwa eine Geschäftsnummer; keine Personendaten
     */
    public function __construct(
        public string $account,
        public string $role,
        public string $scopeType,
        public ?string $scopeValue,
        public DateTimeImmutable $from,
        public ?DateTimeImmutable $until = null,
        public ?string $basis = null,
    ) {}
}
