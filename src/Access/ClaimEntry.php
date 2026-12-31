<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Ein Eintrag des Claims `eduksx_roles` (Schema `spec/v2/oidc-claims`, docs/KONZEPT-ROLLEN.md «Claim und Entzug»):
 * eine Modulrolle aus genau einer Zuweisung, mit kurzer Herkunft. Dieselbe Modulrolle über mehrere Zuweisungen ergibt
 * mehrere Einträge; sie bleiben getrennte Zugriffswege (R17, R27).
 *
 * Eine im Modul vergebene Rolle ({@see MODULE}, Architektur KONZEPT-ROLLEN §8m VM20; #509) hat keine Quellrolle. Bei den Rechten
 * gilt sie wie jeder andere Eintrag; Rechte der Rechteverwaltung gibt sie nie (VM4).
 *
 * Mit `$scopesByReference` (KONZEPT-IDENT IA14; #561) sind die Geltungsbereiche unvollständig: Die Zuweisung gilt nur für ein
 * einzelnes Kind oder eine Beziehung, und das Token nennt weder das eine noch das andere. Ein solcher Eintrag gibt kein
 * Recht, bis {@see AccessCheck} ihn über {@see AccessOrigin} aufgelöst hat.
 *
 * @experimental
 */
final readonly class ClaimEntry
{
    /** Herkunft: aus einer Funktionsrolle. */
    public const FUNCTION = 'function';

    /** Herkunft: im Modul vergeben, gespeichert in Ident. */
    public const MODULE = 'module';

    /**
     * @param  string  $role  Modulrolle aus dem Manifest
     * @param  array<string, string>  $scopes  Geltungsbereiche der Zuweisung (Typ → ID); alle gelten zugleich (R21)
     * @param  bool  $inherited  true: Die Modulrolle kommt über eine Elternrolle; nicht vererbbare Rechte entfallen (R27)
     * @param  string  $assignment  ID der Zuweisung
     * @param  string  $sourceRole  Funktionsrolle, aus deren Zuordnung die Modulrolle stammt; leer bei {@see MODULE}
     * @param  DateTimeImmutable|null  $validUntil  Ablauf in UTC, exklusiv; null = unbefristet
     * @param  bool  $delegated  true: Eintrag aus einer Delegation; nicht delegierbare Rechte entfallen (E38)
     * @param  string|null  $delegatedFrom  ID der Quellzuweisung der Delegation
     * @param  DateTimeImmutable|null  $validFrom  Tag, seit dem die Zuweisung ununterbrochen gilt (MX22), nur für {@see heldFor()}: nie speichern, protokollieren oder anzeigen
     * @param  string  $origin  {@see FUNCTION} oder {@see MODULE}
     * @param  bool  $scopesByReference  true: `$scopes` ist unvollständig (`pupil` oder `relation` fehlt): nie speichern, protokollieren oder anzeigen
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
        #[\SensitiveParameter] public ?DateTimeImmutable $validFrom = null,
        public string $origin = self::FUNCTION,
        #[\SensitiveParameter] public bool $scopesByReference = false,
    ) {}

    /**
     * Derselbe Eintrag mit den vollständigen Geltungsbereichen aus der Herkunft.
     *
     * @internal für {@see AccessOrigin::resolve()}
     *
     * @param  array<string, string>  $scopes
     */
    public function withScopes(#[\SensitiveParameter] array $scopes): self
    {
        return new self($this->role, $scopes, $this->inherited, $this->assignment, $this->sourceRole, $this->validUntil, $this->delegated, $this->delegatedFrom, $this->validFrom, $this->origin);
    }

    /** Gilt der Eintrag zum Zeitpunkt noch? Der Ablauf ist exklusiv und zählt unabhängig vom Token (R18). */
    public function validAt(DateTimeInterface $now): bool
    {
        return $this->validUntil === null || $now < $this->validUntil;
    }

    /** Gilt die Zuweisung seit mindestens so vielen vollen Tagen (1 bis 29; MX22)? Ohne bekannten Beginn: nein. */
    public function heldFor(int $days, ?DateTimeInterface $now = null): bool
    {
        return HeldFor::days($this->validFrom, $days, $now);
    }
}
