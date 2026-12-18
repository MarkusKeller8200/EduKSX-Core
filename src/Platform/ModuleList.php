<?php

namespace EduKSX\Core\Platform;

use EduKSX\Core\OrganizationContext;

/**
 * Modulliste für die gemeinsame Kopfzeile (Plattform S7, #185 und #232): nach einer Anmeldung über Ident die Liste aus
 * Ident in der Sitzung ({@see IdentModules}, Stufe 2), sonst Module aus `eduksx.modules` (Stufe 1).
 * Die Form entspricht `modules` in spec/v1/me-modules (Stufe 2 liefert dieselbe Form von Ident). Die Liste enthält
 * nur Angaben zum Modul (Schlüssel, Name, Adresse, Symbol), keine zur Person und keine Rollen (Auflage D5).
 * Ungültige und doppelte Einträge fallen weg, damit die Kopfzeile bedienbar bleibt (Auflage Z2); `problems()` nennt sie.
 *
 * @experimental seit #185
 */
final class ModuleList
{
    /**
     * Gültige Einträge, nach Name sortiert (ohne Beachtung der Gross-/Kleinschreibung).
     *
     * @return list<array{module: string, name: string, url: string, icon?: string}>
     */
    public static function build(): array
    {
        $session = app()->bound('session.store') && request()->hasSession() ? request()->session() : null;
        $fromIdent = IdentModules::fromSession($session, OrganizationContext::current());
        if ($fromIdent !== null) {
            return $fromIdent;
        }

        return self::sanitize(self::entries());
    }

    /**
     * Gültige Einträge, ohne Doppel, nur Felder des Schemas, nach Name sortiert (auch für die Liste aus Ident, N7).
     *
     * @param  array<int|string, mixed>  $entries
     * @return list<array{module: string, name: string, url: string, icon?: string}>
     */
    public static function sanitize(array $entries): array
    {
        $modules = [];
        foreach (array_filter($entries, 'is_array') as $entry) {
            if (self::problem($entry) === null && ! isset($modules[$entry['module']])) {
                $modules[$entry['module']] = self::clean($entry);
            }
        }
        $list = array_values($modules);
        usort($list, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: strcmp($a['module'], $b['module']));

        return $list;
    }

    /**
     * Eigenschaft für den Baustein `ModuleSwitcher` (EduKSX-UI, Typ `ModuleLink`: `key`, `name`, `url`, `icon`).
     *
     * @return list<array{key: string, name: string, url: string, icon?: string}>
     */
    public static function forSwitcher(): array
    {
        return array_map(function (array $m): array {
            $link = ['key' => $m['module'], 'name' => $m['name'], 'url' => $m['url']];
            if (isset($m['icon'])) {
                $link['icon'] = $m['icon'];
            }

            return $link;
        }, self::build());
    }

    /**
     * Fehler in der Konfiguration, je Eintrag eine Meldung (leer = alles gültig).
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        $problems = [];
        $seen = [];
        foreach (self::entries() as $i => $entry) {
            $problem = self::problem($entry);
            if ($problem === null) {
                if (isset($seen[$entry['module']])) {
                    $problem = "Modul «{$entry['module']}» steht mehrfach";
                }
                $seen[$entry['module']] = true;
            }
            if ($problem !== null) {
                $problems[] = "eduksx.modules.{$i}: {$problem}";
            }
        }

        return $problems;
    }

    /** @return array<int|string, mixed> */
    private static function entries(): array
    {
        return array_filter((array) config('eduksx.modules', []), 'is_array');
    }

    /** @param  array<string, mixed>  $entry */
    private static function problem(array $entry): ?string
    {
        $key = $entry['module'] ?? null;
        if (! is_string($key) || preg_match('/^[a-z][a-z0-9]{1,15}$/', $key) !== 1) {
            return 'Modulschlüssel fehlt oder ist ungültig';
        }
        $name = $entry['name'] ?? null;
        if (! is_string($name) || $name === '' || mb_strlen($name) > 100) {
            return 'Name fehlt oder ist länger als 100 Zeichen';
        }
        if (! self::isHttps($entry['url'] ?? null)) {
            return 'url muss eine https-Adresse sein';
        }
        if (isset($entry['icon']) && ! self::isHttps($entry['icon'])) {
            return 'icon muss eine https-Adresse sein';
        }

        return null;
    }

    private static function isHttps(mixed $value): bool
    {
        return is_string($value) && str_starts_with($value, 'https://') && filter_var($value, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Nur die Felder des Schemas; alles andere (z. B. Rollen) wird nicht weitergegeben.
     *
     * @param  array<string, mixed>  $entry
     * @return array{module: string, name: string, url: string, icon?: string}
     */
    private static function clean(array $entry): array
    {
        $out = ['module' => $entry['module'], 'name' => $entry['name'], 'url' => $entry['url']];
        if (isset($entry['icon'])) {
            $out['icon'] = $entry['icon'];
        }

        return $out;
    }
}
