<?php

namespace EduKSX\Core\Admin;

use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Data\Descriptions;
use EduKSX\Core\Database\TableKinds;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Datenbankschema für die Seite der Entwickler (Architektur KONZEPT-ADMINSEITEN D2, #605): Tabellen, Spalten, Schlüssel, Verweise und
 * Beschreibungen ({@see Descriptions}), aus der Datenbank gelesen, für SQLite und PostgreSQL; dazu ein Diagramm (Mermaid) und ein
 * SQL-Script nur mit der Struktur.
 *
 * - Nie Inhalte, nie eine Anzahl Zeilen (ADS5). Gelesen wird nur das eigene Schema (ADS12).
 * - Eine Vorgabe erscheint nur, wenn sie nichts verrät: Zahlen, Wahrheitswerte, Zeitpunkt, erzeugte IDs, leerer Text und Werte, die
 *   das Modul für die Spalte beschrieben hat. Sonst steht nur, dass es eine gibt.
 * - Öffentlich sind nur Tabellen, die das Modul unter `eduksx.admin_pages.pages.schema.public_tables` einzeln nennt. Tabellen des Core
 *   und des Frameworks sowie Tabellen für Konten, Anmeldung, Rechte, Protokolle und Token lassen sich nicht freigeben
 *   ({@see problems()}, der Start hält an). Ein Verweis auf eine nicht öffentliche Tabelle bleibt in der öffentlichen Fassung weg.
 *
 * @experimental
 *
 * @phpstan-type Column array{name: string, type: string, nullable: bool, generated: bool, default: string|null, default_hidden: bool, key: string|null, references: string|null, description: string|null}
 * @phpstan-type Table array{name: string, description: string|null, columns: list<Column>, primary: list<string>, indexes: list<array{name: string, columns: list<string>, unique: bool}>, foreign_keys: list<array{columns: list<string>, table: string, references: list<string>, on_delete: string|null, on_update: string|null}>}
 */
final class DatabaseSchema
{
    /** Namen, die nie öffentlich werden: Konten, Anmeldung, Rechte, Protokolle, Token. */
    private const NEVER_PUBLIC = '/(^|_)(users?|accounts?|members?|memberships?|invitations?|identit(y|ies)|logins?|auth|passkeys?|passwords?|factors?|mfa|totp|sessions?|tokens?|secrets?|keys?|credentials?|roles?|permissions?|abilit(y|ies)|access|grants?|audits?|logs?|protocols?|events?)(_|$)/';

    /**
     * Daten der Seite.
     *
     * @return array{driver: string, tables: list<Table>, mermaid: string, sql: string}
     */
    public static function toArray(bool $public = false): array
    {
        $tables = self::tables($public);

        return ['driver' => DB::getDriverName(), 'tables' => $tables, 'mermaid' => self::mermaid($tables), 'sql' => self::sql($tables)];
    }

    /**
     * @return list<Table>
     */
    public static function tables(bool $public = false): array
    {
        $current = Schema::getCurrentSchemaName();
        $names = [];
        foreach (Schema::getTables() as $table) {
            $name = (string) $table['name'];
            if (! str_starts_with($name, 'sqlite_') && ($current === null || ($table['schema'] ?? null) === $current)) {
                $names[] = $name;
            }
        }
        if ($public) {
            $names = array_values(array_intersect($names, self::published()));
        }
        sort($names);

        return array_map(fn (string $name): array => self::table($name, $current, $public ? $names : null), $names);
    }

    /** @return list<string> öffentlich freigegebene Tabellen, ohne jene, die nie öffentlich werden */
    public static function published(): array
    {
        return array_values(array_filter(self::requested(), fn (string $table): bool => ! self::reserved($table)));
    }

    /**
     * Freigaben, die nicht zulässig sind.
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        return array_map(
            fn (string $table): string => "Seite «schema»: Die Tabelle «{$table}» lässt sich nicht veröffentlichen (Konten, Anmeldung, Rechte, Protokolle, Token, Tabellen des Core; ADS12).",
            array_values(array_filter(self::requested(), self::reserved(...))),
        );
    }

    /** @return list<string> */
    private static function requested(): array
    {
        return array_values(array_filter((array) config('eduksx.admin_pages.pages.schema.public_tables', []), is_string(...)));
    }

    private static function reserved(string $table): bool
    {
        return in_array($table, [...DataClasses::FRAMEWORK, ...TableKinds::CORE], true) || isset(TableKinds::CORE_KINDS[$table])
            || preg_match(self::NEVER_PUBLIC, $table) === 1;
    }

    /**
     * @param  list<string>|null  $visible  nur diese Ziele von Verweisen nennen; null = alle im eigenen Schema
     * @return Table
     */
    private static function table(string $name, ?string $schema, ?array $visible): array
    {
        $qualified = $schema !== null ? $schema.'.'.$name : $name;
        $primary = [];
        $indexes = [];
        $unique = [];
        foreach (Schema::getIndexes($qualified) as $index) {
            $columns = array_values(array_filter(array_map(strval(...), (array) $index['columns']), fn (string $c): bool => $c !== ''));
            if ($index['primary']) {
                $primary = $columns;
            } elseif ($columns !== []) {
                $indexes[] = ['name' => (string) $index['name'], 'columns' => $columns, 'unique' => (bool) $index['unique']];
                if ($index['unique'] && count($columns) === 1) {
                    $unique[$columns[0]] = true;
                }
            }
        }
        usort($indexes, fn (array $a, array $b): int => $a['name'] <=> $b['name']);
        $foreign = [];
        $references = [];
        foreach (Schema::getForeignKeys($qualified) as $key) {
            $target = (string) $key['foreign_table'];
            if (($schema !== null && ($key['foreign_schema'] ?? $schema) !== $schema) || ($visible !== null && ! in_array($target, $visible, true))) {
                continue;
            }
            $columns = array_map(strval(...), $key['columns']);
            $targets = array_map(strval(...), $key['foreign_columns']);
            $foreign[] = ['columns' => $columns, 'table' => $target, 'references' => $targets, 'on_delete' => self::action($key['on_delete'] ?? null), 'on_update' => self::action($key['on_update'] ?? null)];
            foreach ($columns as $i => $column) {
                $references[$column] = $target.'.'.($targets[$i] ?? 'id');
            }
        }
        usort($foreign, fn (array $a, array $b): int => $a['columns'] <=> $b['columns']);
        $out = [];
        foreach (Schema::getColumns($qualified) as $column) {
            $columnName = (string) $column['name'];
            [$default, $hidden] = self::defaultOf($name, $columnName, $column['default'], $column['auto_increment']);
            $out[] = [
                'name' => $columnName, 'type' => (string) $column['type'], 'nullable' => (bool) $column['nullable'], 'generated' => $column['auto_increment'], 'default' => $default, 'default_hidden' => $hidden,
                'key' => in_array($columnName, $primary, true) ? 'PK' : (isset($references[$columnName]) ? 'FK' : (isset($unique[$columnName]) ? 'UK' : null)),
                'references' => $references[$columnName] ?? null, 'description' => Descriptions::comment($name, $columnName),
            ];
        }

        return ['name' => $name, 'description' => Descriptions::comment($name), 'columns' => $out, 'primary' => $primary, 'indexes' => $indexes, 'foreign_keys' => $foreign];
    }

    /** @return array{string|null, bool} Vorgabe als SQL und ob es eine gibt, die verborgen bleibt */
    private static function defaultOf(string $table, string $column, mixed $default, bool $generated): array
    {
        if ($default === null || $generated || preg_match('/^null(::|$)/i', (string) $default) === 1) {
            return [null, false];
        }
        // PostgreSQL ergänzt den Typ: 'neu'::character varying
        $plain = trim((string) preg_replace('/::[a-z][a-z0-9_ ]*(\(\d+(,\d+)?\))?(\[\])?$/i', '', trim((string) $default)));
        if (preg_match("/^(-?\d+(\.\d+)?|'-?\d+(\.\d+)?'|true|false|''|current_timestamp|\(?now\(\)\)?|gen_random_uuid\(\)|uuidv7\(\))$/i", $plain) === 1) {
            return [$plain, false];
        }
        $text = preg_match("/^'([^']*)'$/", $plain, $m) === 1 ? $m[1] : null;

        return $text !== null && array_key_exists($text, Descriptions::column($table, $column)['values'] ?? []) ? [$plain, false] : [null, true];
    }

    private static function action(mixed $action): ?string
    {
        $action = is_string($action) ? strtolower($action) : '';

        return in_array($action, ['cascade', 'set null', 'restrict', 'set default'], true) ? $action : null;
    }

    /**
     * ER-Diagramm für Mermaid.
     *
     * @param  list<Table>  $tables
     */
    private static function mermaid(array $tables): string
    {
        $lines = ['erDiagram'];
        foreach ($tables as $table) {
            $lines[] = '    '.$table['name'].' {';
            foreach ($table['columns'] as $column) {
                $lines[] = '        '.(preg_replace('/[^A-Za-z0-9_]+/', '_', $column['type']) ?: 'text').' '.$column['name'].($column['key'] !== null ? ' '.$column['key'] : '');
            }
            $lines[] = '    }';
        }
        foreach ($tables as $table) {
            foreach ($table['foreign_keys'] as $key) {
                $lines[] = '    '.$key['table'].' ||--o{ '.$table['name'].' : "'.implode(', ', $key['columns']).'"';
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * SQL-Script aus denselben Angaben wie die Tabelle, nie aus dem gespeicherten Text der Datenbank: Der enthielte auch verborgene
     * Vorgaben und Werte in Prüfregeln.
     *
     * @param  list<Table>  $tables
     */
    private static function sql(array $tables): string
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $quote = fn (string $name): string => '"'.str_replace('"', '""', $name).'"';
        $list = fn (array $names): string => implode(', ', array_map($quote, $names));
        $reference = fn (array $key): string => 'foreign key ('.$list($key['columns']).') references '.$quote($key['table']).' ('.$list($key['references']).')'
            .($key['on_delete'] !== null ? ' on delete '.$key['on_delete'] : '').($key['on_update'] !== null ? ' on update '.$key['on_update'] : '');
        $out = ['-- Nur Struktur, keine Daten. Prüfregeln (check), Trigger und Richtlinien fehlen.', ''];
        $later = [];
        foreach ($tables as $table) {
            $lines = [];
            $inline = false;   // SQLite: Eine erzeugte ID ist nur direkt an der Spalte ein Primärschlüssel mit autoincrement
            foreach ($table['columns'] as $column) {
                $own = $column['generated'] && $table['primary'] === [$column['name']];
                $inline = $inline || ($sqlite && $own);
                // PostgreSQL führt eine erzeugte ID als Zahl mit eigener Folge; im Script steht dafür der Typ «serial»
                $type = ! $sqlite && $column['generated'] ? ['smallint' => 'smallserial', 'bigint' => 'bigserial'][$column['type']] ?? 'serial' : $column['type'];
                $lines[] = $quote($column['name']).' '.$type.($column['nullable'] ? '' : ' not null').($sqlite && $own ? ' primary key autoincrement' : '').($column['default'] !== null ? ' default '.$column['default'] : '')
                    .($column['default_hidden'] ? ' /* Vorgabe verborgen */' : '');
            }
            if ($table['primary'] !== [] && ! $inline) {
                $lines[] = 'primary key ('.$list($table['primary']).')';
            }
            foreach ($table['foreign_keys'] as $key) {
                if ($sqlite) {
                    $lines[] = $reference($key);
                } else {
                    $later[] = 'alter table '.$quote($table['name']).' add '.$reference($key).';';   // die Zieltabelle folgt vielleicht erst
                }
            }
            $out[] = 'create table '.$quote($table['name'])." (\n    ".implode(",\n    ", $lines)."\n);";
            foreach ($table['indexes'] as $index) {
                $out[] = 'create '.($index['unique'] ? 'unique ' : '').'index '.$quote($index['name']).' on '.$quote($table['name']).' ('.$list($index['columns']).');';
            }
            $out[] = '';
        }

        return implode("\n", [...$out, ...$later])."\n";
    }
}
