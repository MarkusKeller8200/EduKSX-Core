<?php

namespace EduKSX\Core\Access;

/**
 * Lebenszyklus eines Moduls als reine Regeln (docs/KONZEPT-ROLLEN.md «Lebenszyklus eines Moduls»; R28, R29, E39,
 * E46; Etappe 2c, #157): Welche Rechte eines Manifests sind für eine Organisation freigegeben, welche warten?
 *
 *     $stand = ManifestRelease::snapshot($manifest);               // Modulrolle → Recht → Fingerabdruck
 *     ManifestRelease::pending($manifest, $freigegeben);           // neue oder geänderte Rechte je Modulrolle
 *     ManifestRelease::filter($manifest, $freigegeben);            // Manifest, wie es für die Organisation gilt
 *
 * Regeln:
 *
 * - Ein Update macht neue Rechte nie allein dadurch wirksam, dass eine schon zugewiesene Modulrolle im Code
 *   erweitert wurde: Es gilt nur, was im freigegebenen Stand steht und seither unverändert ist (R29).
 * - Entfernte Rechte und Modulrollen sind sofort weg; sie brauchen keine Freigabe.
 * - Ein Recht, dessen Eigenschaften sich geändert haben, wartet wie ein neues, bis es freigegeben ist. Die
 *   Bezeichnung (`label`) zählt nicht.
 * - Dasselbe gilt für geerbte Rechte (R11): Gibt ein Update einer Funktionsrolle in der Vorlage eine weitere
 *   Modulrolle oder einer Grundrolle eine andere Elternrolle, wartet das auf die Freigabe; bis dahin gilt die
 *   Modulrolle nicht und über die Grundrolle hinaus wird nichts geerbt. Beides gibt immer eine zweite Person frei.
 * - Von selbst freigeben lässt sich nur ein Recht der Schutzklasse `normal` ohne `sensitive` und `approval`, das
 *   weder Gäste noch Servicekonten zulässt (E39, E46).
 *
 * @experimental
 */
final class ManifestRelease
{
    /** Gruppe im Stand: Vorlage der Zuordnung, `<funktionsrolle>/<modulrolle>` (R29). */
    public const TEMPLATE = '@template';

    /** Gruppe im Stand: Elternrolle jeder Grundrolle des Katalogs (R11). */
    public const PARENTS = '@parents';

    /**
     * Stand eines Manifests: je Modulrolle ihre Rechte mit dem Fingerabdruck der Eigenschaften, dazu die Vorlage der
     * Zuordnung ({@see TEMPLATE}) und die Elternrollen des Katalogs ({@see PARENTS}).
     *
     * @param  array<array-key, mixed>  $manifest  Berechtigungsmanifest (`eduksx.access`, Schema 2)
     * @return array<string, array<string, string>>
     */
    public static function snapshot(array $manifest): array
    {
        $defined = is_array($manifest['abilities'] ?? null) ? $manifest['abilities'] : [];
        $snapshot = [];
        foreach (is_array($manifest['roles'] ?? null) ? $manifest['roles'] : [] as $role => $abilities) {
            $entry = [];
            foreach (is_array($abilities) ? $abilities : [] as $ability) {
                if (is_string($ability) && is_array($defined[$ability] ?? null)) {
                    $entry[$ability] = self::fingerprint($defined[$ability]);
                }
            }
            ksort($entry);
            $snapshot[(string) $role] = $entry;
        }
        ksort($snapshot);
        $template = [];
        foreach (is_array($manifest['function_roles'] ?? null) ? $manifest['function_roles'] : [] as $functionRole => $moduleRoles) {
            foreach (is_array($moduleRoles) ? $moduleRoles : [] as $moduleRole) {
                if (is_string($moduleRole)) {
                    $template[$functionRole.'/'.$moduleRole] = '1';
                }
            }
        }
        ksort($template);

        return [self::TEMPLATE => $template, self::PARENTS => RoleCatalog::parents(), ...$snapshot];
    }

    /**
     * Rechte, die auf eine Freigabe warten: neu in einer Modulrolle oder mit geänderten Eigenschaften.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  array<array-key, mixed>  $released  freigegebener Stand ({@see snapshot()})
     * @return array<string, list<string>> Modulrolle → Rechte; unter {@see TEMPLATE} wartende Zuordnungen der Vorlage, unter {@see PARENTS} Grundrollen mit neuer Elternrolle
     */
    public static function pending(array $manifest, array $released): array
    {
        $pending = [];
        foreach (self::snapshot($manifest) as $role => $abilities) {
            if (str_starts_with($role, '@') && ! is_array($released[$role] ?? null)) {
                continue;   // Stand aus der Zeit vor dieser Gruppe: nicht zurückgehalten, also auch nicht wartend
            }
            $known = is_array($released[$role] ?? null) ? $released[$role] : [];
            foreach ($abilities as $ability => $fingerprint) {
                if (($known[$ability] ?? null) !== $fingerprint) {
                    $pending[$role][] = $ability;
                }
            }
        }

        return $pending;
    }

    /**
     * Manifest, wie es für die Organisation gilt: Modulrollen nur mit den freigegebenen, unveränderten Rechten.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  array<array-key, mixed>  $released
     * @return array<array-key, mixed>
     */
    public static function filter(array $manifest, array $released): array
    {
        $roles = [];
        foreach (self::snapshot($manifest) as $role => $abilities) {
            if (str_starts_with($role, '@')) {
                continue;
            }
            $known = is_array($released[$role] ?? null) ? $released[$role] : [];
            $roles[$role] = [];
            foreach ($abilities as $ability => $fingerprint) {
                if (($known[$ability] ?? null) === $fingerprint) {
                    $roles[$role][] = $ability;
                }
            }
        }
        // eine fachliche Plattformrolle ohne ein freigegebenes Recht gibt hier nichts; leer wäre die Kennzeichnung ungültig (E87)
        if (is_array($manifest[AccessManifest::FUNCTIONAL_PLATFORM_ROLES] ?? null)) {
            $manifest[AccessManifest::FUNCTIONAL_PLATFORM_ROLES] = array_values(array_filter($manifest[AccessManifest::FUNCTIONAL_PLATFORM_ROLES],
                fn (mixed $role): bool => ! is_string($role) || ($manifest['roles'][$role] ?? []) === [] || ($roles[$role] ?? []) !== []));
        }
        $manifest['roles'] = $roles;
        $template = $released[self::TEMPLATE] ?? null;
        if (is_array($template)) {
            $mapping = [];
            foreach (is_array($manifest['function_roles'] ?? null) ? $manifest['function_roles'] : [] as $functionRole => $moduleRoles) {
                $mapping[$functionRole] = [];
                foreach (is_array($moduleRoles) ? $moduleRoles : [] as $moduleRole) {
                    if (is_string($moduleRole) && isset($template[$functionRole.'/'.$moduleRole])) {
                        $mapping[$functionRole][] = $moduleRole;
                    }
                }
            }
            $manifest['function_roles'] = $mapping;
        }

        return $manifest;
    }

    /**
     * Hält der Stand auch die Vorlage und die Elternrollen fest? Ein Stand aus der Zeit davor hält nichts zurück.
     *
     * @param  array<array-key, mixed>  $released
     */
    public static function complete(array $released): bool
    {
        return is_array($released[self::TEMPLATE] ?? null) && is_array($released[self::PARENTS] ?? null);
    }

    /**
     * Grundrollen, deren Elternrolle sich gegenüber dem freigegebenen Stand geändert hat (R11): Über sie hinaus wird
     * nichts geerbt, bis die Schule freigibt ({@see CustomRole::CUT_KEY}).
     *
     * @param  array<array-key, mixed>  $released
     * @return list<string>
     */
    public static function heldParents(array $released): array
    {
        $parents = $released[self::PARENTS] ?? null;
        if (! is_array($parents)) {
            return [];
        }
        $held = [];
        foreach (RoleCatalog::parents() as $role => $parent) {
            if (($parents[$role] ?? null) !== $parent) {
                $held[] = $role;
            }
        }

        return $held;
    }

    /**
     * Darf dieses Recht auf Einstellung der Organisation von selbst wirksam werden (E39, E46)?
     *
     * @param  array<array-key, mixed>  $manifest
     */
    public static function autoEligible(array $manifest, string $ability): bool
    {
        $definition = is_array($manifest['abilities'] ?? null) ? ($manifest['abilities'][$ability] ?? null) : null;
        if (! is_array($definition)) {
            return false;
        }

        return ($definition['protection'] ?? null) === 'normal' && ($definition['sensitive'] ?? null) === false
            && ($definition['approval'] ?? null) === false && ($definition['actors'] ?? null) === ['person'];
    }

    /**
     * Stand, der entsteht, wenn von den wartenden Rechten nur die von selbst freigebbaren dazukommen.
     *
     * @param  array<array-key, mixed>  $manifest
     * @param  array<array-key, mixed>  $released
     * @return array<string, array<string, string>>
     */
    public static function withAutoReleased(array $manifest, array $released): array
    {
        $next = [];
        foreach (self::snapshot($manifest) as $role => $abilities) {
            if (str_starts_with($role, '@') && ! is_array($released[$role] ?? null)) {
                $next[$role] = $abilities;   // Stand aus der Zeit vor dieser Gruppe: bisher nicht zurückgehalten, ab jetzt festgehalten

                continue;
            }
            $known = is_array($released[$role] ?? null) ? $released[$role] : [];
            $next[$role] = [];
            foreach ($abilities as $ability => $fingerprint) {
                if (($known[$ability] ?? null) === $fingerprint || self::autoEligible($manifest, $ability)) {
                    $next[$role][$ability] = $fingerprint;
                }
            }
        }

        return $next;
    }

    /** @param  array<array-key, mixed>  $definition */
    private static function fingerprint(array $definition): string
    {
        unset($definition['label']);
        ksort($definition);
        foreach ($definition as $key => $value) {
            if (is_array($value)) {
                sort($value);
                $definition[$key] = $value;
            }
        }

        return hash('sha256', (string) json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
