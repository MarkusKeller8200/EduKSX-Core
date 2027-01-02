<?php

namespace EduKSX\Core\Access;

/**
 * Anpassbare Zuordnung Funktionsrolle → Modulrollen als reine Regeln (docs/KONZEPT-ROLLEN.md «Anpassung durch die
 * Schule», «Zustände der Zuordnung»; R2, R15, R31, R40; Etappe 2c, #157). Speichern, Freigeben und Veröffentlichen
 * folgen in den nächsten Teilen.
 *
 * Die Anpassung einer Organisation nennt nur, was von der Vorlage des Moduls abweicht:
 *
 *     $anpassung = [
 *         'pedagogy.teacher' => ['reader', 'editor'],   // Individuell: genau diese Modulrollen
 *         'pedagogy.intern' => [],                      // Keine Zuordnung: ausdrücklich keine direkten Modulrollen
 *     ];                                                // jede andere Rolle: Standard, es gilt die Vorlage
 *
 *     RoleMapping::problems($manifest, $anpassung);                 // [] oder Gründe der Ablehnung
 *     RoleMapping::effective($manifest, $anpassung);                // Funktionsrolle → Modulrollen, die gelten
 *     RoleMapping::impact($manifest, $bisher, $neu);                // wer Rechte gewinnt oder verliert (R31)
 *
 * Regeln:
 *
 * - Die Vorlage bleibt unverändert; ohne Eintrag gilt sie (Standard). Eine leere Liste aktiviert sie nicht wieder.
 * - Geerbte Rechte bleiben in allen drei Zuständen: Eine Rolle erhält von den Modulrollen ihrer Elternkette die
 *   vererbbaren Rechte (R2). Wegnehmen lässt sich nur die direkte Zuordnung.
 * - Angepasst werden nur zuweisbare Rollen des Katalogs und nur mit Modulrollen des Manifests. Eine Modulrolle mit
 *   einem Recht der Schutzklasse `system` vergibt die Schule nie neu.
 * - Gewinnt eine Rolle ein privilegiertes oder besonders schützenswertes Recht oder eines, das eine Freigabe
 *   verlangt, bestätigt eine zweite Person (R15).
 *
 * Eigene Rollen der Schule (`org.…`) nennt das Manifest der Organisation unter `custom_roles` ({@see CustomRole}).
 *
 * @experimental
 */
final class RoleMapping
{
    public const STANDARD = 'standard';

    public const INDIVIDUAL = 'individual';

    public const NONE = 'none';

    /**
     * Zustand der Zuordnung einer Funktionsrolle.
     *
     * @param  array<array-key, mixed>  $custom  Anpassung der Organisation
     */
    public static function state(array $custom, string $role): string
    {
        if (! array_key_exists($role, $custom)) {
            return self::STANDARD;
        }

        return $custom[$role] === [] ? self::NONE : self::INDIVIDUAL;
    }

    /**
     * Ist die Anpassung für sich zulässig?
     *
     * @param  array<array-key, mixed>  $manifest  Berechtigungsmanifest des Moduls (`eduksx.access`, Schema 2)
     * @param  array<array-key, mixed>  $custom  Anpassung der Organisation
     * @return list<string>
     */
    public static function problems(array $manifest, array $custom): array
    {
        $roles = self::table($manifest, 'roles');
        $template = self::table($manifest, 'function_roles');
        $own = CustomRole::of($manifest);
        $supplementary = SupplementaryRoles::moduleRoles($manifest);
        $problems = [];
        foreach ($custom as $role => $moduleRoles) {
            if (! is_string($role) || ! (RoleCatalog::has($role) ? RoleCatalog::isAssignable($role) : array_key_exists($role, $own))) {
                $problems[] = "«{$role}» ist weder eine zuweisbare Rolle des Katalogs noch eine eigene Rolle der Organisation (R34).";

                continue;
            }
            if (! is_array($moduleRoles) || ! array_is_list($moduleRoles)) {
                $problems[] = "Rolle «{$role}»: Die Zuordnung ist eine Liste von Modulrollen.";

                continue;
            }
            $seen = [];
            foreach ($moduleRoles as $moduleRole) {
                if (! is_string($moduleRole) || ! array_key_exists($moduleRole, $roles)) {
                    $problems[] = "Rolle «{$role}»: Diese Modulrolle kennt das Manifest nicht (R34).";

                    continue;
                }
                if (isset($seen[$moduleRole])) {
                    $problems[] = "Rolle «{$role}»: Die Modulrolle «{$moduleRole}» steht mehrfach.";

                    continue;
                }
                $seen[$moduleRole] = true;
                if (! in_array($moduleRole, self::strings($template[$role] ?? null), true) && self::hasSystemAbility($manifest, $moduleRole)) {
                    $problems[] = "Rolle «{$role}»: Die Modulrolle «{$moduleRole}» enthält ein Recht der Schutzklasse «system»; die Schule vergibt sie nicht.";
                }
                if (! SupplementaryRoles::is($role) && in_array($moduleRole, $supplementary, true)) {
                    $problems[] = "Rolle «{$role}»: Die Modulrolle «{$moduleRole}» gehört nur einer Zusatzrolle (E133).";
                }
                $reason = AccessRole::mappingProblem($manifest, $role, $moduleRole);
                if ($reason !== null) {
                    $problems[] = "Rolle «{$role}»: Die Modulrolle «{$moduleRole}» {$reason}.";
                }
                if (self::isRestrictor($manifest, $role, $moduleRole)) {
                    $problems[] = "Rolle «{$role}»: Die Modulrolle «{$moduleRole}» enthält das Recht für die eingeschränkte Bearbeitung; «{$role}» erhält es nie (E84 f, E47).";
                }
            }
        }

        return $problems;
    }

    /**
     * Funktionsrollen der Anpassung, die das Recht für die eingeschränkte Bearbeitung erhalten, obwohl sie es nie
     * dürfen: `org_admin`, `ict.system_admin` und eigene Rollen darunter (E84 f, E47, F126).
     *
     * @param  array<array-key, mixed>  $manifest  mit den eigenen Rollen ({@see CustomRole::MANIFEST_KEY})
     * @param  array<array-key, mixed>  $custom  Anpassung der Organisation
     * @return list<string>
     */
    public static function restrictors(array $manifest, array $custom): array
    {
        $found = [];
        foreach ($custom as $role => $moduleRoles) {
            foreach (self::strings($moduleRoles) as $moduleRole) {
                if (self::isRestrictor($manifest, (string) $role, $moduleRole)) {
                    $found[] = (string) $role;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * Gäbe diese Zuordnung das Recht für die eingeschränkte Bearbeitung einer Rolle, die es nie erhält?
     *
     * @param  array<array-key, mixed>  $manifest
     */
    private static function isRestrictor(array $manifest, string $role, string $moduleRole): bool
    {
        return array_intersect(CustomRole::sources($role, CustomRole::of($manifest)), AssignmentRules::NOT_WITH_GOVERNANCE) !== []
            && AccessManifest::grantsRestriction(self::table($manifest, 'roles'), $moduleRole);
    }

    /**
     * Zuordnung, die gilt: die Vorlage des Moduls, überschrieben durch die Anpassung der Organisation.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  array<array-key, mixed>  $custom
     * @return array<string, list<string>> Funktionsrolle → Modulrollen
     */
    public static function effective(array $manifest, array $custom): array
    {
        $mapping = [];
        foreach (self::table($manifest, 'function_roles') as $role => $moduleRoles) {
            $mapping[(string) $role] = self::strings($moduleRoles);
        }
        foreach ($custom as $role => $moduleRoles) {
            $mapping[(string) $role] = self::strings($moduleRoles);
        }
        ksort($mapping);

        return $mapping;
    }

    /**
     * Rechte, die eine Funktionsrolle mit dieser Zuordnung im Modul hat: alle ihrer eigenen Modulrollen, von den
     * Modulrollen der Elternrollen nur die vererbbaren (R2, R27).
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  array<array-key, mixed>  $mapping  Zuordnung, die gilt ({@see effective()})
     * @return list<string> Schlüssel der Rechte, sortiert
     */
    public static function abilities(array $manifest, array $mapping, string $role): array
    {
        $defined = self::table($manifest, 'abilities');
        $roles = self::table($manifest, 'roles');
        $abilities = [];
        foreach (CustomRole::sources($role, CustomRole::of($manifest), CustomRole::cut($manifest)) as $source) {
            foreach (self::strings($mapping[$source] ?? null) as $moduleRole) {
                foreach (self::strings($roles[$moduleRole] ?? null) as $key) {
                    $ability = $defined[$key] ?? null;
                    if (is_array($ability) && ($source === $role || ($ability['inheritable'] ?? false) === true)) {
                        $abilities[$key] = true;
                    }
                }
            }
        }
        $keys = array_map(strval(...), array_keys($abilities));
        sort($keys);

        return $keys;
    }

    /**
     * Wirkungsanalyse (R31): Welche Funktionsrollen gewinnen oder verlieren Rechte, wenn die Anpassung wechselt?
     * Berücksichtigt die Vererbung an die Rollen darunter. `approval` sagt, ob eine zweite Person bestätigen muss
     * (R15): sobald eine Rolle ein privilegiertes oder besonders schützenswertes Recht gewinnt oder eines, das eine
     * Freigabe verlangt.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  array<array-key, mixed>  $before  bisherige Anpassung
     * @param  array<array-key, mixed>  $after  neue Anpassung
     * @return array{roles: array<string, array{gained: list<string>, lost: list<string>}>, widening: bool, approval: bool}
     */
    public static function impact(array $manifest, array $before, array $after): array
    {
        $defined = self::table($manifest, 'abilities');
        $old = self::effective($manifest, $before);
        $new = self::effective($manifest, $after);
        $result = ['roles' => [], 'widening' => false, 'approval' => false];
        foreach ([...RoleCatalog::assignable(), ...array_keys(CustomRole::of($manifest))] as $role) {
            $had = self::abilities($manifest, $old, $role);
            $has = self::abilities($manifest, $new, $role);
            $gained = array_values(array_diff($has, $had));
            $lost = array_values(array_diff($had, $has));
            if ($gained === [] && $lost === []) {
                continue;
            }
            $result['roles'][$role] = ['gained' => $gained, 'lost' => $lost];
            foreach ($gained as $key) {
                $result['widening'] = true;
                $ability = is_array($defined[$key] ?? null) ? $defined[$key] : [];
                if (($ability['protection'] ?? 'system') !== 'normal' || ($ability['sensitive'] ?? true) !== false || ($ability['approval'] ?? true) !== false) {
                    $result['approval'] = true;
                }
            }
        }

        return $result;
    }

    /**
     * Fingerabdruck der Anpassung, unabhängig von der Reihenfolge: Eine Freigabe gilt genau für diesen Inhalt (R40).
     *
     * @param  array<array-key, mixed>  $custom
     */
    public static function fingerprint(array $custom): string
    {
        $canonical = [];
        foreach ($custom as $role => $moduleRoles) {
            $list = self::strings($moduleRoles);
            sort($list);
            $canonical[(string) $role] = $list;
        }
        ksort($canonical);

        return hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  array<array-key, mixed>  $manifest
     */
    private static function hasSystemAbility(array $manifest, string $moduleRole): bool
    {
        $defined = self::table($manifest, 'abilities');
        foreach (self::strings(self::table($manifest, 'roles')[$moduleRole] ?? null) as $key) {
            $ability = $defined[$key] ?? null;
            if (! is_array($ability) || ($ability['protection'] ?? 'system') === 'system') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $manifest
     * @return array<array-key, mixed>
     */
    private static function table(array $manifest, string $key): array
    {
        return is_array($manifest[$key] ?? null) ? $manifest[$key] : [];
    }

    /** @return list<string> */
    private static function strings(mixed $values): array
    {
        $strings = [];
        foreach (is_array($values) ? $values : [] as $value) {
            if (is_string($value)) {
                $strings[] = $value;
            }
        }

        return $strings;
    }
}
