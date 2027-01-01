<?php

namespace EduKSX\Core\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/**
 * Umzug einer Instanz von SQLite nach PostgreSQL (#596; Herkunft: Registry): kopiert alle Tabellen unverändert, auch verschlüsselte Werte.
 *
 * Die Quelle wird nur gelesen, in einem einzigen Stand. Im Ziel läuft alles in einer Transaktion: leeren, einfügen, Zähler setzen, Anzahlen
 * vergleichen. Scheitert etwas, bleibt das Ziel unverändert. Fremdschlüssel prüft das Ziel währenddessen nicht; die Daten stammen aus einer
 * Datenbank, die sie schon einhielt.
 *
 * @internal `eduksx:datenbank-umziehen`
 */
final class DatabaseMove
{
    /** Nicht kopiert: Stand der Migrationen (muss übereinstimmen) und flüchtige Daten; die Tabellen leert der Umzug mit. */
    public const SKIP = ['migrations', 'sessions', 'cache', 'cache_locks'];

    private const SOURCE = 'eduksx_move_source';

    /** Zeilen je Einfügen; klein, weil eine Zeile eine ganze Datei enthalten kann. */
    private const BATCH = 25;

    public function __construct(private readonly Connection $source, private readonly Connection $target) {}

    /** Verbindung zur SQLite-Datei, die nur lesen kann. */
    public static function source(string $path): Connection
    {
        config(['database.connections.'.self::SOURCE => [
            'driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => false,
            'options' => [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY],
        ]]);
        DB::purge(self::SOURCE);

        return DB::connection(self::SOURCE);
    }

    /**
     * Passen Quelle und Ziel zusammen, und darf die Rolle umziehen? Schreibt nichts.
     *
     * @return array<string, int> Tabelle → Zeilen der Quelle
     *
     * @throws MoveAborted
     */
    public function check(): array
    {
        return $this->guarded(function (): array {
            $this->checkRole();

            return array_map(fn (array $spec): int => $spec['rows'], $this->plan());
        });
    }

    /**
     * Tabellen des Ziels, die zeigen, dass dort schon jemand arbeitet.
     *
     * @param  list<string>  $tables
     */
    public function inUse(array $tables): bool
    {
        foreach ($tables as $table) {
            if ($this->target->getSchemaBuilder()->hasTable($table) && $this->target->table($table)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, int> Tabelle → kopierte Zeilen
     *
     * @throws MoveAborted das Ziel ist dann unverändert
     */
    public function run(): array
    {
        return $this->guarded(fn (): array => $this->target->transaction(function (): array {
            $version = $this->sourceVersion();
            $this->source->beginTransaction();   // ein Stand, auch wenn jemand gleichzeitig schreibt
            try {
                $this->checkRole();
                $plan = $this->plan();
                $this->empty(array_keys($plan));
                foreach ($plan as $table => $spec) {
                    try {
                        $this->copy($table, $spec);
                    } catch (MoveAborted $e) {
                        throw $e;
                    } catch (Throwable $e) {
                        throw new MoveAborted("Tabelle «{$table}»: ".self::code($e));
                    }
                }

            } finally {
                $this->source->rollBack();
            }
            if ($this->sourceVersion() !== $version) {
                throw new MoveAborted('In die bisherige Datenbank wurde während des Umzugs geschrieben. Die bisherige Instanz zuerst anhalten (php artisan down, Warteschlange und Zeitplan stoppen).');
            }

            return array_map(fn (array $spec): int => $spec['rows'], $plan);
        }));
    }

    /** Zähler von SQLite: Er ändert sich, sobald eine andere Verbindung in die Datei schreibt. */
    private function sourceVersion(): int
    {
        return (int) $this->source->scalar('PRAGMA data_version');
    }

    /**
     * @return array<string, array{rows: int, booleans: list<string>, binaries: list<string>, serials: list<string>}>
     */
    private function plan(): array
    {
        $migrations = fn (Connection $db): array => $db->getSchemaBuilder()->hasTable('migrations') ? $db->table('migrations')->orderBy('migration')->pluck('migration')->all() : [];
        $expected = $migrations($this->source);
        if ($expected === [] || $expected !== $migrations($this->target)) {
            throw new MoveAborted('Quelle und Ziel stehen nicht auf demselben Stand der Migrationen. Zuerst beide auf dieselbe Version bringen.');
        }
        $plan = [];
        foreach ($this->source->getSchemaBuilder()->getTables() as $info) {
            $table = (string) $info['name'];
            if (in_array($table, self::SKIP, true) || str_starts_with($table, 'sqlite_')) {
                continue;
            }
            if (! $this->target->getSchemaBuilder()->hasTable($table)) {
                throw new MoveAborted("Tabelle «{$table}» fehlt im Ziel.");
            }
            $types = $serials = [];
            foreach ($this->target->getSchemaBuilder()->getColumns($table) as $column) {
                $types[(string) $column['name']] = strtolower((string) $column['type_name']);
                if ((bool) $column['auto_increment']) {
                    $serials[] = (string) $column['name'];
                }
            }
            $columns = $this->source->getSchemaBuilder()->getColumnListing($table);
            $missing = array_values(array_diff($columns, array_keys($types)));
            if ($missing !== []) {
                throw new MoveAborted("Tabelle «{$table}»: Spalten fehlen im Ziel (".implode(', ', $missing).').');
            }
            $plan[$table] = [
                'rows' => $this->source->table($table)->count(),
                'booleans' => array_values(array_filter($columns, fn (string $column): bool => $types[$column] === 'bool')),
                'binaries' => array_values(array_filter($columns, fn (string $column): bool => $types[$column] === 'bytea')),
                'serials' => array_values(array_intersect($serials, $columns)),
            ];
        }
        ksort($plan);

        return $plan;
    }

    /** Darf die Rolle die Prüfung der Fremdschlüssel aussetzen und jede Zeile schreiben? Vor dem ersten Schreiben, auch im Probelauf. */
    private function checkRole(): void
    {
        if (! $this->postgres()) {
            return;
        }
        $role = $this->target->selectOne("SELECT r.rolsuper OR has_parameter_privilege(current_user, 'session_replication_role', 'SET') AS may, r.rolsuper OR r.rolbypassrls AS bypasses,
            EXISTS (SELECT 1 FROM pg_class c WHERE c.relrowsecurity AND c.relnamespace = current_schema()::regnamespace) AS isolated FROM pg_roles r WHERE r.rolname = current_user");
        if (! is_object($role) || ! (bool) ($role->may ?? false)) {
            throw new MoveAborted('Die Rolle darf die Prüfung der Fremdschlüssel nicht aussetzen. Als postgres befristet geben: GRANT SET ON PARAMETER session_replication_role TO <rolle>; nach dem Umzug wieder entziehen.');
        }
        if ((bool) ($role->isolated ?? false) && ! (bool) ($role->bypasses ?? false)) {
            throw new MoveAborted('Tabellen sind nach Organisationen getrennt: mit --verbindung den Zugang «…_platform_migrate» angeben.');
        }
    }

    /** @param  list<string>  $tables */
    private function empty(array $tables): void
    {
        $schema = $this->target->getSchemaBuilder();
        $tables = [...$tables, ...array_filter(array_diff(self::SKIP, ['migrations']), fn (string $table): bool => $schema->hasTable($table))];
        if ($this->postgres()) {
            $this->target->statement("SET LOCAL session_replication_role = 'replica'");
            $this->target->statement('TRUNCATE TABLE '.implode(', ', array_map($this->target->getQueryGrammar()->wrapTable(...), $tables)).' RESTART IDENTITY CASCADE');

            return;
        }
        $this->target->statement('PRAGMA defer_foreign_keys = ON');
        foreach ($tables as $table) {
            $this->target->table($table)->delete();
        }
    }

    /** @param  array{rows: int, booleans: list<string>, binaries: list<string>, serials: list<string>}  $spec */
    private function copy(string $table, array $spec): void
    {
        $batch = [];
        foreach ($this->source->table($table)->cursor() as $row) {
            $values = (array) $row;
            foreach ($spec['booleans'] as $column) {
                $values[$column] = $values[$column] === null ? null : (((int) $values[$column]) === 1 ? 'true' : 'false');
            }
            foreach ($spec['binaries'] as $column) {
                $values[$column] = $values[$column] === null ? null : '\\x'.bin2hex((string) $values[$column]);   // als Text im Hex-Format, sonst scheitern Bytes ausserhalb von UTF-8
            }
            $batch[] = $values;
            if (count($batch) >= self::BATCH) {
                $this->target->table($table)->insert($batch);
                $batch = [];
            }
        }
        $this->target->table($table)->insert($batch);
        foreach ($this->postgres() ? $spec['serials'] : [] as $column) {
            $wrapped = $this->target->getQueryGrammar()->wrap($column);
            $this->target->statement('SELECT setval(pg_get_serial_sequence(?, ?), COALESCE(MAX('.$wrapped.'), 1), MAX('.$wrapped.') IS NOT NULL) FROM '.$this->target->getQueryGrammar()->wrapTable($table), [$table, $column]);
        }
        if ($this->target->table($table)->count() !== $spec['rows']) {
            throw new MoveAborted("Tabelle «{$table}»: Die Anzahl stimmt nicht.");
        }
    }

    private function postgres(): bool
    {
        return $this->target->getDriverName() === 'pgsql';
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function guarded(\Closure $work): mixed
    {
        try {
            return $work();
        } catch (MoveAborted $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new MoveAborted(self::code($e));
        }
    }

    /** Klasse und Code genügen für die Suche; die Meldung der Datenbank enthält Werte. */
    private static function code(Throwable $e): string
    {
        return class_basename($e).($e instanceof QueryException ? ', SQLSTATE '.preg_replace('/[^0-9A-Za-z]/', '', (string) $e->getCode()) : '');
    }
}
