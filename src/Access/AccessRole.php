<?php

namespace EduKSX\Core\Access;

/**
 * Zugangsrolle eines Moduls (#470; Architektur KONZEPT-ROLLEN §8j, RO27, GR1 und GR2): die eine Modulrolle ohne ein
 * einziges Recht. Mitarbeitende einer Schule erhalten damit bei der ersten Anmeldung über Ident ein Konto mit den
 * Grundrechten, sonst nichts. Sie ist keine Grundrolle des Katalogs.
 *
 *     'roles' => ['member' => [], 'reader' => ['terms.read']],
 *     'function_roles' => ['pedagogy.teacher' => ['member', 'reader']],
 *
 * - Höchstens eine je Modul, erkannt daran, dass sie kein Recht hat (GR1).
 * - Nur für Funktionsrollen der Mitarbeitenden (Gruppe `staff`), nie für Lernende, Erziehungsberechtigte, Behörden, Externe
 *   oder `org_admin` (GR2).
 * - Eine Rolle ohne Rechte allein für Funktionen der Governance ist keine Zugangsrolle: Sie bringt die Funktion ins Token
 *   (z. B. für den Halt). Auch die Schule ordnet sie nur dort zu.
 *
 * {@see AccessManifest::problems()} prüft den Vorschlag des Moduls, {@see RoleMapping::problems()} die Anpassung der Schule.
 * Welche Funktionsrollen die Schule freigibt, führt Ident (GR3).
 *
 * @experimental
 */
final class AccessRole
{
    /**
     * Zugangsrolle des Manifests; null ohne oder bei mehreren. Nur mit dem vollen Manifest des Moduls: Im freigegebenen
     * Stand einer Organisation sind auch Rollen leer, deren Rechte auf die Freigabe warten.
     *
     * @param  array<array-key, mixed>  $manifest
     */
    public static function name(array $manifest): ?string
    {
        $names = self::names($manifest);

        return count($names) === 1 ? $names[0] : null;
    }

    /**
     * Verstösse des Manifests gegen GR1 und GR2.
     *
     * @internal für {@see AccessManifest}
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function problems(array $manifest): array
    {
        $names = self::names($manifest);
        $problems = count($names) > 1 ? ['access.roles: Höchstens eine Modulrolle ohne Rechte (Zugangsrolle, GR1): '.implode(', ', $names).'.'] : [];
        foreach (self::table($manifest, 'function_roles') as $functionRole => $moduleRoles) {
            if (is_array($moduleRoles) && array_intersect($names, array_filter($moduleRoles, is_string(...))) !== [] && ! self::isStaff((string) $functionRole, [])) {
                $problems[] = "function_roles «{$functionRole}»: Die Zugangsrolle ist nur für Mitarbeitende zulässig (GR2).";
            }
        }

        return $problems;
    }

    /**
     * Darf die Schule dieser Funktionsrolle eine Modulrolle ohne Rechte zuordnen? Null, wenn ja, sonst der Grund.
     *
     * @internal für {@see RoleMapping}
     *
     * @param  array<array-key, mixed>  $manifest
     */
    public static function mappingProblem(array $manifest, string $functionRole, string $moduleRole): ?string
    {
        if ((self::table($manifest, 'roles')[$moduleRole] ?? null) !== []) {
            return null;
        }
        $own = CustomRole::of($manifest);
        if (in_array($moduleRole, self::names($manifest), true)) {
            return self::isStaff($functionRole, $own) ? null : 'ist die Zugangsrolle und nur für Mitarbeitende zulässig (GR2)';
        }

        return str_starts_with(self::base($functionRole, $own) ?? '', 'governance.') ? null : 'hat keine Rechte und ist nur für Funktionen der Governance vorgesehen (GR1)';
    }

    /**
     * @param  array<array-key, mixed>  $manifest
     * @return list<string> Modulrollen ohne ein einziges Recht, ausser jenen allein für die Governance
     */
    private static function names(array $manifest): array
    {
        $names = [];
        if (($manifest['mode'] ?? null) === 'platform') {
            return [];   // Zugangsrollen gibt es nur in Organisationen (GR1)
        }
        foreach (self::table($manifest, 'roles') as $role => $abilities) {
            if ($abilities !== []) {
                continue;
            }
            $for = array_keys(array_filter(self::table($manifest, 'function_roles'), fn (mixed $given): bool => is_array($given) && in_array((string) $role, $given, true)));
            if ($for === [] || array_filter($for, fn (int|string $functionRole): bool => ! str_starts_with((string) $functionRole, 'governance.')) !== []) {
                $names[] = (string) $role;
            }
        }

        return $names;
    }

    /** @param  array<string, string>  $own  eigene Rollen der Organisation → Elternrolle */
    private static function isStaff(string $functionRole, array $own): bool
    {
        $base = self::base($functionRole, $own);

        return $base !== null && in_array('staff', RoleCatalog::ancestors($base), true);
    }

    /** @param  array<string, string>  $own */
    private static function base(string $functionRole, array $own): ?string
    {
        $base = RoleCatalog::has($functionRole) ? $functionRole : CustomRole::base($functionRole, $own);

        return $base !== null && RoleCatalog::has($base) ? $base : null;
    }

    /**
     * @param  array<array-key, mixed>  $manifest
     * @return array<array-key, mixed>
     */
    private static function table(array $manifest, string $key): array
    {
        return is_array($manifest[$key] ?? null) ? $manifest[$key] : [];
    }
}
