<?php

namespace EduKSX\Core\Admin;

use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Sitemap des Moduls für den Baustein `Sitemap` aus `@eduksx/ui` (Architektur KONZEPT-MODULVORLAGE §4.5 S1 bis S7,
 * KONZEPT-ADMINSEITEN A2, #602). Quelle sind dieselben Menüdaten wie in der Seitenleiste ({@see Navigation}), dazu die Seiten ohne
 * eigenen Menüpunkt:
 *
 *     Sitemap::page('begriffe.liste', '/begriffe/{term}', 'Begriff', Sitemap::LINK, via: 'Alle Begriffe', ability: 'terms.read');
 *
 *     // Oberfläche: buildSitemap(groups, pages)
 *     Sitemap::toArray($request);   // ['groups' => NavGroup[], 'pages' => { Menü-ID: SitemapPage[] }]
 *
 * Eine Person erhält nur, was sie öffnen darf (S3): Seiten unter einem verborgenen Menüpunkt und Seiten, deren Recht ihr fehlt,
 * verlassen den Server nicht. Die Vollständigkeit prüft `AssertsConformance::assertSitemapComplete()` (S7).
 *
 * @experimental
 */
final class Sitemap
{
    /** Echte Adresse eines Menüpunkts, der weiterleitet. */
    public const MENU = 'menu';

    /** Link auf einer anderen Seite. */
    public const LINK = 'link';

    /** Schritt in einem Ablauf (Assistent, Formular). */
    public const FLOW = 'flow';

    /** Adresse aus einer Mail oder einem Brief. */
    public const MAIL = 'mail';

    public const REACH = [self::MENU, self::LINK, self::FLOW, self::MAIL];

    /** @var array<string, array<string, array{path: string, label: string, reach: string, via: string|null, ability: string|null, visible: bool|null, also: list<array{label: string, ability?: string}>}>> Menü-ID → Adresse → Seite */
    private static array $pages = [];

    /**
     * Seite ohne eigenen Menüpunkt anmelden (Service-Provider des Moduls). Dieselbe Adresse unter demselben Menüpunkt ersetzt die
     * frühere Angabe.
     *
     * @param  string  $menu  ID des Menüpunkts oder der Gruppe, unter der die Seite steht
     * @param  string  $path  Adresse wie in der Route, z. B. `/begriffe/{term}`
     * @param  string  $reach  {@see REACH}: wie man auf die Seite kommt
     * @param  string|null  $via  Weg dorthin als Text
     * @param  string|null  $ability  Recht der Seite; ohne Angabe gilt jenes des Menüpunkts
     * @param  bool|null  $visible  entscheidet anstelle des Rechts über die Anzeige, z. B. bei einem Recht nur für einzelne Klassen
     * @param  list<array{label: string, ability?: string}>  $also  weitere Wege zu denselben Daten (PDF, Export)
     */
    public static function page(string $menu, string $path, string $label, string $reach = self::LINK, ?string $via = null, ?string $ability = null, ?bool $visible = null, array $also = []): void
    {
        if (! in_array($reach, self::REACH, true)) {
            throw new InvalidArgumentException("«{$reach}» gibt es nicht. Erlaubt: ".implode(', ', self::REACH));
        }
        $path = '/'.ltrim($path, '/');
        self::$pages[$menu][$path] = ['path' => $path, 'label' => $label, 'reach' => $reach, 'via' => $via, 'ability' => $ability, 'visible' => $visible, 'also' => $also];
    }

    /** Angemeldete Seiten vergessen (Tests). */
    public static function forget(): void
    {
        self::$pages = [];
    }

    /**
     * @return array{groups: list<array<string, mixed>>, pages: array<string, list<array{path: string, label: string, reach: string, via?: string}>>}
     */
    public static function toArray(Request $request): array
    {
        $groups = Navigation::groups($request);
        $pages = [];
        foreach (self::ids($groups) as $id) {
            foreach (self::$pages[$id] ?? [] as $page) {
                if ($page['visible'] ?? ($page['ability'] === null || AdminPages::shows($page['ability']))) {
                    $pages[$id][] = ['path' => $page['path'], 'label' => $page['label'], 'reach' => $page['reach']] + ($page['via'] !== null ? ['via' => $page['via']] : []);
                }
            }
        }

        return ['groups' => $groups, 'pages' => $pages];
    }

    /**
     * Alle angemeldeten Seiten ohne Filter, mit ihrem Menüpunkt.
     *
     * @internal
     *
     * @return list<array{menu: string, path: string, label: string, reach: string, via: string|null, ability: string|null, visible: bool|null, also: list<array{label: string, ability?: string}>}>
     */
    public static function pages(): array
    {
        $out = [];
        foreach (self::$pages as $menu => $pages) {
            foreach ($pages as $page) {
                $out[] = ['menu' => (string) $menu, ...$page];
            }
        }

        return $out;
    }

    /**
     * IDs der sichtbaren Einträge mit eigener Seite; ein Menüpunkt, der nur als Rahmen bleibt, zeigt seine Seiten nicht.
     *
     * @param  array<array-key, mixed>  $items
     * @return list<string>
     */
    private static function ids(array $items, bool $group = true): array
    {
        $ids = [];
        foreach ($items as $item) {
            if (is_array($item) && is_string($item['id'] ?? null)) {
                if ($group || isset($item['href'])) {
                    $ids[] = $item['id'];
                }
                array_push($ids, ...self::ids((array) ($item['items'] ?? []), false));
            }
        }

        return $ids;
    }
}
