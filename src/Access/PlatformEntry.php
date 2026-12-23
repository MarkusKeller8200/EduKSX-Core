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
     * @param  DateTimeImmutable|null  $validFrom  Tag, seit dem die Zuweisung ununterbrochen gilt (MX22), nur für {@see heldFor()}: nie speichern, protokollieren oder anzeigen
     */
    public function __construct(
        public string $role,
        public string $assignment,
        public DateTimeImmutable $validUntil,
        #[\SensitiveParameter] public ?DateTimeImmutable $validFrom = null,
    ) {}

    /** Gilt der Eintrag zum Zeitpunkt noch? Der Ablauf ist exklusiv und zählt unabhängig vom Token (R18). */
    public function validAt(DateTimeInterface $now): bool
    {
        return $now < $this->validUntil;
    }

    /** Gilt die Zuweisung seit mindestens so vielen vollen Tagen (1 bis 29; MX22)? Ohne bekannten Beginn: nein. */
    public function heldFor(int $days, ?DateTimeInterface $now = null): bool
    {
        return HeldFor::days($this->validFrom, $days, $now);
    }
}
