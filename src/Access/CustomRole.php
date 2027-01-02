<?php

namespace EduKSX\Core\Access;

/**
 * Regeln der eigenen Rollen einer Schule (docs/KONZEPT-ROLLEN.md «Anpassung durch die Schule»; R4, R20, S10;
 * Etappe 2c, #157). Reine Regeln ohne Datenbank; gespeichert werden die Rollen von {@see CustomRoles}.
 *
 * Eine eigene Rolle heisst `org.<bereich>.<rolle>`, hat genau eine Elternrolle und stammt unmittelbar oder über
 * weitere eigene Rollen von genau einer Grundrolle ab. Sie gibt nur Rechte dazu: Aus ihrer Elternkette erbt sie
 * die vererbbaren Rechte, eigene Modulrollen erhält sie über die anpassbare Zuordnung ({@see RoleMapping}).
 *
 *     $eltern = ['org.pedagogy.cycle3_head' => 'pedagogy.teacher'];
 *     CustomRole::sources('org.pedagogy.cycle3_head', $eltern);   // ['org.pedagogy.cycle3_head', 'pedagogy.teacher', 'pedagogy', 'staff', 'person']
 *     CustomRole::problems('org.pedagogy.cycle3_head', 'pedagogy.teacher', 'Stufenleitung Zyklus 3', []);   // []
 *
 * @experimental
 */
final class CustomRole
{
    /** Höchstens so viele eigene Ebenen unter einer Grundrolle. */
    public const MAX_LEVELS = 3;

    /** Schlüssel im Manifest der Organisation: eigene Rolle → Elternrolle ({@see RoleMappings::manifest()}). */
    public const MANIFEST_KEY = 'custom_roles';

    /**
     * Schlüssel im Manifest der Organisation: Grundrollen, deren Elternrolle sich mit einem Update geändert hat und
     * noch nicht freigegeben ist ({@see ManifestRelease::heldParents()}, R11). Über sie hinaus wird nichts geerbt.
     */
    public const CUT_KEY = 'pending_parents';

    /**
     * Grundrollen, über die hinaus nichts geerbt wird, aus dem Manifest der Organisation.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function cut(array $manifest): array
    {
        $cut = [];
        foreach (is_array($manifest[self::CUT_KEY] ?? null) ? $manifest[self::CUT_KEY] : [] as $role) {
            if (is_string($role)) {
                $cut[] = $role;
            }
        }

        return $cut;
    }

    /**
     * Eigene Rollen aus dem Manifest der Organisation.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return array<string, string> eigene Rolle → Elternrolle
     */
    public static function of(array $manifest): array
    {
        $parents = [];
        foreach (is_array($manifest[self::MANIFEST_KEY] ?? null) ? $manifest[self::MANIFEST_KEY] : [] as $role => $parent) {
            if (is_string($role) && is_string($parent)) {
                $parents[$role] = $parent;
            }
        }

        return $parents;
    }

    /**
     * Die Rolle und ihre Elternkette bis zur Wurzel: eigene Rollen, dann die Grundrolle und deren Kette. Eine
     * eigene Rolle, die die Organisation nicht (mehr) führt oder deren Kette nicht bei einer Grundrolle endet,
     * erbt nichts.
     *
     * @param  array<array-key, mixed>  $parents  eigene Rolle → Elternrolle
     * @param  list<string>  $cut  Grundrollen, deren Elternrolle noch nicht freigegeben ist ({@see cut()})
     * @return list<string>
     */
    public static function sources(string $role, array $parents, array $cut = []): array
    {
        if (RoleCatalog::has($role)) {
            return self::catalogChain($role, $cut);
        }
        $chain = [$role];
        $current = $role;
        for ($level = 0; $level < self::MAX_LEVELS; $level++) {
            $parent = $parents[$current] ?? null;
            if (! is_string($parent) || in_array($parent, $chain, true)) {
                return [$role];
            }
            if (RoleCatalog::has($parent)) {
                return RoleCatalog::isAssignable($parent) ? [...$chain, ...self::catalogChain($parent, $cut)] : [$role];
            }
            $chain[] = $parent;
            $current = $parent;
        }

        return [$role];
    }

    /**
     * Grundrolle mit ihrer Elternkette; sie endet an einer Rolle, deren Elternrolle noch nicht freigegeben ist.
     *
     * @param  list<string>  $cut
     * @return list<string>
     */
    private static function catalogChain(string $role, array $cut): array
    {
        if ($cut === []) {
            return [$role, ...RoleCatalog::ancestors($role)];
        }
        $chain = [$role];
        foreach (RoleCatalog::ancestors($role) as $parent) {
            if (in_array($chain[count($chain) - 1], $cut, true)) {
                break;
            }
            $chain[] = $parent;
        }

        return $chain;
    }

    /**
     * Grundrolle, von der die Rolle abstammt; null, wenn die Kette nicht bei einer Grundrolle endet.
     *
     * @param  array<array-key, mixed>  $parents
     */
    public static function base(string $role, array $parents): ?string
    {
        if (RoleCatalog::has($role)) {
            return RoleCatalog::isAssignable($role) ? $role : null;
        }
        foreach (self::sources($role, $parents) as $source) {
            if (RoleCatalog::has($source)) {
                return $source;
            }
        }

        return null;
    }

    /**
     * Eigene Rollen, die unmittelbar oder mittelbar von dieser Rolle abgeleitet sind.
     *
     * @param  array<array-key, mixed>  $parents
     * @return list<string>
     */
    public static function descendants(string $role, array $parents): array
    {
        $found = [];
        foreach (array_keys($parents) as $candidate) {
            $candidate = (string) $candidate;
            if ($candidate !== $role && in_array($role, self::sources($candidate, $parents), true)) {
                $found[] = $candidate;
            }
        }
        sort($found);

        return $found;
    }

    /**
     * Darf die Organisation diese Rolle anlegen? Leer, wenn ja.
     *
     * @param  array<array-key, mixed>  $parents  bestehende, nicht archivierte eigene Rollen → Elternrolle
     * @return list<string>
     */
    public static function problems(string $key, string $parent, string $name, array $parents): array
    {
        if (! RoleCatalog::isCustomKey($key)) {
            return ['Eigene Rollen der Schule heissen org.<bereich>.<rolle> (S10).'];
        }
        $problems = RoleCatalog::keyProblems($key);
        if ($problems !== []) {
            return $problems;
        }
        if (strlen($key) > 120) {
            return ['Der Schlüssel ist zu lang (höchstens 120 Zeichen).'];
        }
        if (trim($name) === '' || trim($name) !== $name || mb_strlen($name) > 100 || preg_match('/[\x00-\x1F\x7F@]/u', $name) === 1) {
            $problems[] = 'Der Anzeigename fehlt, ist länger als 100 Zeichen oder enthält unzulässige Zeichen.';
        }
        $base = self::base($parent, $parents);
        if ($base === null || (! RoleCatalog::has($parent) && ! array_key_exists($parent, $parents))) {
            $problems[] = 'Die Elternrolle ist eine zuweisbare Grundrolle oder eine eigene Rolle der Organisation (R4).';

            return $problems;
        }
        if (SupplementaryRoles::is($base)) {
            $problems[] = 'Von einer Zusatzrolle lässt sich keine eigene Rolle ableiten (E133).';

            return $problems;
        }
        $area = RoleCatalog::area($base);
        if ($area === null) {
            $problems[] = 'Von dieser Grundrolle lässt sich keine eigene Rolle ableiten.';
        } elseif ($area !== (explode('.', $key)[1] ?? '')) {
            $problems[] = "Die Rolle gehört in den Bereich ihrer Grundrolle: org.{$area}.<rolle> (S10).";
        }
        $levels = 1 + count(array_filter(self::sources($parent, $parents), RoleCatalog::isCustomKey(...)));
        if ($levels > self::MAX_LEVELS) {
            $problems[] = 'Unter einer Grundrolle gibt es höchstens '.self::MAX_LEVELS.' eigene Ebenen.';
        }

        return $problems;
    }
}
