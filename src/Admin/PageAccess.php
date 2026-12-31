<?php

namespace EduKSX\Core\Admin;

use Closure;
use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\CustomRoles;
use EduKSX\Core\Access\RightsOverview;
use EduKSX\Core\Access\RoleCatalog;
use EduKSX\Core\Access\RoleMapping;
use EduKSX\Core\Access\RoleMappings;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * «Zugriff je Seite» (Architektur KONZEPT-ADMINSEITEN A1, #601): welche Rollen welche Seite öffnen dürfen. Quelle sind die
 * Menüdaten ({@see Navigation}), die Seiten ohne Menüpunkt ({@see Sitemap}), die Rechte an den Routen und das Manifest mit der
 * Zuordnung, die für die Organisation gilt; es gibt keine Liste von Hand.
 *
 * - Die Seite nennt Rollen, nie Personen (ADS16). Anzahlen je Rolle erscheinen nur mit dem Recht der Benutzerverwaltung
 *   (`eduksx.admin_pages.pages.access.counts_ability`) und nur, wenn das Modul sie liefert ({@see countsUsing()}).
 * - `also` nennt weitere Wege zu denselben Daten (PDF, Export): was das Modul angibt und jede Route unterhalb der Seite, die keine
 *   eigene Seite ist.
 * - `own_check` heisst: Neben oder statt eines Rechts prüft die Seite selbst, z. B. bei der Übergabe von Rollen. Die Liste der
 *   Rollen ist dann nicht abschliessend.
 * - `mismatch` heisst: Menü und Route nennen verschiedene Rechte. Massgebend ist die Route.
 *
 * @experimental
 */
final class PageAccess
{
    /** @var (Closure(string|null): array<string, int>)|null */
    private static ?Closure $counts = null;

    /**
     * Anzahl Konten je Rolle für die Organisation (null ohne Organisation), Schlüssel wie in `roles`. Nur Zahlen, keine Namen.
     *
     * @param  (Closure(string|null): array<string, int>)|null  $counts
     */
    public static function countsUsing(?Closure $counts): void
    {
        self::$counts = $counts;
    }

    /**
     * @return array{roles: list<array{key: string, label: string, kind: string, count: int|null}>, pages: list<array{path: string, label: string, group: string, abilities: list<array{key: string, label: string}>, any: bool, roles: list<string>, public: bool, everyone: bool, own_check: bool, mismatch: bool, also: list<array{label: string, path: string|null, abilities: list<array{key: string, label: string}>, any: bool, roles: list<string>}>}>, counts: bool}
     */
    public static function toArray(Request $request): array
    {
        $organization = self::organization($request);
        $manifest = self::manifest($organization);
        $holders = self::holders($manifest);
        $routes = self::routes();
        $listed = self::listed($request);
        $known = [];
        foreach ($listed as $page) {
            $known[self::normal($page['path'])] = true;
        }
        $pages = [];
        foreach ($listed as $page) {
            $path = self::normal($page['path']);
            $route = $routes[$path] ?? null;
            $menu = $page['abilities'];
            $checked = $route !== null ? self::abilitiesOf($route) : [];
            $abilities = $checked !== [] ? $checked : $menu;
            $any = $checked === [];
            $also = [];
            foreach ($page['also'] as $way) {
                $also[] = self::way((string) $way['label'], null, isset($way['ability']) ? [$way['ability']] : $abilities, isset($way['ability']) ? false : $any, $manifest, $holders);
            }
            foreach ($routes as $other => $way) {
                if (! isset($known[$other]) && $path !== '/' && str_starts_with($other, $path.'/')) {
                    $own = self::abilitiesOf($way);
                    $also[] = self::way('/'.ltrim($way->uri(), '/'), '/'.ltrim($way->uri(), '/'), $own !== [] ? $own : $abilities, $own === [] && $any, $manifest, $holders);
                }
            }
            $public = $route !== null && ! self::signedIn($route);
            $pages[] = [
                'path' => $page['path'], 'label' => $page['label'], 'group' => $page['group'],
                'abilities' => self::described($abilities, $manifest), 'any' => $any && count($abilities) > 1,
                'roles' => $public ? [] : self::rolesFor($abilities, $any, $holders),
                'public' => $public, 'everyone' => $public || ($abilities === [] && ! $page['own_check']), 'own_check' => $page['own_check'],
                'mismatch' => $checked !== [] && $menu !== [] && array_diff($menu, $checked) !== [],
                'also' => $also,
            ];
        }
        $counts = self::counts($organization);

        return [
            'roles' => array_map(fn (array $role): array => [...$role, 'count' => $counts === null ? null : (int) ($counts[$role['key']] ?? 0)], self::roles($manifest, $organization, $holders)),
            'pages' => $pages,
            'counts' => $counts !== null,
        ];
    }

    private static function organization(Request $request): ?string
    {
        [$claim] = AccessGates::claims(call_user_func(Auth::userResolver()));

        return $claim !== null ? $claim->organizationId : (AccessAdmin::context($request)['organization'] ?? null);
    }

    /** @return array<array-key, mixed> */
    private static function manifest(?string $organization): array
    {
        $manifest = (array) config('eduksx.access', []);

        return ($manifest['schema'] ?? null) !== null && $organization !== null ? RoleMappings::manifest($organization) : $manifest;
    }

    /**
     * Rolle → Rechte, die sie mit der geltenden Zuordnung trägt.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return array<string, array<string, true>>
     */
    private static function holders(array $manifest): array
    {
        if (($manifest['schema'] ?? null) === null) {
            return array_map(fn (array $abilities): array => array_fill_keys($abilities, true), Abilities::roles());
        }
        $holders = [];
        $mapping = is_array($manifest['function_roles'] ?? null) ? $manifest['function_roles'] : [];
        foreach ([...RoleCatalog::assignable(), ...array_keys(CustomRole::of($manifest))] as $role) {
            $holders[(string) $role] = array_fill_keys([...RoleMapping::abilities($manifest, $mapping, (string) $role), ...AccessAdministration::rights((string) $role)], true);
        }
        foreach (is_array($manifest['roles'] ?? null) ? $manifest['roles'] : [] as $role => $abilities) {
            $holders['module:'.$role] = array_fill_keys(array_filter((array) $abilities, is_string(...)), true);
        }

        return array_filter($holders);
    }

    /**
     * @param  array<array-key, mixed>  $manifest
     * @param  array<string, array<string, true>>  $holders
     * @return list<array{key: string, label: string, kind: string}>
     */
    private static function roles(array $manifest, ?string $organization, array $holders): array
    {
        $names = $organization !== null ? array_column(CustomRoles::all($organization), 'name', 'key') : [];
        $roles = [];
        foreach ($holders as $key => $abilities) {
            $module = str_starts_with($key, 'module:') ? substr($key, 7) : (($manifest['schema'] ?? null) === null ? $key : null);
            $roles[] = [
                'key' => $key,
                'label' => $module !== null
                    ? (RightsOverview::configured() ? RightsOverview::describe($module)['name'] : $module)
                    : (RoleCatalog::has($key) ? RoleCatalog::get($key)['label'] : (string) ($names[$key] ?? $key)),
                'kind' => match (true) {
                    $module === null => 'function',
                    array_filter(array_keys($abilities), fn (string $a): bool => AccessManifest::context($manifest, $a) === 'platform') !== [] => 'platform',
                    default => 'module',
                },
            ];
        }

        return $roles;
    }

    /**
     * Seiten aus Menü und Sitemap, ungefiltert.
     *
     * @return list<array{path: string, label: string, group: string, abilities: list<string>, own_check: bool, also: list<array{label: string, ability?: string}>}>
     */
    private static function listed(Request $request): array
    {
        $out = [];
        $byId = [];
        $walk = function (array $items, string $group, bool $top) use (&$walk, &$out, &$byId): void {
            foreach ($items as $item) {
                $label = (string) ($item['label'] ?? '');
                $abilities = array_values(array_filter((array) ($item['ability'] ?? []), is_string(...)));
                $own = array_key_exists('visible', $item);
                $byId[(string) ($item['id'] ?? '')] = [$abilities, $own, $top ? $label : $group];
                $href = $item['href'] ?? null;
                if (is_string($href) && ! isset($item['external']) && ($item['planned'] ?? false) !== true) {
                    $out[] = ['path' => '/'.ltrim((string) parse_url($href, PHP_URL_PATH), '/'), 'label' => $label, 'group' => $top ? $label : $group, 'abilities' => $abilities, 'own_check' => $own, 'also' => array_values((array) ($item['also'] ?? []))];
                }
                $walk((array) ($item['items'] ?? []), $top ? $label : $group, false);
            }
        };
        $walk(Navigation::all($request), '', true);
        foreach (Sitemap::pages() as $page) {
            [$abilities, $own, $group] = $byId[$page['menu']] ?? [[], false, ''];
            $out[] = ['path' => $page['path'], 'label' => $page['label'], 'group' => $group, 'abilities' => $page['ability'] !== null ? [$page['ability']] : $abilities,
                'own_check' => $page['visible'] !== null || ($page['ability'] === null && $own), 'also' => $page['also']];
        }
        $seen = [];

        return array_values(array_filter($out, function (array $page) use (&$seen): bool {
            $new = ! isset($seen[$page['path']]);
            $seen[$page['path']] = true;

            return $new;
        }));
    }

    /** @return array<string, Route> Adresse → GET-Route */
    private static function routes(): array
    {
        $routes = [];
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            if (in_array('GET', $route->methods(), true)) {
                $routes[self::normal($route->uri())] ??= $route;
            }
        }

        return $routes;
    }

    /** @return list<string> Rechte, die die Middleware der Route verlangt (alle zusammen) */
    private static function abilitiesOf(Route $route): array
    {
        $abilities = [];
        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            [$name, $arguments] = [...explode(':', $middleware, 2), ''];
            $first = explode(',', $arguments)[0];
            if (($name === 'can' || $name === Authorize::class) && $first !== '') {
                $abilities[] = $first;
            } elseif ($name === 'eduksx.admin-page') {
                $abilities[] = AdminPages::ability($first);
            }
        }

        return array_values(array_unique($abilities));
    }

    private static function signedIn(Route $route): bool
    {
        // die Seiten der Rechteverwaltung prüfen die Anmeldung zusätzlich selbst (AccessAdmin)
        return str_starts_with((string) $route->getName(), 'eduksx.access.')
            || array_filter($route->gatherMiddleware(), fn (mixed $m): bool => is_string($m) && (preg_match('/^(auth(\.basic|[.:]|$)|can:|eduksx\.admin-page:)/', $m) === 1 || str_starts_with($m, 'Illuminate\\Auth\\Middleware\\Auth'))) !== [];
    }

    /**
     * @param  list<string>  $abilities
     * @param  array<string, array<string, true>>  $holders
     * @return list<string>
     */
    private static function rolesFor(array $abilities, bool $any, array $holders): array
    {
        if ($abilities === []) {
            return [];
        }

        return array_keys(array_filter($holders, function (array $held) use ($abilities, $any): bool {
            $has = count(array_filter($abilities, fn (string $a): bool => isset($held[$a])));

            return $any ? $has > 0 : $has === count($abilities);
        }));
    }

    /**
     * @param  list<string>  $abilities
     * @param  array<array-key, mixed>  $manifest
     * @param  array<string, array<string, true>>  $holders
     * @return array{label: string, path: string|null, abilities: list<array{key: string, label: string}>, any: bool, roles: list<string>}
     */
    private static function way(string $label, ?string $path, array $abilities, bool $any, array $manifest, array $holders): array
    {
        return ['label' => $label, 'path' => $path, 'abilities' => self::described($abilities, $manifest), 'any' => $any && count($abilities) > 1, 'roles' => self::rolesFor($abilities, $any, $holders)];
    }

    /**
     * @param  list<string>  $abilities
     * @param  array<array-key, mixed>  $manifest
     * @return list<array{key: string, label: string}>
     */
    private static function described(array $abilities, array $manifest): array
    {
        $defined = is_array($manifest['abilities'] ?? null) ? $manifest['abilities'] : [];

        return array_map(function (string $key) use ($defined): array {
            $label = is_array($defined[$key] ?? null) ? ($defined[$key]['label'] ?? null) : null;

            return ['key' => $key, 'label' => is_string($label) && $label !== '' ? $label : $key];
        }, $abilities);
    }

    /** @return array<string, int>|null nur mit dem Recht der Benutzerverwaltung */
    private static function counts(?string $organization): ?array
    {
        $ability = config('eduksx.admin_pages.pages.access.counts_ability');

        return self::$counts !== null && is_string($ability) && $ability !== '' && AdminPages::allows($ability) ? (self::$counts)($organization) : null;
    }

    private static function normal(string $path): string
    {
        return '/'.ltrim((string) preg_replace('/\{[^}]+\}/', '{}', trim($path, '/')), '/');
    }
}
