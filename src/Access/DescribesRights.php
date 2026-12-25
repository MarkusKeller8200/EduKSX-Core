<?php

namespace EduKSX\Core\Access;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Texte des Moduls für die Rechteübersicht der Person ({@see RightsOverview}, #506; Architektur KONZEPT-ROLLEN §8l). Das
 * Manifest nennt Rollen nur mit ihrem Schlüssel; Bezeichnung und Beschreibung in der Sprache der Person liefert das Modul.
 * Welche Rollen und Rechte erscheinen, bestimmt allein der Core.
 *
 * @experimental
 */
interface DescribesRights
{
    /**
     * Bezeichnung und Kurzbeschreibung einer Modulrolle; null, wenn das Modul keine Texte hat. Dann steht bei einer eigenen Rolle
     * ein allgemeiner Text, eine fremde erscheint nicht.
     *
     * @return array{name: string, description: string|null}|null
     */
    public function describeRole(string $role): ?array;

    /** Bezeichnung eines Rechts; null = Bezeichnung (`label`) aus dem Manifest. */
    public function describeAbility(string $ability): ?string;

    /**
     * Grundrechte des Kontos (GK7) als fertige Texte, ohne Rechte aus einer Rolle.
     *
     * @return list<string>
     */
    public function basicRights(Authenticatable $account): array;

    /**
     * Name der Schule, wie ihn das Modul führt; null, wenn es sie nicht führt. Dann nennt die Übersicht keine Schule. In einer
     * Sitzung über Ident ist die Kennung jene von Ident ({@see IdentClaims::sessionOrganization()}); führt das Modul eigene
     * Kennungen, ordnet es sie hier und bei {@see assigningContact()} zu.
     */
    public function organizationName(string $organizationId): ?string;

    /**
     * Kontaktangabe der vergebenden Stelle (RU6) aus den Einstellungen der Organisation: `email` mit einer Funktionsadresse oder
     * `url` mit `https`. Nie eine persönliche Adresse; das bestätigt die Schule beim Eintragen. Ändern verlangt im Modul das Recht
     * der Rechteverwaltung und steht im Sicherheitsprotokoll.
     *
     * @return array{type: string, value: string}|null
     */
    public function assigningContact(string $organizationId): ?array;
}
