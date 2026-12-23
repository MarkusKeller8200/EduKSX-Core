<?php

namespace EduKSX\Core\Access;

/**
 * Zugangsrolle eines Moduls (#470, #493; Architektur KONZEPT-ROLLEN §8j, RO27, GR1 und GR2): die eine Modulrolle ohne ein
 * einziges Recht, mit der Mitarbeitende einer Schule bei der ersten Anmeldung über Ident ein Konto mit den Grundrechten
 * erhalten, sonst nichts. Sie ist keine Grundrolle des Katalogs.
 *
 *     'roles' => ['member' => [], 'reader' => ['terms.read']],
 *     'access_role' => 'member',
 *     'function_roles' => ['pedagogy.teacher' => ['member', 'reader']],
 *
 * - Nur die ausdrücklich gekennzeichnete Rolle ist es. «Ohne Rechte» ist eine Eigenschaft, kein Erkennungsmerkmal (GR1).
 * - Nur für Funktionsrollen der Mitarbeitenden (Gruppe `staff`), nie für Lernende, Erziehungsberechtigte, Behörden, Externe,
 *   `org_admin` oder Funktionen der Governance (GR2).
 * - Jede andere Rolle ohne Rechte ist nur für Funktionen der Governance zulässig: Sie bringt die Funktion ins Token (z. B. für
 *   den Halt) und begründet kein Konto. Auch die Schule ordnet sie nur dort zu.
 *
 * {@see AccessManifest::problems()} prüft den Vorschlag des Moduls, {@see RoleMapping::problems()} die Anpassung der Schule.
 * Welche Funktionsrollen die Schule freigibt, führt Ident (GR3).
 *
 * @experimental
 */
final class AccessRole
{
    /**
     * Zugangsrolle des Manifests; null ohne Kennzeichnung und bei einer unzulässigen (unbekannte Rolle, Rolle mit Rechten,
     * Modul der Plattform). Nur mit dem vollen Manifest des Moduls: Im freigegebenen Stand einer Organisation sind auch Rollen
     * leer, deren Rechte auf die Freigabe warten.
     *
     * @param  array<array-key, mixed>  $manifest
     */
    public static function name(array $manifest): ?string
    {
        $marked = $manifest[AccessManifest::ACCESS_ROLE] ?? null;

        return is_string($marked) && ($manifest['mode'] ?? null) !== 'platform' && (self::table($manifest, 'roles')[$marked] ?? null) === [] ? $marked : null;
    }

    /**
     * Begründen diese Modulrollen ein Konto (GR1, GR5)? Die Zugangsrolle und jede Rolle mit einem Recht ja; andere Rollen ohne
     * Rechte, etwa für den Halt, für sich allein nicht. Rollen, die das Manifest nicht kennt, zählen wie bisher.
     *
     * @internal für {@see IdentClaims}
     *
     * @param  array<array-key, mixed>  $manifest  volles Manifest des Moduls
     * @param  list<string>  $moduleRoles
     */
    public static function opensAccount(array $manifest, array $moduleRoles): bool
    {
        if (AccessManifest::schema($manifest) !== AccessManifest::SCHEMA) {
            return true;
        }
        $roles = self::table($manifest, 'roles');
        $name = self::name($manifest);

        return array_filter($moduleRoles, fn (string $role): bool => $role === $name || ($roles[$role] ?? null) !== []) !== [];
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
        $name = self::name($manifest);
        $problems = [];
        if ($name === null && ($manifest[AccessManifest::ACCESS_ROLE] ?? null) !== null) {
            $problems[] = 'access.'.AccessManifest::ACCESS_ROLE.': genau eine Modulrolle ohne Rechte, nicht in einem Modul der Plattform (GR1).';
        }
        $for = [];   // Modulrolle → Funktionsrollen der Vorlage
        foreach (self::table($manifest, 'function_roles') as $functionRole => $moduleRoles) {
            foreach (is_array($moduleRoles) ? array_filter($moduleRoles, is_string(...)) : [] as $moduleRole) {
                $for[$moduleRole][] = (string) $functionRole;
            }
        }
        foreach ($name !== null ? $for[$name] ?? [] : [] as $functionRole) {
            if (! self::isStaff($functionRole, [])) {
                $problems[] = "function_roles «{$functionRole}»: Die Zugangsrolle ist nur für Mitarbeitende zulässig (GR2).";
            }
        }
        if (($manifest['mode'] ?? null) === 'platform') {
            return $problems;
        }
        foreach (self::table($manifest, 'roles') as $role => $abilities) {
            $role = (string) $role;
            if ($abilities !== [] || $role === $name) {
                continue;
            }
            if (! isset($for[$role]) || array_filter($for[$role], fn (string $functionRole): bool => ! str_starts_with($functionRole, 'governance.')) !== []) {
                $problems[] = "Modulrolle «{$role}»: Ohne Rechte zulässig ist nur die mit ".AccessManifest::ACCESS_ROLE.' gekennzeichnete Zugangsrolle oder eine Rolle allein für Funktionen der Governance (GR1).';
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
        if ($moduleRole === self::name($manifest)) {
            return self::isStaff($functionRole, $own) ? null : 'ist die Zugangsrolle und nur für Mitarbeitende zulässig (GR2)';
        }

        return str_starts_with(self::base($functionRole, $own) ?? '', 'governance.') ? null : 'hat keine Rechte und ist nur für Funktionen der Governance vorgesehen (GR1)';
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
