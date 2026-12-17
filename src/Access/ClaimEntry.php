<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Ein Eintrag des Claims `eduksx_roles` (Schema `spec/v2/oidc-claims`, docs/KONZEPT-ROLLEN.md «Claim und Entzug»):
 * eine Modulrolle aus genau einer Zuweisung, mit kurzer Herkunft. Dieselbe Modulrolle über mehrere Zuweisungen ergibt
 * mehrere Einträge; sie bleiben getrennte Zugriffswege (R17, R27).
 *
 * @experimental
 */
final readonly class ClaimEntry
{
    /**
     * @param  string  $role  Modulrolle aus dem Manifest
     * @param  array<string, string>  $scopes  Geltungsbereiche der Zuweisung (Typ → ID); alle gelten zugleich (R21)
     * @param  bool  $inherited  true: Die Modulrolle kommt über eine Elternrolle; nicht vererbbare Rechte entfallen (R27)
     * @param  string  $assignment  ID der Zuweisung
     * @param  string  $sourceRole  Funktionsrolle, aus deren Zuordnung die Modulrolle stammt
     * @param  DateTimeImmutable|null  $validUntil  Ablauf in UTC, exklusiv; null = unbefristet
     * @param  bool  $delegated  true: Eintrag aus einer Delegation; nicht delegierbare Rechte entfallen (E38)
     * @param  string|null  $delegatedFrom  ID der Quellzuweisung der Delegation
     */
    public function __construct(
        public string $role,
        public array $scopes,
        public bool $inherited,
        public string $assignment,
        public string $sourceRole,
        public ?DateTimeImmutable $validUntil = null,
        public bool $delegated = false,
        public ?string $delegatedFrom = null,
    ) {}

    /** Gilt der Eintrag zum Zeitpunkt noch? Der Ablauf ist exklusiv und zählt unabhängig vom Token (R18). */
    public function validAt(DateTimeInterface $now): bool
    {
        return $this->validUntil === null || $now < $this->validUntil;
    }
}
