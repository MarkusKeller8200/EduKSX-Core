<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;

/**
 * Lokale Zuweisung als Wertobjekt (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang», Etappe 2b, #156): Eine Person
 * erhält eine Funktionsrolle, ein Servicekonto direkt Modulrollen – jeweils in genau einer Zielorganisation, mit
 * kombinierten Geltungsbereichen (je Typ ein Wert, R17) und einer Gültigkeit in UTC (Ende exklusiv).
 *
 *     new Assignment('person', 'konto-17', $organizationId, 'pedagogy.class_teacher', [], ['class' => 'class-3a'],
 *         new DateTimeImmutable('2026-08-17T00:00:00Z'), new DateTimeImmutable('2027-08-01T00:00:00Z'));
 *
 * Das Objekt prüft nichts: Ob die Zuweisung zulässig ist, sagt {@see AssignmentRules}. Es enthält nur technische
 * Referenzen, keine Namen. Zugänge ohne Konto (Gäste) sind keine Zuweisung, sondern ein eigener Baustein (Etappe 5).
 *
 * @experimental
 */
final readonly class Assignment
{
    public const PERSON = 'person';

    public const SERVICE = 'service';

    /**
     * @param  string  $actor  Art des Akteurs: `person` oder `service`
     * @param  string  $subject  Stabile Referenz des Kontos bzw. Servicekontos, nie eine Adresse
     * @param  string|null  $functionRole  Funktionsrolle (nur Personen)
     * @param  list<string>  $moduleRoles  Modulrollen des eigenen Moduls (nur Servicekonten)
     * @param  array<string, string>  $scopes  Geltungsbereiche, Typ → ID; alle gelten zugleich
     * @param  DateTimeImmutable|null  $validUntil  Ende, exklusiv; null = bis zur Überprüfung zum Schuljahreswechsel
     * @param  string|null  $basis  Grundlage: Verweis auf Vertrag, Auftrag oder Verfahren (E49); keine Namen und keine Gründe
     * @param  string|null  $substituteFor  Konto der vertretenen Person bei einer Stellvertretung (E30)
     * @param  string|null  $delegatedFrom  Quellzuweisung bei einer Delegation durch die Inhaberin bzw. den Inhaber
     * @param  DateTimeImmutable|null  $heldSince  Seit wann das Konto die Zuweisung wirklich hat: der Beginn, frühestens die Genehmigung oder das letzte Entsperren; nur bei gespeicherten Zuweisungen (MX22)
     */
    public function __construct(
        public string $actor,
        public string $subject,
        public string $organizationId,
        public ?string $functionRole,
        public array $moduleRoles,
        public array $scopes,
        public DateTimeImmutable $validFrom,
        public ?DateTimeImmutable $validUntil = null,
        public ?string $basis = null,
        public ?string $substituteFor = null,
        public ?string $delegatedFrom = null,
        public ?DateTimeImmutable $heldSince = null,
    ) {}

    /** Gilt die Zuweisung zu diesem Zeitpunkt (Beginn inklusiv, Ende exklusiv)? */
    public function validAt(DateTimeImmutable $now): bool
    {
        return $this->validFrom <= $now && ($this->validUntil === null || $now < $this->validUntil);
    }
}
