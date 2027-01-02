<?php

namespace EduKSX\Core\Access;

/**
 * Regeln der lokalen Vergabe (docs/KONZEPT-ROLLEN.md «Zuweisung und Zugang», «Rechte der Rechteverwaltung»,
 * «Funktionstrennung»; Etappe 2b, #156). Reine Prüfung ohne Datenbank; jede Methode liefert die Verstösse als Texte,
 * leer heisst zulässig. Im Zweifel ist eine Zuweisung unzulässig (R34).
 *
 *     AssignmentRules::problems($assignment);                              // Form, Rolle, Bereiche, Frist, Grundlage
 *     AssignmentRules::combinationProblems($assignment, $rollenDerPerson); // Funktionstrennung (E47)
 *     AssignmentRules::grantProblems($assignment, $vergibt, $genehmigt, $sensibel);   // Vier-Augen (E36, R32)
 *
 * Eigene Rollen der Schule folgen bei Enddatum und Funktionstrennung ihrer Elternkette (F125). Dafür brauchen
 * `problems()`, `expiryRequired()` und `combinationProblems()` die eigenen Rollen der Organisation mit ihrer Elternrolle
 * (`$parents`, wie {@see CustomRole::sources()}); ohne diese Angabe zählt nur der genannte Schlüssel.
 *
 * Nicht hier: ob die vergebende Person das Recht und die Befugnis hat (R26), ob die Rolle sensibel ist (aus der
 * wirksamen Zuordnung, E43) und der Schutz des letzten Organisations-Admins (E37) – das braucht den Bestand.
 *
 * @experimental
 */
final class AssignmentRules
{
    /** Grundrollen befristeter Einsätze: Enddatum Pflicht (R9). Dazu jede Rolle im Bereich `transition`. */
    public const EXPIRY_REQUIRED_ROLES = [
        'pedagogy.long_term_substitute', 'pedagogy.short_term_substitute', 'pedagogy.intern', 'pedagogy.civilian_service',
    ];

    /** Bereich, dessen Rollen immer ein Enddatum brauchen (Übertritt, R9). */
    public const EXPIRY_REQUIRED_AREA = 'transition';

    /** Kontrolle und Verwaltung liegen nie bei derselben Person (E47): Rollen, die neben `governance` ausgeschlossen sind. */
    public const NOT_WITH_GOVERNANCE = ['org_admin', 'ict.system_admin'];

    /** Diese Rolle gibt es nur zusätzlich zu einer Rolle der Schulverwaltung. */
    public const SUBJECT_ACCESS = 'governance.subject_access';

    private const ID_PATTERN = '/^[^@\s]{1,255}$/';

    private const MODULE_ROLE_PATTERN = '/^[a-z][a-z0-9_]*$/';

    /**
     * Ist die Zuweisung für sich zulässig: Akteur, Rolle, Organisation, Geltungsbereiche, Gültigkeit, Grundlage?
     *
     * @param  array<array-key, mixed>  $parents  eigene Rolle → Elternrolle ({@see CustomRoles::parents()})
     * @return list<string>
     */
    public static function problems(Assignment $assignment, array $parents = []): array
    {
        $problems = [];
        if (! self::isReference($assignment->subject)) {
            $problems[] = 'Das Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».';
        }
        if ($assignment->substituteFor !== null && ! self::isReference($assignment->substituteFor)) {
            $problems[] = 'Die vertretene Person braucht eine stabile Referenz ohne Leerzeichen und ohne «@» (E30).';
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $assignment->organizationId) !== 1
            || $assignment->organizationId === PlatformClaim::STATE_KEY) {
            $problems[] = 'Die Zielorganisation fehlt oder ist ungültig (R22).';
        }
        $problems = [...$problems, ...self::roleProblems($assignment), ...self::scopeProblems($assignment), ...SupplementaryRoles::formProblems($assignment)];

        if ($assignment->validUntil !== null && $assignment->validUntil <= $assignment->validFrom) {
            $problems[] = 'Das Ende liegt nicht nach dem Beginn.';
        }
        foreach ([$assignment->validFrom, $assignment->validUntil] as $time) {
            if ($time !== null && $time->getOffset() !== 0) {
                $problems[] = 'Beginn und Ende stehen in UTC.';
                break;
            }
        }
        if ($assignment->validUntil === null && self::expiryRequired($assignment, $parents)) {
            $problems[] = 'Diese Zuweisung braucht ein Enddatum (R9).';
        }
        if (self::basisRequired($assignment) && trim((string) $assignment->basis) === '') {
            $problems[] = 'Diese Zuweisung braucht eine Grundlage: Vertrag, Auftrag oder Verfahren (E49).';
        }
        if ($assignment->basis !== null && mb_strlen($assignment->basis) > 200) {
            $problems[] = 'Die Grundlage ist höchstens 200 Zeichen lang.';
        }
        if ($assignment->substituteFor !== null && $assignment->substituteFor === $assignment->subject) {
            $problems[] = 'Niemand vertritt sich selbst (E30).';
        }

        return $problems;
    }

    /**
     * Grund aus der gemeinsamen Liste (GV3) zu den Verstössen aus {@see problems()}: Was fehlt, steht nur dann im Grund,
     * wenn sonst alles stimmt.
     *
     * @internal
     *
     * @param  list<string>  $problems
     * @param  array<array-key, mixed>  $parents
     */
    public static function reason(Assignment $assignment, array $problems, array $parents = []): StepReason
    {
        $expiry = $assignment->validUntil === null && self::expiryRequired($assignment, $parents);
        $basis = self::basisRequired($assignment) && trim((string) $assignment->basis) === '';

        return match (true) {
            count($problems) > (int) $expiry + (int) $basis => StepReason::InvalidInput,
            $expiry => StepReason::ExpiryRequired,
            $basis => StepReason::BasisRequired,
            default => StepReason::InvalidInput,
        };
    }

    /** Stabile Referenz eines Kontos: kein Name, keine Adresse; eine UUID klein geschrieben, damit ein Konto nur eine Schreibweise hat. */
    private static function isReference(string $account): bool
    {
        return preg_match(self::ID_PATTERN, $account) === 1
            && (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $account) !== 1 || $account === strtolower($account));
    }

    /**
     * Verlangt die Zuweisung ein Enddatum (R9, E35)? Servicekonten, befristete Einsätze, Übertritt, Stellvertretung,
     * Delegation und Geltungsbereiche, die mit dem Schuljahr wechseln (Klasse, Gruppe, Kurs). Eine eigene Rolle unter
     * einer Grundrolle für befristete Einsätze verlangt es wie diese.
     *
     * @param  array<array-key, mixed>  $parents  eigene Rolle → Elternrolle ({@see CustomRoles::parents()})
     */
    public static function expiryRequired(Assignment $assignment, array $parents = []): bool
    {
        if ($assignment->actor !== Assignment::PERSON || $assignment->substituteFor !== null || $assignment->delegatedFrom !== null) {
            return true;
        }
        $role = (string) $assignment->functionRole;
        if (array_intersect(CustomRole::sources($role, $parents), self::EXPIRY_REQUIRED_ROLES) !== [] || self::areaOf($role) === self::EXPIRY_REQUIRED_AREA) {
            return true;
        }
        foreach (array_keys($assignment->scopes) as $type) {
            if ($type === 'transition_case' || (ScopeTypes::has($type) && ScopeTypes::perSchoolYear($type))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Vorbereitete Kombinationsverbote (R25, statische Funktionstrennung): Paare von Funktionsrollen, die dieselbe
     * Person nicht zugleich haben darf, aus `eduksx.access_combinations`. Ab Werk leer; später eine Einstellung je
     * Schule. Ein ungültiger Eintrag (auch ein unbekannter Rollenschlüssel) gilt als Verbot für alles: lieber abweisen
     * als ein Verbot übersehen.
     *
     * @param  list<string>  $roles  die neue Rolle mit ihrer Elternkette
     * @param  list<string>  $held  die übrigen Rollen des Kontos mit ihren Elternketten
     * @param  array<array-key, mixed>  $pairs  Liste von Paaren `[rolle, rolle]`
     * @return list<string>
     */
    public static function pairProblems(string $actor, array $roles, array $held, array $pairs): array
    {
        if ($actor !== Assignment::PERSON) {
            return [];
        }
        foreach ($pairs as $pair) {
            $first = is_array($pair) ? ($pair[0] ?? null) : null;
            $second = is_array($pair) ? ($pair[1] ?? null) : null;
            if (! is_array($pair) || count($pair) !== 2 || ! is_string($first) || ! is_string($second) || $first === $second
                || ! (RoleCatalog::has($first) || RoleCatalog::isCustomKey($first)) || ! (RoleCatalog::has($second) || RoleCatalog::isCustomKey($second))) {
                return ['Die Kombinationsverbote sind ungültig eingerichtet; bis zur Korrektur ist keine Vergabe möglich (R25).'];
            }
            foreach ([[$first, $second], [$second, $first]] as [$one, $two]) {
                if (in_array($one, $roles, true) && in_array($two, $held, true)) {
                    return ['Diese Rollen darf dieselbe Person nicht zugleich haben (R25).'];
                }
            }
        }

        return [];
    }

    /**
     * Funktionstrennung bei der Vergabe (R25, E47): Wer eine Rolle im Bereich `governance` hat, erhält weder
     * `org_admin` noch `ict.system_admin` und umgekehrt; `governance.subject_access` gibt es nur zusätzlich zu einer
     * Rolle der Schulverwaltung. Eine eigene Rolle zählt wie die Rollen ihrer Elternkette; unter
     * `governance.subject_access` bleibt sie zugleich eine Kontrollrolle, weil die Schule ihr weitere Rechte zuordnen kann.
     *
     * @param  list<string>  $held  Funktionsrollen, die das Konto in dieser Organisation sonst wirksam hat
     * @param  array<array-key, mixed>  $parents  eigene Rolle → Elternrolle ({@see CustomRoles::parents()})
     * @return list<string>
     */
    public static function combinationProblems(Assignment $assignment, array $held, array $parents = []): array
    {
        $role = $assignment->functionRole;
        if ($assignment->actor !== Assignment::PERSON || $role === null) {
            return [];
        }
        $problems = [];
        $governance = fn (string $key): bool => $key !== self::SUBJECT_ACCESS && self::areaOf($key) === 'governance';
        $managing = fn (string $key): bool => array_intersect(CustomRole::sources($key, $parents), self::NOT_WITH_GOVERNANCE) !== [];
        foreach ($held as $other) {
            if (($governance($role) && $managing($other)) || ($managing($role) && $governance($other))) {
                $problems[] = 'Kontrolle und Verwaltung liegen nie bei derselben Person (E47).';
                break;
            }
        }
        if (in_array(self::SUBJECT_ACCESS, CustomRole::sources($role, $parents), true) && array_filter($held, fn (string $other): bool => self::areaOf($other) === 'administration') === []) {
            $problems[] = 'Diese Rolle gibt es nur zusätzlich zu einer Rolle der Schulverwaltung.';
        }

        return $problems;
    }

    /**
     * Vier-Augen bei der Vergabe (R6, R32, E26, E36): Eine Zuweisung an die eigene Person und jede sensible Zuweisung
     * braucht eine zweite Person; genehmigen darf weder die vergebende noch die begünstigte Person, bei einer
     * Stellvertretung auch nicht die vertretene.
     *
     * @param  string  $grantor  Konto, das die Zuweisung erfasst
     * @param  string|null  $approver  Konto, das genehmigt; null = noch niemand
     * @param  bool  $sensitive  Sensible Zuweisung (E43), aus der wirksamen Zuordnung der Rolle
     * @return list<string>
     */
    public static function grantProblems(Assignment $assignment, string $grantor, ?string $approver, bool $sensitive): array
    {
        $own = $grantor === $assignment->subject;
        if ($approver === null) {
            return match (true) {
                $own => ['Niemand gibt sich selbst eine Rolle ohne eine zweite Person (E36).'],
                $sensitive => ['Eine sensible Zuweisung braucht die Genehmigung einer zweiten Person (E43).'],
                default => [],
            };
        }
        if ($approver === $grantor || $approver === $assignment->subject || $approver === $assignment->substituteFor) {
            return ['Genehmigen darf nur eine unabhängige zweite Person, nie die antragstellende, begünstigte oder vertretene (R32, E26).'];
        }

        return [];
    }

    /**
     * Ist die Zuweisung nach der Zuordnung dieses Moduls sensibel (E37, E43)? Ja, wenn die Funktionsrolle über ihre
     * Modulrollen ein Recht mit `sensitive` oder `approval` oder ein Recht `*.restrict_processing` gibt oder nach der
     * Vorlage das Recht `access.audit.hold` hat (HI4, EA1); eine Zusatzrolle immer (E133). Was andere Module zuordnen, weiss nur die
     * vergebende Stelle.
     *
     * @param  array<array-key, mixed>  $manifest  Berechtigungsmanifest des Moduls (`eduksx.access`, Schema 2)
     */
    public static function sensitive(Assignment $assignment, array $manifest): bool
    {
        if (SupplementaryRoles::is($assignment->functionRole)) {
            return true;   // immer mit zweiter Person, was auch immer das Manifest sagt (E133)
        }
        // Halt und eingeschränkte Bearbeitung: immer mit zweiter Person (HI4, EA1; wie Ident)
        if ($assignment->functionRole !== null && AccessAdministration::grants($assignment->functionRole, AccessAdministration::AUDIT_HOLD)) {
            return true;
        }
        foreach (self::abilities($assignment, $manifest) as $name => $ability) {
            if (($ability['sensitive'] ?? false) === true || ($ability['approval'] ?? false) === true
                || AccessManifest::restrictsProcessing($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gibt die Zuweisung in diesem Modul ein privilegiertes, besonders schützenswertes oder erweitertes Recht (MX9)?
     *
     * @param  array<array-key, mixed>  $manifest  Berechtigungsmanifest des Moduls (`eduksx.access`, Schema 2)
     */
    public static function privileged(Assignment $assignment, array $manifest): bool
    {
        foreach (self::abilities($assignment, $manifest) as $ability) {
            if (($ability['protection'] ?? 'system') !== 'normal' || ($ability['elevated'] ?? false) === true) {
                return true;
            }
        }

        return self::sensitive($assignment, $manifest);
    }

    /**
     * Gibt die Funktionsrolle in diesem Modul mindestens ein delegierbares Recht (R36)? Ohne ein solches Recht hätte
     * eine Delegation keine Wirkung.
     *
     * @param  array<array-key, mixed>  $manifest  Berechtigungsmanifest des Moduls (`eduksx.access`, Schema 2)
     */
    public static function delegable(Assignment $assignment, array $manifest): bool
    {
        foreach (self::abilities($assignment, $manifest) as $ability) {
            if (($ability['delegable'] ?? false) === true && ($ability['sensitive'] ?? false) !== true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rechte, die die Zuweisung in diesem Modul gibt: alle der eigenen Modulrollen, von den Modulrollen der
     * Elternrollen nur die vererbbaren (R27).
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $manifest
     * @return array<string, array<array-key, mixed>> Name → Definition
     */
    public static function abilities(Assignment $assignment, array $manifest): array
    {
        $defined = is_array($manifest['abilities'] ?? null) ? $manifest['abilities'] : [];
        $roles = is_array($manifest['roles'] ?? null) ? $manifest['roles'] : [];
        $mapping = is_array($manifest['function_roles'] ?? null) ? $manifest['function_roles'] : [];
        $role = $assignment->functionRole;
        $sources = $role === null ? [] : CustomRole::sources($role, CustomRole::of($manifest), CustomRole::cut($manifest));
        /** @var array<string, bool> $paths Modulrolle → nur geerbt? Der direkte Weg gewinnt. */
        $paths = array_fill_keys($assignment->moduleRoles, false);
        foreach ($sources as $source) {
            foreach (is_array($mapping[$source] ?? null) ? $mapping[$source] : [] as $moduleRole) {
                if (is_string($moduleRole)) {
                    $paths[$moduleRole] = ($paths[$moduleRole] ?? true) && $source !== $role;
                }
            }
        }
        $abilities = [];
        foreach ($paths as $moduleRole => $inherited) {
            foreach (is_array($roles[$moduleRole] ?? null) ? $roles[$moduleRole] : [] as $key) {
                $ability = is_string($key) ? ($defined[$key] ?? null) : null;
                if (is_string($key) && is_array($ability) && (! $inherited || ($ability['inheritable'] ?? false) === true)) {
                    $abilities[$key] = $ability;
                }
            }
        }

        return $abilities;
    }

    /** Braucht die Zuweisung das Pflichtfeld Grundlage (E49)? Servicekonten immer. */
    public static function basisRequired(Assignment $assignment): bool
    {
        if ($assignment->actor !== Assignment::PERSON) {
            return true;
        }
        $role = (string) $assignment->functionRole;

        return RoleCatalog::keyProblems($role) === [] && RoleCatalog::basisRequired($role);
    }

    /** @return list<string> */
    private static function roleProblems(Assignment $assignment): array
    {
        if ($assignment->actor === Assignment::PERSON) {
            if ($assignment->functionRole === null || $assignment->moduleRoles !== []) {
                return ['Eine Person erhält genau eine Funktionsrolle und keine Modulrollen direkt (R1).'];
            }

            return RoleCatalog::keyProblems($assignment->functionRole);
        }
        if ($assignment->actor !== Assignment::SERVICE) {
            return ['Zuweisungen gibt es nur für Personen und Servicekonten.'];
        }
        if ($assignment->functionRole !== null || $assignment->moduleRoles === []) {
            return ['Ein Servicekonto erhält Modulrollen direkt und keine Funktionsrolle.'];
        }
        foreach ($assignment->moduleRoles as $role) {
            if (preg_match(self::MODULE_ROLE_PATTERN, $role) !== 1) {
                return ['Modulrollen in Kleinbuchstaben, Wörter mit «_».'];
            }
        }
        if ($assignment->substituteFor !== null || $assignment->delegatedFrom !== null) {
            return ['Ein Servicekonto ist keine Stellvertretung und erhält nichts delegiert.'];
        }

        return [];
    }

    /** @return list<string> */
    private static function scopeProblems(Assignment $assignment): array
    {
        if ($assignment->scopes === []) {
            return ['Eine Zuweisung braucht mindestens einen Geltungsbereich; organisationsweit steht ausdrücklich als «organization» (R17).'];
        }
        foreach ($assignment->scopes as $type => $id) {
            if (! ScopeTypes::has((string) $type)) {
                return ['Unbekannter Typ eines Geltungsbereichs (R34).'];
            }
            if ($id === '' || strlen($id) > 100 || trim($id) !== $id) {
                return ["Der Geltungsbereich «{$type}» braucht eine stabile ID."];
            }
        }
        $organization = $assignment->scopes['organization'] ?? null;
        if ($organization !== null && strtolower($organization) !== strtolower($assignment->organizationId)) {
            return ['Der Geltungsbereich «organization» nennt eine andere Organisation als die Zielorganisation (R22).'];
        }

        return [];
    }

    /** Bereich einer Grundrolle oder einer eigenen Rolle (`org.<bereich>.<rolle>`); null, wenn unbekannt. */
    public static function areaOf(string $role): ?string
    {
        if (RoleCatalog::isCustomKey($role)) {
            return explode('.', $role)[1] ?? null;
        }

        return RoleCatalog::has($role) ? RoleCatalog::area($role) : null;
    }
}
