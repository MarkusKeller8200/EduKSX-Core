<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Ein Eintrag des Claims `eduksx_platform` (Schema `spec/v2/oidc-claims`, docs/KONZEPT-ROLLEN.md E61): eine Modulrolle
 * im Plattformkontext aus genau einer Zuweisung des Plattformbetriebs. Keine Organisation, keine Geltungsbereiche,
 * immer befristet (E41).
 *
 * @experimental
 */
final readonly class PlatformEntry
{
    /**
     * @param  string  $role  Modulrolle aus dem Manifest
     * @param  string  $assignment  ID der Zuweisung
     * @param  DateTimeImmutable  $validUntil  Ablauf in UTC, exklusiv
     */
    public function __construct(
        public string $role,
        public string $assignment,
        public DateTimeImmutable $validUntil,
    ) {}

    /** Gilt der Eintrag zum Zeitpunkt noch? Der Ablauf ist exklusiv und zählt unabhängig vom Token (R18). */
    public function validAt(DateTimeInterface $now): bool
    {
        return $now < $this->validUntil;
    }
}
