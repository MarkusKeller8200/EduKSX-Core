<?php

namespace EduKSX\Core\Admin;

use Closure;
use EduKSX\Core\Access\AccessAdmin;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Menüdaten des Moduls, nach Rechten gefiltert (Architektur KONZEPT-ADMINSEITEN §2, #600). Die Form entspricht `NavGroup[]` aus
 * `@eduksx/ui`; Seitenleiste, Sitemap und «Zugriff je Seite» lesen dieselben Daten.
 *
 *     // Hauptmenü des Moduls (Service-Provider): ungefiltert, je Eintrag das nötige Recht
 *     Navigation::using(fn (Request $request): array => [
 *         ['id' => 'begriffe', 'label' => 'Begriffe', 'items' => [
 *             ['id' => 'begriffe.liste', 'label' => 'Alle Begriffe', 'href' => '/begriffe', 'ability' => 'terms.read'],
 *         ]],
 *     ]);
 *     // eigener Eintrag in einer der drei gemeinsamen Gruppen
 *     Navigation::add(AdminPages::ADMINISTRATION, ['id' => 'ferien', 'label' => 'Ferien', 'href' => '/admin/ferien', 'ability' => 'holidays.manage']);
 *
 *     Navigation::groups($request);   // alles, was diese Person sieht
 *     Navigation::admin($request);    // nur die drei gemeinsamen Gruppen
 *
 * Je Eintrag zusätzlich zu den Feldern der Seitenleiste:
 *
 * - `ability`: Recht für diese Seite, oder eine Liste, von der eines genügt. Ohne Angabe sieht den Eintrag jede Person.
 * - `visible`: true oder false, wenn das Recht allein nicht genügt, z. B. weil es nur für einzelne Klassen gilt. Es entscheidet dann
 *   allein über die Anzeige; `ability` bleibt für «Zugriff je Seite».
 * - `also`: weitere Wege zu denselben Daten für «Zugriff je Seite», z. B. `[['label' => 'PDF', 'ability' => 'pupils.export']]`.
 *
 * Diese drei Angaben verlassen den Server nicht. Eine Gruppe ohne sichtbaren Eintrag entfällt. Die Anzeige gibt nie etwas frei:
 * Jede Seite prüft ihr Recht selbst.
 *
 * @experimental
 */
final class Navigation
{
    private const SERVER_ONLY = ['ability', 'visible', 'also'];

    /** @var (Closure(Request): list<array<string, mixed>>)|null */
    private static ?Closure $menu = null;

    /** @var array<string, list<array<string, mixed>>> Gruppe → Einträge des Moduls */
    private static array $added = [];

    /**
     * Hauptmenü des Moduls, ungefiltert.
     *
     * @param  (Closure(Request): list<array<string, mixed>>)|null  $menu
     */
    public static function using(?Closure $menu): void
    {
        self::$menu = $menu;
    }

    /**
     * Eigener Eintrag des Moduls in einer der drei Gruppen, nach den Seiten des Core. Ein Eintrag mit derselben ID ersetzt den
     * früheren des Moduls.
     *
     * @param  array<string, mixed>  $item
     */
    public static function add(string $group, array $item): void
    {
        if (! in_array($group, AdminPages::GROUPS, true)) {
            throw new InvalidArgumentException("Gruppe «{$group}» gibt es nicht. Erlaubt: ".implode(', ', AdminPages::GROUPS));
        }
        $id = $item['id'] ?? null;
        if (! is_string($id) || $id === '' || ! is_string($item['label'] ?? null)) {
            throw new InvalidArgumentException('Ein Menüeintrag braucht id und label.');
        }
        if (str_starts_with($id, 'eduksx.')) {
            throw new InvalidArgumentException("«{$id}»: IDs mit «eduksx.» gehören den Seiten des Core.");
        }
        self::$added[$group] = [...array_values(array_filter(self::$added[$group] ?? [], fn (array $i): bool => $i['id'] !== $id)), $item];
    }

    /** Einträge des Moduls vergessen (Tests). */
    public static function forget(): void
    {
        self::$menu = null;
        self::$added = [];
    }

    /** @return list<array<string, mixed>> Hauptmenü und gemeinsame Gruppen, die diese Person sieht */
    public static function groups(Request $request): array
    {
        return self::filtered(self::all($request));
    }

    /** @return list<array<string, mixed>> die drei gemeinsamen Gruppen, soweit diese Person etwas darin sieht */
    public static function admin(Request $request): array
    {
        return self::filtered(self::adminGroups($request));
    }

    /**
     * Alle Menüdaten ohne Filter, mit den Angaben für den Server. Nie an den Browser geben.
     *
     * @internal
     *
     * @return list<array<string, mixed>>
     */
    public static function all(Request $request): array
    {
        return [...(self::$menu !== null ? (self::$menu)($request) : []), ...self::adminGroups($request)];
    }

    /**
     * Alle Einträge ohne Filter, Untereinträge eingeschlossen.
     *
     * @internal
     *
     * @return list<array<string, mixed>>
     */
    public static function entries(Request $request): array
    {
        $out = [];
        $walk = function (array $items) use (&$walk, &$out): void {
            foreach ($items as $item) {
                $out[] = $item;
                $walk((array) ($item['items'] ?? []));
            }
        };
        $walk(self::all($request));

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function adminGroups(Request $request): array
    {
        $groups = [];
        foreach (AdminPages::GROUPS as $group) {
            $items = $group === AdminPages::ADMINISTRATION ? self::accessPages($request) : [];
            foreach (AdminPages::enabled() as $page) {
                if (AdminPages::PAGES[$page][0] === $group) {
                    $items[] = ['id' => 'eduksx.'.$page, 'label' => AdminPages::label($page), 'href' => '/'.AdminPages::path($page), 'ability' => AdminPages::ability($page)]
                        + (($visible = isset(AdminPages::CONTENT[$page]) ? AdminPages::CONTENT[$page]::allowed($request) : null) !== null ? ['visible' => $visible] : []);
                }
            }
            $items = [...$items, ...(self::$added[$group] ?? [])];
            if ($items !== []) {
                $groups[] = ['id' => 'eduksx.'.$group, 'label' => (string) __('eduksx::admin.groups.'.$group), 'items' => $items];
            }
        }

        return $groups;
    }

    /**
     * Seiten der gemeinsamen Rechteverwaltung als ein Menüpunkt mit Untereinträgen (#601), sofern das Modul sie eingeschaltet hat.
     * Die Anzeige richtet sich nach {@see AccessAdmin::navigation()}, denn diese Rechte prüft nicht das Gate.
     *
     * @return list<array<string, mixed>>
     */
    private static function accessPages(Request $request): array
    {
        if (config('eduksx.access_admin.enabled', false) !== true) {
            return [];
        }
        $visible = AccessAdmin::navigation($request);
        $items = [];
        foreach (AccessAdmin::PAGE_RIGHTS as $page => $rights) {
            $label = __('eduksx::access.'.match ($page) {
                'index' => 'matrix', 'handover' => 'handover_title', 'module_roles' => 'module_roles_title', default => $page,
            });
            $items[] = ['id' => 'eduksx.access.'.$page, 'label' => (string) $label, 'href' => route('eduksx.access.'.str_replace('_', '-', $page), [], false),
                'ability' => $rights ?? [], 'visible' => $visible[$page]];
        }

        return [['id' => 'eduksx.access-admin', 'label' => (string) __('eduksx::admin.access'), 'items' => $items]];
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return list<array<string, mixed>>
     */
    private static function filtered(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            /** @var array<string, mixed> $item */
            $hadChildren = ($item['items'] ?? []) !== [];
            $children = self::filtered((array) ($item['items'] ?? []));
            $visible = self::visible($item);
            // ein Menüpunkt ohne eigene Seite ist nur der Rahmen seiner Untereinträge
            if ($children === [] && (! $visible || ($hadChildren && ! isset($item['href'])))) {
                continue;
            }
            $shown = array_diff_key($item, array_fill_keys([...self::SERVER_ONLY, 'items', ...($visible ? [] : ['href', 'count'])], true));
            if ($children !== []) {
                $shown['items'] = $children;
            }
            $out[] = $shown;
        }

        return $out;
    }

    /** @param  array<string, mixed>  $item */
    private static function visible(array $item): bool
    {
        if (array_key_exists('visible', $item)) {
            return $item['visible'] === true;
        }
        $ability = $item['ability'] ?? null;

        return $ability === null || array_filter((array) $ability, fn (mixed $a): bool => is_string($a) && AdminPages::shows($a)) !== [];
    }
}
