<?php

namespace EduKSX\Core\Access;

/**
 * Rollen-Rechte-Matrix einer Organisation nach dem Manifest Schema 2 (docs/KONZEPT-ROLLEN.md «Anpassung durch die
 * Schule», R10; Etappe 2c, #157): je Funktionsrolle die Modulrollen und die Rechte, die sie mit der geltenden
 * Zuordnung hat, direkt oder geerbt. Reine Regeln ohne Datenbank und ohne Personen; den Export mit Rechteprüfung
 * und Protokoll macht {@see MatrixExport}.
 *
 *     $zeilen = RoleMatrix::rows($manifest);                    // Manifest der Organisation ({@see RoleMappings::manifest()})
 *     SpreadsheetWriter::csv(RoleMatrix::HEADER, RoleMatrix::table($zeilen));
 *
 * @experimental
 */
final class RoleMatrix
{
    public const DIRECT = 'direct';

    public const INHERITED = 'inherited';

    /** Spalten von {@see table()}. */
    public const HEADER = [
        'Funktionsrolle', 'Grundrolle', 'Zuordnung', 'Modulrollen', 'Recht', 'Bezeichnung', 'Herkunft', 'Schutzklasse',
        'Besonders schützenswert', 'Erhöhter Schutz', 'Freigabe nötig', 'Zweiter Faktor',
    ];

    /**
     * Zeilen der Matrix: jede Funktionsrolle, die im Modul mindestens ein Recht hat.
     *
     * @param  array<array-key, mixed>  $manifest  Manifest der Organisation: `function_roles` ist die geltende Zuordnung, `custom_roles` nennt die eigenen Rollen
     * @param  array<array-key, mixed>  $custom  veröffentlichte Anpassung; bestimmt nur den Zustand der Zuordnung
     * @return list<array{function_role: string, base: string|null, state: string, module_roles: list<string>, abilities: list<array{key: string, label: string, origin: string, protection: string, sensitive: bool, elevated: bool, approval: bool, step_up: bool}>}>
     */
    public static function rows(array $manifest, array $custom = []): array
    {
        $defined = is_array($manifest['abilities'] ?? null) ? $manifest['abilities'] : [];
        $moduleRoles = is_array($manifest['roles'] ?? null) ? $manifest['roles'] : [];
        $mapping = is_array($manifest['function_roles'] ?? null) ? $manifest['function_roles'] : [];
        $own = CustomRole::of($manifest);
        $rows = [];
        foreach ([...RoleCatalog::assignable(), ...array_keys($own)] as $role) {
            $keys = RoleMapping::abilities($manifest, $mapping, $role);
            if ($keys === []) {
                continue;
            }
            $direct = [];
            $roles = [];
            foreach (is_array($mapping[$role] ?? null) ? $mapping[$role] : [] as $moduleRole) {
                if (! is_string($moduleRole)) {
                    continue;
                }
                $roles[] = $moduleRole;
                foreach (is_array($moduleRoles[$moduleRole] ?? null) ? $moduleRoles[$moduleRole] : [] as $key) {
                    $direct[(string) $key] = true;
                }
            }
            $abilities = [];
            foreach ($keys as $key) {
                $ability = is_array($defined[$key] ?? null) ? $defined[$key] : [];
                $abilities[] = [
                    'key' => $key,
                    'label' => is_string($ability['label'] ?? null) ? $ability['label'] : '',
                    'origin' => isset($direct[$key]) ? self::DIRECT : self::INHERITED,
                    'protection' => is_string($ability['protection'] ?? null) ? $ability['protection'] : 'system',
                    'sensitive' => ($ability['sensitive'] ?? true) !== false,
                    'elevated' => ($ability[AccessManifest::ELEVATED] ?? false) === true,
                    'approval' => ($ability['approval'] ?? true) !== false,
                    'step_up' => ($ability['step_up'] ?? true) !== false,
                ];
            }
            $rows[] = [
                'function_role' => $role,
                'base' => CustomRole::base($role, $own),
                'state' => RoleMapping::state($custom, $role),
                'module_roles' => $roles,
                'abilities' => $abilities,
            ];
        }

        return $rows;
    }

    /**
     * Matrix als Tabelle, eine Zeile je Funktionsrolle und Recht, passend zu {@see HEADER}.
     *
     * @param  list<array{function_role: string, base: string|null, state: string, module_roles: list<string>, abilities: list<array{key: string, label: string, origin: string, protection: string, sensitive: bool, elevated: bool, approval: bool, step_up: bool}>}>  $rows
     * @return list<list<string>>
     */
    public static function table(array $rows): array
    {
        $states = [RoleMapping::STANDARD => 'Vorlage', RoleMapping::INDIVIDUAL => 'angepasst', RoleMapping::NONE => 'keine'];
        $yes = fn (bool $value): string => $value ? 'ja' : 'nein';
        $table = [];
        foreach ($rows as $row) {
            foreach ($row['abilities'] as $ability) {
                $table[] = [
                    $row['function_role'], $row['base'] ?? '', $states[$row['state']] ?? $row['state'], implode(', ', $row['module_roles']),
                    $ability['key'], $ability['label'], $ability['origin'] === self::DIRECT ? 'direkt' : 'geerbt', $ability['protection'],
                    $yes($ability['sensitive']), $yes($ability['elevated']), $yes($ability['approval']), $yes($ability['step_up']),
                ];
            }
        }

        return $table;
    }
}
