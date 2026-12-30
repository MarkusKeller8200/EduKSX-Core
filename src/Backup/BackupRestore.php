<?php

namespace EduKSX\Core\Backup;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use FilesystemIterator;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SplFileInfo;
use Throwable;

/**
 * Sicherung zurückspielen, nur per Befehl auf dem Server (KONZEPT-DATENSICHERUNG SI1, SI15–SI18; #281).
 *
 * Ablauf: Prüfungen (Schalter, Prüfsumme, Modul, Umgebung, gleicher Migrationsstand, Löschregister, Schlüssel), ganze
 * Datei entschlüsseln und prüfen, Vorher-Sicherung, Wartungsmodus, Tabellen in einer Transaktion ersetzen, danach
 * Löschregister und Löschläufe, erst dann wieder Anfragen. Sicherheitsprotokoll, Halte und Sperrstand ({@see KEEP})
 * kommen im laufenden System nie aus der Sicherung; nur in ein leeres Zielsystem (Umzug) werden sie übernommen.
 *
 * Umzug in ein leeres System nur ausdrücklich ($move): Dann kommen auch die Tabellen aus {@see KEEP} aus der Sicherung;
 * das Zielsystem darf ausser Einträgen `backup.*` im Sicherheitsprotokoll nichts davon enthalten. Den Abgleich des
 * Sperrstands mit Ident und den Löschlauf nach A7a Regel 9 trägt jedes Modul mit {@see after()} ein.
 *
 * Sitzungen und Cache kommen nie zurück, auch nicht aus einer älteren Sicherung. Nach dem Ersetzen enden alle Sitzungen, alle
 * Personen melden sich neu an (KONZEPT-ANMELDUNG §4c AB10, #460). Das kann der Core nur bei Sitzungen in der Datenbank
 * oder in Dateien; sonst sagt es das Ergebnis (`sessions` = `manual`), oder das Modul trägt mit {@see after()} einen Schritt ein.
 * Bietet ein Modul «Angemeldet bleiben» an, leert es dort auch `remember_token`.
 *
 * Scheitert ein Schritt nach dem Ersetzen der Tabellen (Löschregister, Schritte der Module), bleibt der Wartungsmodus
 * an, damit keine wieder aufgelebten Daten ausgeliefert werden.
 *
 * Der private Schlüssel kommt nur als Argument im Arbeitsspeicher an (Befehl: Standardeingabe), nie aus einer Datei
 * oder der Umgebung. PHP kopiert Zeichenketten; vollständig löschen lässt er sich im Speicher nicht.
 *
 * @experimental
 */
final class BackupRestore
{
    /** Tabellen, die im laufenden System nie aus der Sicherung kommen (SI15). */
    public const KEEP = [
        'security_events', 'security_holds', 'security_hold_entries', 'security_hold_requests', 'security_target_ends', 'command_requests',
        'access_states', 'access_state_entries', 'access_ident_transitions', 'access_platform_cutover_marks',
        'ident_reconciliation_marks', 'ident_reconciliation_runs', 'ident_reconciliation_settings',   // Bestandsabgleich (#310)
    ];

    private const CHUNK = 500;

    /** @var array<string, Closure(CarbonImmutable, ?string): void> */
    private static array $after = [];

    /** @var array<string, Closure(CarbonImmutable): ?string> */
    private static array $checks = [];

    /**
     * Weitere Prüfung vor dem Zurückspielen: Erhält den Zeitpunkt der Sicherung und gibt den Grund zurück, warum sie sich
     * nicht zurückspielen lässt, sonst null. Null als Prüfung entfernt sie.
     *
     * @param  (Closure(CarbonImmutable): ?string)|null  $check
     */
    public static function before(string $name, ?Closure $check): void
    {
        if ($check === null) {
            unset(self::$checks[$name]);

            return;
        }
        self::$checks[$name] = $check;
    }

    /**
     * Schritt nach dem Zurückspielen und dem Löschregister, vor der ersten Anfrage (z. B. Löschlauf nach A7a Regel 9,
     * Suchindex neu aufbauen). Erhält den Zeitpunkt der Sicherung und den Namen der Verbindung (mit Row-Level Security sähe die
     * Verbindung der Anwendung nicht alle Zeilen, #566); null entfernt ihn.
     *
     * @param  (Closure(CarbonImmutable, ?string): void)|null  $step
     */
    public static function after(string $name, ?Closure $step): void
    {
        if ($step === null) {
            unset(self::$after[$name]);

            return;
        }
        self::$after[$name] = $step;
    }

    /** Eingetragene Schritte zurücksetzen (Tests). */
    public static function forget(): void
    {
        self::$after = [];
        self::$checks = [];
    }

    /**
     * Sicherung zurückspielen oder mit $dryRun nur prüfen. Ein Probelauf ändert nichts in der Datenbank.
     *
     * @return array{id: string, dry_run: bool, tables: array<string, int>, restored: list<string>, kept: list<string>, pre_backup: string|null, erased: int, sessions: 'ended'|'manual'|null}
     */
    public static function run(string $id, string $keypair, bool $dryRun, Actor $actor, ?string $connection = null, bool $move = false): array
    {
        if (! SecurityLog::installed()) {
            throw new BackupRefused('Ohne Sicherheitsprotokoll kein Zurückspielen.', 'security_log');
        }
        $target = ['type' => 'backup', 'id' => $id];
        $connection ??= BackupWriter::connectionName('restore_connection');
        /** @var Connection $db */
        $db = DB::connection($connection);

        try {
            [$manifest, $file, $createdAt] = self::check($id, $keypair, $db);
            try {
                $verified = BackupArchive::read($file, $keypair, function (): void {});
            } catch (Throwable) {
                throw new BackupRefused('Die Sicherung lässt sich nicht vollständig lesen oder ist beschädigt.', 'archive');
            }
            if ($verified['tables'] != (array) $manifest['tables']) {
                throw new BackupRefused('Die Tabellen der Sicherung passen nicht zum Manifest.', 'archive');
            }
            [$restore, $kept] = self::plan(array_keys($verified['tables']), $db, $move);
        } catch (BackupRefused $e) {
            SecurityLog::step('backup.restored', $target, 'denied', null, ['rule' => $e->rule, 'dry_run' => $dryRun], null, $actor);

            throw $e;
        }

        $result = ['id' => $id, 'dry_run' => $dryRun, 'tables' => $verified['tables'], 'restored' => $restore, 'kept' => $kept, 'pre_backup' => null, 'erased' => 0, 'sessions' => null];
        if ($dryRun) {
            SecurityLog::step('backup.restored', $target, 'ok', null, ['dry_run' => true, 'tables' => count($restore), 'kept' => count($kept)], null, $actor);

            return $result;
        }

        // vor jedem Zurückspielen eine Sicherung des heutigen Stands; ohne sie kein Zurückspielen (beim Umzug ist das Ziel leer)
        if (! $move) {
            $pre = BackupWriter::create('pre_restore', $actor, null, $connection);
            $result['pre_backup'] = (string) $pre['id'];
        }

        $logIntoLive = ! $move;
        if ($logIntoLive) {
            SecurityLog::step('backup.restore_started', $target, 'ok', null, ['pre_backup' => $result['pre_backup']], null, $actor);
        }

        $maintenance = app()->maintenanceMode();
        $wasDown = $maintenance->active();
        if (! $wasDown) {
            $maintenance->activate(['retry' => 60, 'status' => 503]);
        }
        $replaced = false;
        try {
            $db->transaction(function () use ($db, $file, $keypair, $restore): void {
                self::replace($db, $file, $keypair, $restore);
            });
            $replaced = true;
            // zuerst: Scheitert ein Schritt danach, gilt trotzdem keine frühere Sitzung mehr (AB10, #524); eine gestörte Ablage
            // der Sitzungen hält umgekehrt das Löschregister nicht auf
            try {
                $result['sessions'] = self::endSessions();
            } catch (Throwable $e) {
                Log::error('eduksx.backup.sessions_failed', ['exception' => $e::class]);
                $result['sessions'] = 'manual';
            }
            if (! $logIntoLive) {
                // Umzug in ein leeres System: abgelaufene Einträge des übernommenen Protokolls zuerst leeren (SI15)
                SecurityLog::prune();
            }
            if (ErasureRegister::enabled()) {
                $result['erased'] = array_sum(ErasureRegister::apply($createdAt, $connection));
            }
            foreach (self::$after as $step) {
                $step($createdAt, $connection);
            }
        } catch (Throwable $e) {
            Log::error('eduksx.backup.restore_failed', ['exception' => $e::class, 'replaced' => $replaced]);
            SecurityLog::step('backup.restored', $target, 'failed', null, ['pre_backup' => $result['pre_backup'], 'replaced' => $replaced, 'sessions' => $result['sessions']], null, $actor);
            if (! $replaced && ! $wasDown) {
                $maintenance->deactivate();
            }

            throw new RuntimeException($replaced
                ? 'Tabellen zurückgespielt, aber ein Schritt danach ist gescheitert (Löschregister oder Modul). '.self::sessionsNote($result['sessions']).' Der Wartungsmodus bleibt an; erst nach Behebung aufheben. Vorher-Sicherung: '.($result['pre_backup'] ?? '–')
                : 'Zurückspielen fehlgeschlagen, nichts geändert; Einzelheiten im Protokoll. Vorher-Sicherung: '.($result['pre_backup'] ?? '–'), 0, $e);
        }
        if (! $wasDown) {
            $maintenance->deactivate();
        }

        SecurityLog::step('backup.restored', $target, 'ok', null, [
            'tables' => count($restore),
            'rows' => array_sum(array_intersect_key($verified['tables'], array_flip($restore))),
            'kept' => count($kept),
            'erased' => $result['erased'],
            'sessions' => $result['sessions'],
            'pre_backup' => $result['pre_backup'],
        ], null, $actor);

        return $result;
    }

    /**
     * Prüfungen vor dem Lesen der Datei.
     *
     * @return array{0: array<string, mixed>, 1: string, 2: CarbonImmutable}
     */
    private static function check(string $id, string $keypair, Connection $db): array
    {
        if (! BackupFeatures::enabled(BackupFeatures::RESTORE_COMMAND)) {
            throw new BackupRefused('Zurückspielen ist für dieses Modul ausgeschaltet (eduksx.backups.features.restore_command).', 'feature');
        }
        if ($db->transactionLevel() > 0 && ! app()->runningUnitTests()) {
            throw new BackupRefused('Kein Zurückspielen innerhalb einer offenen Transaktion.', 'transaction');
        }
        if (RowSecurity::restricted($db->getName())) {
            throw new BackupRefused('Dieser Datenbankzugang sieht nicht alle Zeilen (Row-Level Security). Zum Zurückspielen braucht es den Zugang für Datenmigrationen (EDUKSX_RESTORE_CONNECTION, DB-Standard B5).', 'row_security');
        }
        $manifest = BackupStore::manifest($id);
        $file = BackupStore::file($id);
        if ($manifest === null || $file === null || ($manifest['state'] ?? null) !== BackupEntry::PRESENT) {
            throw new BackupRefused('Sicherung nicht gefunden.', 'missing');
        }
        if (! hash_equals((string) ($manifest['sha256'] ?? ''), (string) hash_file('sha256', $file))) {
            throw new BackupRefused('Die Prüfsumme der Datei passt nicht zum Manifest.', 'checksum');
        }
        if (($manifest['module'] ?? null) !== Module::key()) {
            throw new BackupRefused('Die Sicherung stammt aus einem anderen Modul.', 'module');
        }
        // SI18: ohne Vermerk keine Rückspielung; nicht anonymisierte Daten aus prod nie auf dev oder test (B12)
        if (! is_string($manifest['environment'] ?? null) || ! is_bool($manifest['anonymized'] ?? null)) {
            throw new BackupRefused('Dem Manifest fehlen Herkunft oder Anonymisierung.', 'environment');
        }
        if (in_array(BackupWriter::stage(), ['dev', 'test'], true) && $manifest['environment'] !== BackupWriter::stage() && $manifest['anonymized'] !== true) {
            throw new BackupRefused('Nicht anonymisierte Sicherungen aus einer anderen Umgebung gehören nicht auf dev oder test.', 'environment');
        }
        // SI17, erste Stufe: nur bei gleichem Migrationsstand
        if ((array) ($manifest['migrations'] ?? []) != BackupWriter::migrationState($db)) {
            throw new BackupRefused('Der Migrationsstand der Sicherung weicht vom heutigen ab.', 'migrations');
        }
        try {
            $createdAt = is_string($manifest['created_at'] ?? null) && $manifest['created_at'] !== ''
                ? CarbonImmutable::parse($manifest['created_at'])->utc() : null;
        } catch (Throwable) {
            $createdAt = null;
        }
        if ($createdAt === null) {
            throw new BackupRefused('Dem Manifest fehlt der Zeitpunkt der Sicherung.', 'manifest');
        }
        // SI16: ohne erreichbares Löschregister kein Zurückspielen; Sicherungen vor dem Stichtag nur über N3
        if (! ErasureRegister::enabled()) {
            throw new BackupRefused('Ohne Löschregister kein Zurückspielen (EDUKSX_ERASURE_KEY).', 'erasure');
        }
        try {
            $since = CarbonImmutable::parse(ErasureRegister::verify()['since']);
        } catch (ErasureRegisterUnavailable $e) {
            throw new BackupRefused($e->getMessage(), 'erasure');
        }
        if ($createdAt->lessThan($since)) {
            throw new BackupRefused('Die Sicherung ist älter als der Stichtag des Löschregisters; nur über den Notfallweg N3.', 'erasure');
        }
        foreach (self::$checks as $name => $check) {
            $problem = $check($createdAt);
            if ($problem !== null) {
                throw new BackupRefused($problem, $name);
            }
        }
        $raw = base64_decode($keypair, true);
        if (! is_string($raw) || strlen($raw) !== SODIUM_CRYPTO_BOX_KEYPAIRBYTES
            || BackupCipher::keyId(sodium_crypto_box_publickey($raw)) !== ($manifest['key_id'] ?? null)) {
            throw new BackupRefused('Das Schlüsselpaar passt nicht zu dieser Sicherung.', 'key');
        }

        return [$manifest, $file, $createdAt];
    }

    /**
     * Welche Tabellen kommen zurück, welche bleiben aus dem laufenden System? Beim Umzug ($move) kommen alle zurück,
     * sofern das Ziel leer ist.
     *
     * @param  list<string>  $tables
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function plan(array $tables, Connection $db, bool $move): array
    {
        $schema = $db->getSchemaBuilder();
        $keep = [...self::KEEP, ...array_map('strval', (array) config('eduksx.backups.keep_tables', []))];
        if ($move) {
            foreach ($keep as $table) {
                if (! $schema->hasTable($table)) {
                    continue;
                }
                $query = $db->table($table);
                if ($table === SecurityLog::table()) {
                    $query->where('action', 'not like', 'backup.%');
                }
                if ($query->exists()) {
                    throw new BackupRefused('Umzug nur in ein leeres System: Sicherheitsprotokoll, Halte oder Sperrstand enthalten schon Daten.', 'move');
                }
            }
            $keep = [];
        }
        $keep = [...$keep, ...BackupWriter::skippedTables()];   // Sitzungen und Cache auch nicht aus einer älteren Sicherung (#460)
        $restore = [];
        $kept = [];
        foreach ($tables as $table) {
            if (! $schema->hasTable($table)) {
                throw new BackupRefused('Die Sicherung enthält eine Tabelle, die es heute nicht gibt.', 'schema');
            }
            if ($table === BackupWriter::migrationTable()) {
                continue;
            }
            if (in_array($table, $keep, true)) {
                $kept[] = $table;

                continue;
            }
            $restore[] = $table;
        }
        // eine behaltene Tabelle darf nicht auf eine ersetzte zeigen (Leeren schlüge fehl oder löschte mit)
        foreach ($kept as $table) {
            foreach ($schema->getForeignKeys($table) as $key) {
                if (in_array($key['foreign_table'], $restore, true)) {
                    throw new BackupRefused('Eine behaltene Tabelle verweist auf eine zurückgespielte; Zurückspielen nicht möglich.', 'schema');
                }
            }
        }

        return [$restore, $kept];
    }

    /**
     * Stand der Sitzungen als Satz für die Person am Server ({@see endSessions()}). `APP_KEY` zu wechseln ist kein Ersatz: Damit
     * wären auch verschlüsselte Daten nicht mehr lesbar.
     *
     * @internal `BackupRestoreCommand`
     */
    public static function sessionsNote(?string $sessions): string
    {
        return $sessions === 'ended'
            ? 'Alle Sitzungen sind beendet.'
            : 'Die Sitzungen sind noch nicht beendet: Bitte ihre Ablage jetzt leeren, damit sich alle Personen neu anmelden. Liegen sie im Cookie, SESSION_COOKIE auf einen neuen Namen setzen; APP_KEY dafür nicht wechseln, sonst sind verschlüsselte Daten nicht mehr lesbar.';
    }

    /**
     * Alle Sitzungen beenden. Der Cache bleibt: Er stammt aus dem laufenden System, und ohne Sitzung führt kein Weg mehr zu
     * den Anmeldezuständen darin; sie verfallen von selbst.
     *
     * @return 'ended'|'manual' `manual`: Diese Ablage kann der Core nicht leeren (fehlende Rechte oder ohne anderes mitzulöschen)
     */
    private static function endSessions(): string
    {
        $driver = config('session.driver');
        if ($driver === 'database') {
            $connection = config('session.connection');
            DB::connection(is_string($connection) && $connection !== '' ? $connection : null)->table((string) config('session.table', 'sessions'))->delete();

            return 'ended';
        }
        if ($driver === 'file') {
            $path = (string) config('session.files');
            foreach (is_dir($path) ? new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) : [] as $file) {
                // Sitzungen heissen nach ihrer Kennung; .gitignore und Ordner bleiben
                if ($file instanceof SplFileInfo && $file->isFile() && ! $file->isLink() && preg_match('/^[A-Za-z0-9]{40}$/', $file->getFilename()) === 1 && ! @unlink($file->getPathname())) {
                    return 'manual';   // z. B. anderer Benutzer als der Webserver
                }
            }

            return 'ended';
        }

        return $driver === 'array' || $driver === 'null' ? 'ended' : 'manual';
    }

    /**
     * Tabellen leeren und aus der Sicherung füllen: Kinder zuerst leeren, Eltern zuerst füllen (Fremdschlüssel).
     *
     * @param  list<string>  $tables
     */
    private static function replace(Connection $db, string $file, string $keypair, array $tables): void
    {
        $levels = self::levels($db, $tables);
        foreach (array_reverse($levels) as $level) {
            foreach ($level as $table) {
                $db->table($table)->delete();
            }
        }
        $binary = [];
        if ($db->getDriverName() === 'pgsql') {
            foreach ($tables as $table) {
                foreach ($db->getSchemaBuilder()->getColumns($table) as $column) {
                    if ($column['type_name'] === 'bytea') {
                        $binary[$table][] = $column['name'];
                    }
                }
            }
        }
        foreach ($levels as $level) {
            /** @var array<string, list<array<string, mixed>>> $buffer */
            $buffer = [];
            $flush = function (string $table) use (&$buffer, $db): void {
                if (($buffer[$table] ?? []) !== []) {
                    $db->table($table)->insert($buffer[$table]);
                    $buffer[$table] = [];
                }
            };
            BackupArchive::read($file, $keypair, function (string $table, array $row) use (&$buffer, $level, $flush, $binary): void {
                if (! in_array($table, $level, true)) {
                    return;
                }
                // bytea in PostgreSQL als Text im Hex-Format, sonst scheitern Bytes ausserhalb von UTF-8
                foreach ($binary[$table] ?? [] as $column) {
                    if (is_string($row[$column] ?? null)) {
                        $row[$column] = '\\x'.bin2hex($row[$column]);
                    }
                }
                $buffer[$table][] = $row;
                if (count($buffer[$table]) >= self::CHUNK) {
                    $flush($table);
                }
            });
            foreach ($level as $table) {
                $flush($table);
            }
        }
        if ($db->getDriverName() === 'pgsql') {
            self::resetSequences($db, $tables);
        }
    }

    /**
     * Tabellen in Stufen nach Fremdschlüsseln: Stufe 0 hängt von keiner anderen ab. Ringe landen in der letzten Stufe.
     *
     * @param  list<string>  $tables
     * @return list<list<string>>
     */
    private static function levels(Connection $db, array $tables): array
    {
        $schema = $db->getSchemaBuilder();
        $parents = [];
        foreach ($tables as $table) {
            $parents[$table] = [];
            foreach ($schema->getForeignKeys($table) as $key) {
                $parent = $key['foreign_table'];
                if ($parent !== $table && in_array($parent, $tables, true)) {
                    $parents[$table][] = $parent;
                }
            }
        }
        $levels = [];
        $done = [];
        while (count($done) < count($tables)) {
            $level = [];
            foreach ($tables as $table) {
                if (! isset($done[$table]) && array_diff($parents[$table], array_keys($done)) === []) {
                    $level[] = $table;
                }
            }
            if ($level === []) {
                $level = array_values(array_diff($tables, array_keys($done)));
            }
            foreach ($level as $table) {
                $done[$table] = true;
            }
            $levels[] = $level;
        }

        return $levels;
    }

    /** @param  list<string>  $tables */
    private static function resetSequences(Connection $db, array $tables): void
    {
        foreach ($tables as $table) {
            $columns = $db->select("select column_name from information_schema.columns where table_schema = current_schema() and table_name = ? and (column_default like 'nextval(%' or is_identity = 'YES')", [$table]);
            foreach ($columns as $column) {
                $name = (string) ((array) $column)['column_name'];
                $quoted = '"'.str_replace('"', '""', $name).'"';
                $quotedTable = '"'.str_replace('"', '""', $table).'"';
                $db->select("select setval(pg_get_serial_sequence(?, ?), coalesce((select max({$quoted}) from {$quotedTable}), 1), (select max({$quoted}) from {$quotedTable}) is not null)", [$table, $name]);
            }
        }
    }
}
