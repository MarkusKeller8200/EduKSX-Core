<?php

namespace EduKSX\Core\Database;

use Closure;
use EduKSX\Core\Data\Descriptions;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Tabellen nach dem DB-Standard (A4; Herkunft: EduKSX-Glossary #266): SQLite als STRICT-Tabelle mit CHECK-Regeln in der ersten Migration,
 * PostgreSQL mit denselben CHECK-Regeln als benannte Constraints. Die Spalten beschreibt wie gewohnt Schema::create;
 * für SQLite wird das CREATE TABLE auf die STRICT-Typen (INTEGER, REAL, TEXT, BLOB) abgebildet.
 *
 * Datenbankspezifische Umsetzung gebündelt hier (A5): `if ($driver === 'pgsql')` nur in diesem Helfer.
 *
 * @api
 */
final class StrictSchema
{
    /** Laravel-Typen in SQLite → STRICT-Typ. */
    private const SQLITE_TYPES = [
        'varchar' => 'TEXT', 'text' => 'TEXT', 'datetime' => 'TEXT', 'date' => 'TEXT', 'time' => 'TEXT',
        'tinyint(1)' => 'INTEGER', 'tinyint' => 'INTEGER', 'integer' => 'INTEGER', 'numeric' => 'TEXT',
        'float' => 'REAL', 'double' => 'REAL', 'blob' => 'BLOB',
    ];

    /**
     * Eben angelegte (leere) Tabelle härten: SQLite als STRICT neu aufbauen (mit ihren Indizes), CHECK-Regeln setzen;
     * PostgreSQL erhält die CHECK-Regeln als Constraints. Die Tabelle selbst legt die Migration mit Schema::create an
     * (so lesen auch Larastan und Werkzeuge das Schema).
     *
     * @param  array<string, string>  $checks  Name der Regel → SQL-Ausdruck
     */
    public static function harden(string $table, array $checks = []): void
    {
        /** @var Connection $db */
        $db = Schema::getConnection();
        if ($db->getDriverName() !== 'sqlite') {
            foreach ($checks as $name => $expression) {
                if (self::isBooleanCheck($expression)) {
                    continue;   // PostgreSQL: boolean ist ein eigener Typ, 0/1-Regel entfällt
                }
                $db->statement("alter table \"{$table}\" add constraint \"{$name}\" check ({$expression})");
            }

            return;
        }
        if ($db->table($table)->exists()) {
            throw new RuntimeException("Tabelle {$table} ist nicht leer – STRICT nur direkt nach dem Anlegen.");
        }
        $create = (string) $db->scalar("select sql from sqlite_master where type = 'table' and name = ?", [$table]);
        /** @var list<object{sql: string}> $indexes */
        $indexes = $db->select("select sql from sqlite_master where type = 'index' and tbl_name = ? and sql is not null", [$table]);
        $db->statement("drop table \"{$table}\"");
        $db->statement(self::strictSql($create, $checks));
        foreach ($indexes as $index) {
            $db->statement($index->sql);
        }
    }

    /**
     * Spalten zu einer bestehenden (STRICT-)Tabelle hinzufügen. SQLite: die von Schema::table erzeugten ALTER-
     * Anweisungen auf STRICT-Typen abbilden, CHECK-Regeln je Spalte anhängen (SQLite kennt bei ADD COLUMN nur
     * Spalten-CHECKs); PostgreSQL: Schema::table und benannte Constraints.
     *
     * Nur ADD COLUMN und Indizes: Fremdschlüssel über $references (SQLite: REFERENCES in der Spalte), nie über
     * ->constrained() – Laravel baut dafür die SQLite-Tabelle neu auf, was hier nicht geschehen darf.
     *
     * @param  Closure(Blueprint): void  $columns
     * @param  array<string, array{0: string, 1: string}>  $checks  Spalte → [Name der Regel, SQL-Ausdruck]
     * @param  array<string, array{0: string, 1: string}>  $references  Spalte → [Tabelle, on delete (z. B. «set null»)]
     *
     * @throws RuntimeException bei Anweisungen, die die Tabelle neu aufbauen würden
     */
    public static function addColumns(string $table, Closure $columns, array $checks = [], array $references = []): void
    {
        /** @var Connection $db */
        $db = Schema::getConnection();
        if ($db->getDriverName() !== 'sqlite') {
            Schema::table($table, $columns);
            foreach ($checks as [$name, $expression]) {
                $db->statement("alter table \"{$table}\" add constraint \"{$name}\" check ({$expression})");
            }
            foreach ($references as $column => [$foreign, $onDelete]) {
                $db->statement("alter table \"{$table}\" add constraint \"{$table}_{$column}_foreign\" foreign key (\"{$column}\") references \"{$foreign}\" (\"id\") on delete {$onDelete}");
            }

            return;
        }
        $statements = $db->pretend(fn () => Schema::table($table, $columns));
        foreach ($statements as $statement) {
            if (preg_match('/^(alter table "[^"]+" add column |create (unique )?index )/i', (string) $statement['query']) !== 1) {
                throw new RuntimeException("addColumns({$table}): nur ADD COLUMN und Indizes erlaubt, nicht: ".$statement['query']);
            }
        }
        $types = implode('|', array_map(fn (string $t): string => preg_quote($t, '/'), array_keys(self::SQLITE_TYPES)));
        foreach ($statements as $statement) {
            $sql = (string) $statement['query'];
            if (preg_match('/^alter table "[^"]+" add column "([^"]+)"/i', $sql, $m) === 1) {
                $sql = trim((string) preg_replace_callback(
                    '/("[^"]+" )('.$types.')(?=[ ,)])/i',
                    fn (array $t): string => $t[1].self::SQLITE_TYPES[strtolower($t[2])],
                    $sql.' ',
                ));
                if (isset($checks[$m[1]])) {
                    $sql .= " constraint \"{$checks[$m[1]][0]}\" check ({$checks[$m[1]][1]})";
                }
                if (isset($references[$m[1]])) {
                    $sql .= " references \"{$references[$m[1]][0]}\"(\"id\") on delete {$references[$m[1]][1]}";
                }
            }
            $db->statement($sql, $statement['bindings']);
        }
    }

    /** Regel «Spalte in (0, 1)» für Wahrheitswerte unter SQLite. */
    public static function isBooleanCheck(string $expression): bool
    {
        return preg_match('/^"[^"]+" in \(0, 1\)$/', trim($expression)) === 1;
    }

    /** @param  array<string, string>  $checks */
    public static function strictSql(string $sql, array $checks): string
    {
        $types = implode('|', array_map(fn (string $t): string => preg_quote($t, '/'), array_keys(self::SQLITE_TYPES)));
        $sql = (string) preg_replace_callback(
            '/("[^"]+" )('.$types.')(?=[ ,)])/i',
            fn (array $m): string => $m[1].self::SQLITE_TYPES[strtolower($m[2])],
            $sql,
        );
        $extra = '';
        foreach ($checks as $name => $expression) {
            $extra .= ", constraint \"{$name}\" check ({$expression})";
        }
        $end = strrpos($sql, ')');

        return substr($sql, 0, (int) $end).$extra.') strict';
    }

    /**
     * Deutsche Beschreibungen (DB-Standard A8) als Kommentar in die Datenbank schreiben: PostgreSQL COMMENT ON TABLE
     * bzw. COLUMN im Format «Begriff – Herkunft/Verwendung»; SQLite kennt keine Kommentare (nichts zu tun).
     * Aufruf in der Migration nach Schema::create bzw. nach Descriptions::define.
     */
    public static function comment(string $table): void
    {
        /** @var Connection $db */
        $db = Schema::getConnection();
        if ($db->getDriverName() !== 'pgsql') {
            return;
        }
        $grammar = $db->getQueryGrammar();
        $tableComment = Descriptions::comment($table);
        if ($tableComment !== null) {
            $db->statement('comment on table '.$grammar->wrapTable($table).' is '.$db->getPdo()->quote($tableComment));
        }
        foreach (Schema::getColumnListing($table) as $column) {
            $columnComment = Descriptions::comment($table, $column);
            if ($columnComment !== null) {
                $db->statement('comment on column '.$grammar->wrapTable($table).'.'.$grammar->wrap($column).' is '.$db->getPdo()->quote($columnComment));
            }
        }
    }
}
