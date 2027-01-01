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

    /**
     * Benannte CHECK-Regeln einer bestehenden Tabelle ersetzen oder ergänzen. PostgreSQL: Constraint löschen und neu
     * setzen. SQLite kennt kein ALTER für CHECK: Die Tabelle wird mit derselben Definition (STRICT, Indizes) neu
     * aufgebaut und die Zeilen werden übernommen. Nur für Tabellen, auf die kein Fremdschlüssel zeigt.
     *
     * @param  array<string, string>  $checks  Name der Regel → neuer SQL-Ausdruck (neu oder ersetzt)
     *
     * @throws RuntimeException wenn ein Fremdschlüssel auf die Tabelle zeigt (SQLite)
     */
    public static function replaceChecks(string $table, array $checks): void
    {
        /** @var Connection $db */
        $db = Schema::getConnection();
        if ($db->getDriverName() !== 'sqlite') {
            $db->transaction(function () use ($db, $table, $checks): void {   // eine verletzte Regel: alles bleibt, wie es war
                foreach ($checks as $name => $expression) {
                    $db->statement("alter table \"{$table}\" drop constraint if exists \"{$name}\"");
                    $db->statement("alter table \"{$table}\" add constraint \"{$name}\" check ({$expression})");
                }
            });

            return;
        }
        self::assertRebuildable($db, $table, 'replaceChecks');
        $create = (string) $db->scalar("select sql from sqlite_master where type = 'table' and name = ?", [$table]);
        foreach (array_keys($checks) as $name) {
            $create = self::withoutCheck($create, $name);
        }
        $extra = '';
        foreach ($checks as $name => $expression) {
            $extra .= ", constraint \"{$name}\" check ({$expression})";
        }
        $strict = preg_match('/\)\s*strict\s*$/i', $create) === 1;
        $body = $strict ? (string) preg_replace('/\)\s*strict\s*$/i', '', $create) : substr($create, 0, (int) strrpos($create, ')'));
        self::rebuild($db, $table, $body.$extra.')'.($strict ? ' strict' : ''));
    }

    /**
     * Bestehende Tabelle mit Zeilen nachträglich STRICT machen (#666), wenn {@see harden()} beim Anlegen vergessen ging. Nur SQLite; auf
     * PostgreSQL und bei einer Tabelle, die schon STRICT ist, geschieht nichts. Passt ein Wert nicht zum Typ seiner Spalte, bricht der
     * Schritt ab und die Tabelle bleibt, wie sie war. Nur für Tabellen, auf die kein Fremdschlüssel zeigt.
     *
     * @throws RuntimeException wenn ein Fremdschlüssel, Trigger oder eine View die Tabelle nennt
     */
    public static function makeStrict(string $table): void
    {
        /** @var Connection $db */
        $db = Schema::getConnection();
        if ($db->getDriverName() !== 'sqlite') {
            return;
        }
        $create = (string) $db->scalar("select sql from sqlite_master where type = 'table' and name = ?", [$table]);
        if ($create === '' || preg_match('/\)\s*strict\s*$/i', $create) === 1) {
            return;
        }
        self::assertRebuildable($db, $table, 'makeStrict');
        self::rebuild($db, $table, self::strictSql($create, []));
    }

    /** Ein Neuaufbau würde Trigger und Views verlieren und Fremdschlüssel anderer Tabellen ins Leere zeigen lassen. */
    private static function assertRebuildable(Connection $db, string $table, string $step): void
    {
        if ($db->table('sqlite_master')->where('type', 'trigger')->where('tbl_name', $table)->exists()
            || $db->table('sqlite_master')->where('type', 'view')->where('sql', 'like', '%'.$table.'%')->exists()) {
            throw new RuntimeException("{$step}({$table}): Trigger oder View auf der Tabelle; Neuaufbau würde sie verlieren.");
        }
        foreach ($db->select("select name from sqlite_master where type = 'table' and name <> ?", [$table]) as $other) {
            foreach ($db->select('select "table" from pragma_foreign_key_list(?)', [$other->name]) as $reference) {
                if ($reference->table === $table) {
                    throw new RuntimeException("{$step}({$table}): {$other->name} verweist darauf; Neuaufbau nicht möglich.");
                }
            }
        }
    }

    /** SQLite-Tabelle mit neuer Definition aufbauen, Zeilen und Indizes übernehmen; ein Fehler lässt alles, wie es war. */
    private static function rebuild(Connection $db, string $table, string $create): void
    {
        $temporary = $table.'__neu';
        $sql = (string) preg_replace('/^create table\s+("?)'.preg_quote($table, '/').'\1/i', "create table \"{$temporary}\"", $create);
        /** @var list<object{sql: string}> $indexes */
        $indexes = $db->select("select sql from sqlite_master where type = 'index' and tbl_name = ? and sql is not null", [$table]);
        $columns = implode(', ', array_map(fn (string $c): string => "\"{$c}\"", Schema::getColumnListing($table)));
        $db->transaction(function () use ($db, $sql, $temporary, $table, $columns, $indexes): void {
            $db->statement($sql);
            $db->statement("insert into \"{$temporary}\" ({$columns}) select {$columns} from \"{$table}\"");   // ungültige Zeile: Abbruch, Tabelle bleibt
            $db->statement("drop table \"{$table}\"");
            $db->statement("alter table \"{$temporary}\" rename to \"{$table}\"");
            foreach ($indexes as $index) {
                $db->statement($index->sql);
            }
        });
    }

    /** Eine benannte Regel «constraint "name" check (…)» aus einem CREATE TABLE entfernen (Klammern und Texte beachtet). */
    private static function withoutCheck(string $create, string $name): string
    {
        $start = stripos($create, "constraint \"{$name}\" check");
        if ($start === false) {
            return $create;
        }
        $open = strpos($create, '(', $start);
        if ($open === false) {
            return $create;
        }
        $depth = 0;
        $quoted = false;
        $end = $open;
        for ($i = $open, $n = strlen($create); $i < $n; $i++) {
            $char = $create[$i];
            if ($char === "'") {
                $quoted = ! $quoted;
            } elseif (! $quoted && $char === '(') {
                $depth++;
            } elseif (! $quoted && $char === ')' && --$depth === 0) {
                $end = $i;
                break;
            }
        }
        // vorangehendes Komma (Regel der Tabelle) oder Leerzeichen (Regel einer Spalte) mit entfernen
        $before = rtrim(substr($create, 0, $start));
        if (str_ends_with($before, ',')) {
            $before = substr($before, 0, -1);
        }

        return $before.substr($create, $end + 1);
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
