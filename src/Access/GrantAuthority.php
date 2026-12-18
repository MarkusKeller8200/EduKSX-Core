<?php

namespace EduKSX\Core\Access;

/**
 * Vergabebefugnis (docs/KONZEPT-ROLLEN.md «Rechte der Rechteverwaltung», R26, R36, E26, E36; Etappe 2b, #156): Darf
 * ein Konto mit seinen wirksamen Zuweisungen diesen Schritt an dieser Zuweisung tun? Reine Prüfung ohne Datenbank;
 * leer heisst zulässig, im Zweifel unzulässig (R34).
 *
 *     GrantAuthority::problems(AccessAdministration::ASSIGNMENTS_CREATE, $wirksameZuweisungen, $ziel, $modul);
 *
 * Es braucht eine wirksame Zuweisung, deren Funktionsrolle das Recht hat ({@see AccessAdministration}) und die das
 * Ziel abdeckt: dieselbe Organisation, und jeder Geltungsbereich der eigenen Zuweisung steht gleich im Ziel. Eine
 * organisationsweite Zuweisung deckt alles in der Organisation ab, eine auf ein Modul nur das eigene Modul. Ob ein
 * Geltungsbereich in einem anderen liegt (Klasse im Standort), weiss der Core ohne Stammdaten nicht: Das Ziel muss den
 * Bereich der Vergabestelle selbst nennen.
 *
 * Servicekonten (E36): erfassen darf nur die Systemadministration, genehmigen nur die ADV.
 *
 * Zuweisungen aus einer Delegation zählen nie: Rechte der Rechteverwaltung lassen sich nicht delegieren (R36).
 * Das Recht allein gibt keine Fachrechte, und die Vergabestelle muss das vergebene Recht nicht selbst haben (R6).
 *
 * @experimental
 */
final class GrantAuthority
{
    /**
     * @param  string  $right  Recht der Rechteverwaltung für den Schritt, z. B. `access.assignments.create`
     * @param  iterable<Assignment>  $held  Wirksame Zuweisungen des handelnden Kontos in der Zielorganisation
     * @param  Assignment  $target  Zuweisung, an der der Schritt geschieht
     * @param  string  $module  Schlüssel des eigenen Moduls
     * @return list<string>
     */
    public static function problems(string $right, iterable $held, Assignment $target, string $module): array
    {
        $service = $target->actor !== Assignment::PERSON;
        foreach ($held as $own) {
            // eine Delegation gibt nie Rechte der Rechteverwaltung weiter (R36)
            if ($own->actor !== Assignment::PERSON || $own->functionRole === null || $own->delegatedFrom !== null || ! self::covers($own, $target, $module)) {
                continue;
            }
            $allowed = match (true) {
                $service && $right === AccessAdministration::ASSIGNMENTS_CREATE => $own->functionRole === AccessAdministration::SERVICE_ACCOUNT_MANAGER,
                $service && $right === AccessAdministration::APPROVALS_APPROVE => $own->functionRole === AccessAdministration::SERVICE_ACCOUNT_APPROVER,
                default => AccessAdministration::grants($own->functionRole, $right),
            };
            if ($allowed) {
                return [];
            }
        }

        return ['Für diesen Schritt fehlt das Recht oder die Befugnis für diese Organisation und diesen Geltungsbereich (R26).'];
    }

    /** Deckt die eigene Zuweisung das Ziel ab: gleiche Organisation, eigene Geltungsbereiche stehen gleich im Ziel? */
    public static function covers(Assignment $own, Assignment $target, string $module): bool
    {
        if (strtolower($own->organizationId) !== strtolower($target->organizationId) || $own->scopes === []) {
            return false;
        }
        foreach ($own->scopes as $type => $id) {
            $fits = match ($type) {
                'organization' => strtolower($id) === strtolower($target->organizationId),
                'module' => $module !== '' && $id === $module,
                default => ($target->scopes[$type] ?? null) === $id,
            };
            if (! $fits) {
                return false;
            }
        }

        return true;
    }
}
