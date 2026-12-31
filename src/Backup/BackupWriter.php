<?php

namespace EduKSX\Core\Backup;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Verschlüsselter Dump der Datenbank (KONZEPT-DATENSICHERUNG SI3, SI5, SI6, SI18, SI19; #278).
 *
 * - SQLite und PostgreSQL, Tabelle für Tabelle als JSON Lines ({@see BackupArchive}), gepackt und mit dem
 *   öffentlichen Schlüssel des Betriebs verschlüsselt ({@see BackupCipher}), streamend.
 * - Ein konsistenter Schnappschuss je Datenbank: PostgreSQL in einer Lesetransaktion `REPEATABLE READ, READ ONLY`,
 *   SQLite aus einer Kopie mit `VACUUM INTO`. Die Kopie ist der einzige Zwischenstand im Klartext: Ordner 0700,
 *   Datei 0600, gelöscht auch im Fehlerfall ({@see BackupStore::workDirectory()}).
 * - Ohne gültigen Schlüssel, ohne Sicherheitsprotokoll oder in einer Umgebung ausserhalb der Erlaubnisliste
 *   (`eduksx.backups.environments`) entsteht keine Sicherung ({@see BackupRefused}).
 * - Daneben ein Manifest (§4.2) ohne Akteur, Grund und Namen; der Akteur steht nur im Sicherheitsprotokoll
 *   (`backup.created`, auch abgelehnte und gescheiterte Versuche).
 * - Dateien ausserhalb der Datenbank sind nie im Dump (SI19); das Manifest vermerkt es.
 *
 * @experimental
 */
final class BackupWriter
{
    public const TRIGGERS = ['manual', 'pre_update', 'scheduled', 'pre_restore'];

    /** Grund bzw. Geschäftsnummer: kurz, ohne Adressen und Namen mit Leerzeichen-Folgen (SI12). */
    public const REASON_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9 ._\/:#-]{0,79}$/';

    private const CURSOR = 'eduksx_backup_cursor';

    private const FETCH = 1000;

    /**
     * Sicherung erstellen.
     *
     * @return array<string, mixed> Manifest
     */
    public static function create(string $trigger, Actor $actor, ?string $reason = null, ?string $connection = null): array
    {
        if (! in_array($trigger, self::TRIGGERS, true)) {
            throw new InvalidArgumentException("Unbekannter Auslöser «{$trigger}». Erlaubt: ".implode(', ', self::TRIGGERS));
        }
        if ($reason !== null && (preg_match(self::REASON_PATTERN, $reason) !== 1 || str_contains($reason, '@'))) {
            throw new InvalidArgumentException('Grund: Geschäftsnummer oder kurzer Text (höchstens 80 Zeichen, Buchstaben, Ziffern, . _ / : # -), keine Personendaten.');
        }
        if (! SecurityLog::installed()) {
            throw new BackupRefused('Ohne Sicherheitsprotokoll keine Sicherung (vendor:publish --tag=eduksx-security-migrations).', 'security_log');
        }
        $id = (string) Str::uuid7();
        $target = ['type' => 'backup', 'id' => $id];
        $connection ??= self::connectionName('connection');

        /** @var Connection $db */
        $db = DB::connection($connection);
        try {
            $stage = self::stage();
            if (! in_array($stage, (array) config('eduksx.backups.environments', ['dev', 'test', 'prod']), true)) {
                throw new BackupRefused('In dieser Umgebung entsteht keine Sicherung (eduksx.backups.environments).', 'environment');
            }
            if (! in_array($db->getDriverName(), ['sqlite', 'pgsql'], true)) {
                throw new BackupRefused('Sicherungen gibt es nur für SQLite und PostgreSQL.', 'database');
            }
            // in einer offenen Transaktion gäbe es keinen konsistenten Schnappschuss (SI6); nur die Tests des Core laufen so
            if ($db->transactionLevel() > 0 && ! app()->runningUnitTests()) {
                throw new BackupRefused('Keine Sicherung innerhalb einer offenen Transaktion.', 'transaction');
            }
            if (RowSecurity::restricted($connection)) {
                // sonst fehlten Zeilen, ohne dass es jemand merkt (#566)
                throw new BackupRefused('Dieser Datenbankzugang sieht nicht alle Zeilen (Row-Level Security). Für die Sicherung braucht es einen eigenen, nur lesenden Zugang (EDUKSX_BACKUP_CONNECTION, DB-Standard B5).', 'row_security');
            }
            $publicKey = BackupCipher::configuredKey();
        } catch (BackupRefused $e) {
            SecurityLog::step('backup.created', $target, 'denied', null, ['rule' => $e->rule, 'trigger' => $trigger], $reason, $actor);

            throw $e;
        }

        $final = BackupStore::directory().'/'.$id.BackupStore::EXTENSION;
        $partial = $final.BackupStore::PARTIAL;
        $work = BackupStore::workDirectory().'/'.$id;
        $handle = null;
        try {
            BackupStore::ensureDirectory(BackupStore::directory());
            BackupStore::ensureDirectory(BackupStore::workDirectory());
            BackupStore::ensureDirectory($work);
            $handle = fopen($partial, 'xb');
            if ($handle === false) {
                throw new RuntimeException('Sicherung konnte nicht angelegt werden.');
            }
            chmod($partial, 0600);
            $createdAt = CarbonImmutable::now('UTC');
            $cipher = BackupCipher::begin($handle, $publicKey);
            $deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
            if ($deflate === false) {
                throw new RuntimeException('zlib fehlt.');
            }
            $emit = function (string $text) use ($cipher, $deflate): void {
                $cipher->push((string) deflate_add($deflate, $text, ZLIB_NO_FLUSH));
            };
            $emit(BackupArchive::header(['id' => $id, 'created_at' => $createdAt->toIso8601ZuluString(), 'module' => Module::key(), 'database' => $db->getDriverName()]));
            $dump = self::dump($db, $work, $emit);
            $emit(BackupArchive::footer($dump['tables']));
            $cipher->push((string) deflate_add($deflate, '', ZLIB_FINISH));
            $file = $cipher->finish();
            if (! fflush($handle) || ! fclose($handle)) {
                $handle = null;
                throw new RuntimeException('Sicherung konnte nicht geschrieben werden.');
            }
            $handle = null;
            if (! rename($partial, $final)) {
                throw new RuntimeException('Sicherung konnte nicht abgelegt werden.');
            }

            $manifest = [
                'format' => BackupStore::FORMAT,
                'format_version' => 1,
                'id' => $id,
                'created_at' => $createdAt->toIso8601ZuluString(),
                'environment' => $stage,
                'anonymized' => false,
                'module' => Module::key(),
                'module_version' => Module::version(),
                'core_version' => Module::coreVersion(),
                'database' => $db->getDriverName(),
                'migrations' => $dump['migrations'],
                'tables' => $dump['tables'] === [] ? new \stdClass : $dump['tables'],
                'sha256' => $file['sha256'],
                'size' => $file['bytes'],
                'key_id' => BackupCipher::keyId($publicKey),
                'cipher' => 'x25519-sealed+xchacha20poly1305-secretstream',
                'archive' => 'jsonl+gzip',
                'trigger' => $trigger,
                'state' => BackupEntry::PRESENT,
                'expires_at' => $createdAt->addDays(BackupStore::retentionDays())->toIso8601ZuluString(),
                'without_files' => true,
            ];
            BackupStore::saveManifest($manifest);
        } catch (Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            @unlink($partial);
            @unlink($final);
            Log::error('eduksx.backup.failed', ['exception' => $e::class]);
            SecurityLog::step('backup.created', $target, 'failed', null, ['trigger' => $trigger], $reason, $actor);

            throw new RuntimeException('Sicherung fehlgeschlagen; Einzelheiten im Protokoll.', 0, $e);
        } finally {
            BackupStore::remove($work);
        }

        SecurityLog::step('backup.created', $target, 'ok', null, [
            'trigger' => $trigger,
            'tables' => count($dump['tables']),
            'rows' => array_sum($dump['tables']),
            'bytes' => $file['bytes'],
            'key_id' => $manifest['key_id'],
        ], $reason, $actor);

        return $manifest;
    }

    /**
     * Alle Tabellen aus einem konsistenten Schnappschuss schreiben.
     *
     * @param  Closure(string): void  $emit
     * @return array{tables: array<string, int>, migrations: array{count: int, last: string|null, sha256: string}}
     */
    private static function dump(Connection $db, string $work, Closure $emit): array
    {
        if ($db->getDriverName() === 'pgsql') {
            $own = $db->transactionLevel() === 0;
            if ($own) {
                $db->beginTransaction();
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                $db->statement('SET LOCAL row_security = off');   // zweite Sicherung: abbrechen statt Zeilen weglassen
            }
            try {
                $pdo = $db->getPdo();
                $tables = array_values(array_map(fn (mixed $r): string => (string) ((array) $r)['tablename'], $db->select('select tablename from pg_tables where schemaname = current_schema() order by tablename')));

                return self::tables($tables, $emit, function (string $table, Closure $row) use ($pdo): void {
                    $pdo->exec('DECLARE '.self::CURSOR.' NO SCROLL CURSOR FOR SELECT * FROM '.self::quote($table));
                    try {
                        do {
                            $statement = $pdo->query('FETCH FORWARD '.self::FETCH.' FROM '.self::CURSOR);
                            $rows = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_ASSOC);
                            foreach ($rows as $values) {
                                $row($values);
                            }
                        } while (count($rows) === self::FETCH);
                    } finally {
                        try {
                            $pdo->exec('CLOSE '.self::CURSOR);
                        } catch (Throwable) {
                            // nach einem Fehler ist die Transaktion abgebrochen; der ursprüngliche Fehler zählt
                        }
                    }
                });
            } finally {
                if ($own) {
                    $db->rollBack();
                }
            }
        }

        $pdo = self::sqliteSnapshot($db, $work);
        $list = $pdo->query("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name");
        $tables = $list === false ? [] : array_values(array_map('strval', $list->fetchAll(PDO::FETCH_COLUMN)));

        return self::tables($tables, $emit, function (string $table, Closure $row) use ($pdo): void {
            $statement = $pdo->query('SELECT * FROM '.self::quote($table));
            if ($statement === false) {
                throw new RuntimeException('Tabelle nicht lesbar.');
            }
            while (($values = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $row($values);
            }
            $statement->closeCursor();
        });
    }

    /**
     * @param  list<string>  $tables
     * @param  Closure(string): void  $emit
     * @param  Closure(string, Closure(array<string, mixed>): void): void  $each
     * @return array{tables: array<string, int>, migrations: array{count: int, last: string|null, sha256: string}}
     */
    private static function tables(array $tables, Closure $emit, Closure $each): array
    {
        $skip = self::skippedTables();
        $migrationTable = self::migrationTable();
        $counts = [];
        $migrations = [];
        foreach ($tables as $table) {
            if (in_array($table, $skip, true)) {
                continue;
            }
            $count = 0;
            $started = false;
            $each($table, function (array $values) use ($table, $emit, &$count, &$started, &$migrations, $migrationTable): void {
                if (! $started) {
                    $emit(BackupArchive::tableStart($table, array_map('strval', array_keys($values))));
                    $started = true;
                }
                $emit(BackupArchive::row($values));
                if ($table === $migrationTable && is_string($values['migration'] ?? null)) {
                    $migrations[] = $values['migration'];
                }
                $count++;
            });
            if (! $started) {
                $emit(BackupArchive::tableStart($table, []));
            }
            $emit(BackupArchive::tableEnd($table, $count));
            $counts[$table] = $count;
        }
        sort($migrations);

        return ['tables' => $counts, 'migrations' => [
            'count' => count($migrations),
            'last' => $migrations === [] ? null : $migrations[count($migrations) - 1],
            'sha256' => hash('sha256', implode("\n", $migrations)),
        ]];
    }

    /** Konsistente Kopie über VACUUM INTO im Arbeitsordner (Datei 0600); nur in den Tests des Core (offene Transaktion) die Verbindung selbst. */
    private static function sqliteSnapshot(Connection $db, string $work): PDO
    {
        $copy = $work.'/snapshot.sqlite';
        $quoted = "'".str_replace("'", "''", $copy)."'";
        if ($db->transactionLevel() === 0) {
            $db->getPdo()->exec('VACUUM INTO '.$quoted);
        } else {
            // nur in den Tests des Core (Speicher-Datenbank in einer Transaktion): die Verbindung selbst
            return $db->getPdo();
        }
        @chmod($copy, 0600);
        $pdo = new PDO('sqlite:'.$copy);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    /** Name der Tabelle mit den Migrationen (`database.migrations`). */
    public static function migrationTable(): string
    {
        $configured = config('database.migrations');

        return is_array($configured) && is_string($configured['table'] ?? null) ? $configured['table'] : (is_string($configured) ? $configured : 'migrations');
    }

    /**
     * Stand der Migrationen wie im Manifest: Anzahl, letzte und Prüfsumme über die sortierten Namen.
     *
     * @return array{count: int, last: string|null, sha256: string}
     */
    public static function migrationState(Connection $db): array
    {
        $names = [];
        if ($db->getSchemaBuilder()->hasTable(self::migrationTable())) {
            foreach ($db->table(self::migrationTable())->pluck('migration') as $name) {
                $names[] = (string) $name;
            }
        }
        sort($names);

        return [
            'count' => count($names),
            'last' => $names === [] ? null : $names[count($names) - 1],
            'sha256' => hash('sha256', implode("\n", $names)),
        ];
    }

    /**
     * Tabellen, die nie in eine Sicherung gehören: `eduksx.backups.skip_tables` und, wie auch immer sie heissen, die
     * Tabellen für Sitzungen und Cache. Dort liegen Anmeldezustände, die ihre Sitzung nicht überdauern dürfen
     * (KONZEPT-ANMELDUNG §4c AB10, #460).
     *
     * @return list<string>
     */
    public static function skippedTables(): array
    {
        $tables = [...(array) config('eduksx.backups.skip_tables', []), config('session.table')];
        foreach ((array) config('cache.stores', []) as $store) {
            if (is_array($store) && ($store['driver'] ?? null) === 'database') {
                $tables[] = $store['table'] ?? null;
                $tables[] = $store['lock_table'] ?? 'cache_locks';
            }
        }

        return array_values(array_unique(array_filter($tables, fn (mixed $table): bool => is_string($table) && $table !== '')));
    }

    /**
     * Verbindung aus `eduksx.backups` (`connection` zum Lesen, `restore_connection` zum Zurückspielen); null: die der Anwendung.
     *
     * @internal
     */
    public static function connectionName(string $key): ?string
    {
        $name = config('eduksx.backups.'.$key);

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * Herkunftsumgebung für Manifest und Erlaubnisliste (SI18): dev, test, staging, prod. Anders als auf der Systemseite
     * ist «staging» eine eigene Stufe, weil sie nicht zur Entwicklung zählt.
     */
    public static function stage(): string
    {
        if (Module::isProduction()) {
            return 'prod';
        }

        return match ((string) config('app.env')) {
            'staging' => 'staging',
            'test', 'testing' => 'test',
            default => 'dev',
        };
    }

    private static function quote(string $table): string
    {
        return '"'.str_replace('"', '""', $table).'"';
    }
}
