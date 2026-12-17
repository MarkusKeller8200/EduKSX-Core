<?php

namespace EduKSX\Core\Data;

use BackedEnum;
use InvalidArgumentException;

/**
 * Deutsche Beschreibungen zu den englischen Namen (DB-Standard A8, DB-E13). Das Modul legt sie für alle eigenen
 * Tabellen fest, z. B. im AppServiceProvider:
 *
 *     Descriptions::define([
 *         'classes' => [
 *             'table' => ['Klasse eines Schuljahrs', 'Organisation', 'erfasst in «Klassen», Grundlage für VZE'],
 *             'columns' => [
 *                 'name' => 'Klassenname',                                         // Herkunft bei der Tabelle
 *                 'student_count' => ['Schülerzahl', 'Eingabe in «Klassen», für Klassengrösse'],
 *                 'status' => ['Status', 'Ablauf der Erfassung', ClassStatus::class],      // Enum mit label()
 *                 'level' => ['Stufe', 'aus Edulog', ['primary' => 'Primarstufe', 'secondary1' => 'Sekundarstufe I']],
 *             ],
 *         ],
 *     ]);
 *
 * Standardspalten (STANDARD) beschreibt Core; das Modul wiederholt sie nicht. Die Datenklasse je Spalte steht in
 * DataClasses (B2). Der Konformitätstest (assertDescriptionsComplete) meldet Lücken; StrictSchema::comment() schreibt
 * die Texte unter PostgreSQL als COMMENT ON TABLE/COLUMN («Begriff – Herkunft/Verwendung»).
 *
 * @api
 */
final class Descriptions
{
    /** Ab dieser Version des DB-Standards gilt A8 (E5: erst nach Übernahme im Modul). */
    public const SINCE = '1.3';

    /** Feste Beschreibungen der Standardspalten (A8). */
    public const STANDARD = [
        'id' => ['ID', 'Schlüssel der Zeile (A3)'],
        'organization_id' => ['Organisation', 'Verweis auf die Organisation (Plattform-ID, B1)'],
        'created_at' => ['Erstellt am', 'Zeitpunkt der Erfassung'],
        'created_by_id' => ['Erstellt von', 'Verweis auf die erfassende Person'],
        'updated_at' => ['Geändert am', 'Zeitpunkt der letzten Änderung'],
        'updated_by_id' => ['Geändert von', 'Verweis auf die ändernde Person'],
        'lock_version' => ['Bearbeitungsstand', 'Zähler für gleichzeitige Bearbeitung (A6)'],
        'deleted_at' => ['Gelöscht am', 'Papierkorb: vorläufig gelöscht (B3)'],
        'deleted_by_id' => ['Gelöscht von', 'Verweis auf die löschende Person (B3)'],
        'event_id' => ['Ereignis-ID', 'modulübergreifend eindeutig (UUID, E4)'],
    ];

    /** @var array<string, array{table: array{0: string, 1: string, 2: string}, columns: array<string, array{term: string, usage: string, values: array<string, string>}>}> */
    private static array $map = [];

    /**
     * Beschreibungen festlegen bzw. ergänzen.
     *
     * @param  array<string, array{table?: array{0: string, 1: string, 2?: string}, columns?: array<string, string|array<int, mixed>>}>  $map
     */
    public static function define(array $map): void
    {
        foreach ($map as $table => $definition) {
            if (isset($definition['table'])) {
                [$short, $scope] = $definition['table'];
                self::$map[$table]['table'] = [$short, $scope, (string) ($definition['table'][2] ?? '')];
            }
            foreach ($definition['columns'] ?? [] as $column => $value) {
                self::$map[$table]['columns'][$column] = self::parse($table, $column, $value);
            }
        }
    }

    /** Nur für Tests: zurück auf die Tabellen von Core. */
    public static function reset(): void
    {
        self::$map = [];
    }

    /** @return array{0: string, 1: string, 2: string}|null Kurzbeschreibung, Geltungsbereich, Herkunft/Verwendung */
    public static function table(string $table): ?array
    {
        return self::$map[$table]['table'] ?? CoreDescriptions::TABLES[$table] ?? null;
    }

    /** @return array{term: string, usage: string, values: array<string, string>}|null */
    public static function column(string $table, string $column): ?array
    {
        if (isset(self::$map[$table]['columns'][$column])) {
            return self::$map[$table]['columns'][$column];
        }
        if (isset(CoreDescriptions::COLUMNS[$table][$column])) {
            return self::parse($table, $column, CoreDescriptions::COLUMNS[$table][$column]);
        }
        if (isset(self::STANDARD[$column])) {
            return ['term' => self::STANDARD[$column][0], 'usage' => self::STANDARD[$column][1], 'values' => []];
        }

        return null;
    }

    /**
     * @param  string|array<int, mixed>  $value  Begriff | [Begriff, Herkunft/Verwendung, Werte (Enum-Klasse oder Wert → Label)]
     * @return array{term: string, usage: string, values: array<string, string>}
     */
    private static function parse(string $table, string $column, string|array $value): array
    {
        $parts = is_array($value) ? array_values($value) : [$value];
        $term = $parts[0] ?? null;
        if (! is_string($term) || trim($term) === '') {
            throw new InvalidArgumentException("Beschreibung von «{$table}.{$column}»: Begriff fehlt.");
        }

        return ['term' => $term, 'usage' => (string) ($parts[1] ?? ''), 'values' => self::values($parts[2] ?? null)];
    }

    /**
     * Lücken einer Tabelle nach A8 (leer = vollständig).
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    public static function problems(string $table, array $columns): array
    {
        $problems = [];
        $description = self::table($table);
        if ($description === null) {
            $problems[] = "Tabelle «{$table}»: deutsche Beschreibung fehlt (Descriptions::define, A8).";
        } elseif (trim($description[0]) === '' || trim($description[1]) === '') {
            $problems[] = "Tabelle «{$table}»: Kurzbeschreibung und Geltungsbereich sind Pflicht (A8).";
        }
        $tableUsage = $description !== null ? trim($description[2]) : '';
        foreach ($columns as $column) {
            $info = self::column($table, $column);
            if ($info === null) {
                $problems[] = "Spalte «{$table}.{$column}»: deutscher Begriff fehlt (A8).";
            } elseif (trim($info['usage']) === '' && $tableUsage === '') {
                $problems[] = "Spalte «{$table}.{$column}»: Herkunft bzw. Verwendung fehlt (bei Spalte oder Tabelle, A8).";
            }
            foreach ($info['values'] ?? [] as $value => $label) {
                if (trim($label) === '') {
                    $problems[] = "Wert «{$value}» von «{$table}.{$column}»: deutsches Label fehlt (A8).";
                }
            }
        }

        return $problems;
    }

    /** Kommentar für PostgreSQL: «Begriff – Herkunft/Verwendung». */
    public static function comment(string $table, ?string $column = null): ?string
    {
        if ($column === null) {
            $description = self::table($table);

            return $description !== null ? implode(' – ', array_filter($description, fn (string $part): bool => $part !== '')) : null;
        }
        $info = self::column($table, $column);

        return $info !== null ? implode(' – ', array_filter([$info['term'], $info['usage']], fn (string $part): bool => $part !== '')) : null;
    }

    /** @return array<string, string> */
    private static function values(mixed $values): array
    {
        if (is_string($values) && enum_exists($values) && is_subclass_of($values, BackedEnum::class)) {
            $labels = [];
            foreach ($values::cases() as $case) {
                $labels[(string) $case->value] = method_exists($case, 'label') ? (string) $case->label() : '';
            }

            return $labels;
        }

        return is_array($values) ? array_map('strval', $values) : [];
    }
}
