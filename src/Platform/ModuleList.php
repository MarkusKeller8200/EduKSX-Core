<?php

namespace EduKSX\Core\Platform;

use EduKSX\Core\OrganizationContext;

/**
 * Modulliste für die gemeinsame Kopfzeile (Plattform S7, #185 und #232): nach einer Anmeldung über Ident die Liste aus
 * Ident in der Sitzung ({@see IdentModules}, Stufe 2), sonst Module aus der Umgebung (`EDUKSX_MODULES`, #522), sonst aus
 * `eduksx.modules` (Stufe 1).
 * Die Form entspricht `modules` in spec/v1/me-modules (Stufe 2 liefert dieselbe Form von Ident). Die Liste enthält
 * nur Angaben zum Modul (Schlüssel, Name, Adresse, Symbol), keine zur Person und keine Rollen (Auflage D5).
 * Ungültige und doppelte Einträge fallen weg, damit die Kopfzeile bedienbar bleibt (Auflage Z2); `problems()` nennt sie, die
 * Systemprüfung `modules` zeigt sie der Administration. Adressen sind https; http gilt nur für `localhost` und nur in der
 * eigenen Liste, nie in jener aus Ident.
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

        return self::valid(self::entries(), true);
    }

    /**
     * Gültige Einträge, ohne Doppel, nur Felder des Schemas, nach Name sortiert (auch für die Liste aus Ident, N7).
     *
     * @param  array<int|string, mixed>  $entries
     * @return list<array{module: string, name: string, url: string, icon?: string}>
     */
    public static function sanitize(array $entries): array
    {
        return self::valid($entries, false);
    }

    /**
     * @param  array<int|string, mixed>  $entries
     * @return list<array{module: string, name: string, url: string, icon?: string}>
     */
    private static function valid(array $entries, bool $localhost): array
    {
        $modules = [];
        foreach (array_filter($entries, 'is_array') as $entry) {
            if (self::problem($entry, $localhost) === null && ! isset($modules[$entry['module']])) {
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
        $source = self::fromEnvironment() ? 'EDUKSX_MODULES' : 'eduksx.modules';
        $entries = self::raw();
        if ($entries === null) {
            return ['EDUKSX_MODULES: kein gültiges JSON; erwartet wird eine Liste wie [{"module":"glossary","name":"Glossary","url":"https://glossary.example.ch"}]'];
        }
        $problems = [];
        $seen = [];
        foreach ($entries as $i => $entry) {
            $problem = is_array($entry) ? self::problem($entry, true) : 'kein Eintrag mit module, name und url';
            if ($problem === null && is_array($entry)) {
                if (isset($seen[$entry['module']])) {
                    $problem = "Modul «{$entry['module']}» steht mehrfach";
                }
                $seen[$entry['module']] = true;
            }
            if ($problem !== null) {
                $problems[] = "{$source}.{$i}: {$problem}";
            }
        }

        return $problems;
    }

    /** @return array<int|string, mixed> */
    private static function entries(): array
    {
        return array_filter(self::raw() ?? [], 'is_array');
    }

    /** Ist die Liste über die Umgebung gesetzt? Dann gilt nur sie, auch wenn sie ungültig ist. */
    private static function fromEnvironment(): bool
    {
        $value = config('eduksx.modules_env');

        return is_string($value) && trim($value) !== '';
    }

    /**
     * Einträge, wie sie gesetzt sind; null: Die Angabe in der Umgebung ist nicht lesbar.
     *
     * @return array<int|string, mixed>|null
     */
    private static function raw(): ?array
    {
        if (! self::fromEnvironment()) {
            return (array) config('eduksx.modules', []);
        }
        $list = json_decode((string) config('eduksx.modules_env'), true, 8);

        return is_array($list) && array_is_list($list) ? $list : null;
    }

    /** @param  array<array-key, mixed>  $entry */
    private static function problem(array $entry, bool $localhost): ?string
    {
        $key = $entry['module'] ?? null;
        if (! is_string($key) || preg_match('/^[a-z][a-z0-9]{1,15}$/', $key) !== 1) {
            return 'Modulschlüssel fehlt oder ist ungültig';
        }
        $name = $entry['name'] ?? null;
        if (! is_string($name) || $name === '' || mb_strlen($name) > 100) {
            return 'Name fehlt oder ist länger als 100 Zeichen';
        }
        foreach (['url', 'icon'] as $field) {
            if (($field === 'url' || isset($entry[$field])) && ! self::isAddress($entry[$field] ?? null, $localhost)) {
                return $field.' muss eine https-Adresse sein'.($localhost ? ' (http nur für localhost)' : '');
            }
        }

        return null;
    }

    /** https, ohne Zugangsdaten in der Adresse; http nur mit `$localhost` und nur für genau diesen Rechnernamen. */
    private static function isAddress(mixed $value, bool $localhost): bool
    {
        if (! is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false || parse_url($value, PHP_URL_USER) !== null) {
            return false;
        }

        return str_starts_with($value, 'https://')
            || ($localhost && str_starts_with($value, 'http://') && parse_url($value, PHP_URL_HOST) === 'localhost');
    }

    /**
     * Nur die Felder des Schemas; alles andere (z. B. Rollen) wird nicht weitergegeben.
     *
     * @param  array<array-key, mixed>  $entry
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
