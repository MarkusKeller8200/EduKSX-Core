<?php

namespace EduKSX\Core\Backup;

use Closure;
use RuntimeException;

/**
 * Inhalt einer Sicherung (KONZEPT-DATENSICHERUNG SI6; #278): JSON Lines, mit gzip gepackt und danach verschlüsselt
 * ({@see BackupCipher}). In beide Datenbanken einspielbar (SQLite, PostgreSQL).
 *
 *     {"format":"eduksx-backup/1","id":"…","created_at":"…","module":"…","database":"pgsql"}
 *     {"table":"people","columns":["id","display_name"]}
 *     ["0193…","Testperson A"]                         ← eine Zeile je Datensatz, Werte in der Reihenfolge der Spalten
 *     {"end":"people","rows":1}
 *     {"end_of_backup":true,"tables":{"people":1}}
 *
 * Zeichenketten, die kein gültiges UTF-8 sind (Binärdaten), stehen als {"base64":"…"}.
 *
 * @experimental
 */
final class BackupArchive
{
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** @param  array<string, mixed>  $header */
    public static function header(array $header): string
    {
        return json_encode(['format' => BackupStore::FORMAT] + $header, self::JSON)."\n";
    }

    /** @param  list<string>  $columns */
    public static function tableStart(string $table, array $columns): string
    {
        return json_encode(['table' => $table, 'columns' => $columns], self::JSON)."\n";
    }

    /** @param  array<int|string, mixed>  $row */
    public static function row(array $row): string
    {
        $values = [];
        foreach ($row as $value) {
            if (is_resource($value)) {
                $value = (string) stream_get_contents($value);
            }
            $values[] = is_string($value) && ! mb_check_encoding($value, 'UTF-8') ? ['base64' => base64_encode($value)] : $value;
        }

        return json_encode($values, self::JSON)."\n";
    }

    public static function tableEnd(string $table, int $rows): string
    {
        return json_encode(['end' => $table, 'rows' => $rows], self::JSON)."\n";
    }

    /** @param  array<string, int>  $tables */
    public static function footer(array $tables): string
    {
        return json_encode(['end_of_backup' => true, 'tables' => $tables === [] ? new \stdClass : $tables], self::JSON)."\n";
    }

    /**
     * Sicherung entschlüsseln und Zeile für Zeile lesen. $row erhält Tabelle und Datensatz (Spalte → Wert). Prüft die
     * Zeilenzahlen je Tabelle und das Ende; wirft bei jeder Abweichung.
     *
     * @param  Closure(string, array<string, mixed>): void  $row
     * @return array{header: array<string, mixed>, tables: array<string, int>}
     */
    public static function read(string $file, string $keypair, Closure $row): array
    {
        $in = @fopen($file, 'rb');
        if ($in === false) {
            throw new RuntimeException('Sicherung nicht lesbar.');
        }
        $inflate = inflate_init(ZLIB_ENCODING_GZIP);
        if ($inflate === false) {
            throw new RuntimeException('zlib fehlt.');
        }
        $state = ['buffer' => '', 'header' => null, 'table' => null, 'columns' => [], 'count' => 0, 'tables' => [], 'done' => false];
        $line = function (string $text) use (&$state, $row): void {
            if ($state['done']) {
                throw new RuntimeException('Die Sicherung enthält Daten nach dem Ende.');
            }
            $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
            if ($state['header'] === null) {
                if (! is_array($data) || ($data['format'] ?? null) !== BackupStore::FORMAT) {
                    throw new RuntimeException('Keine Sicherung im Format von EduKSX.');
                }
                $state['header'] = $data;

                return;
            }
            if ($state['table'] !== null && is_array($data) && array_is_list($data)) {
                if (count($data) !== count($state['columns'])) {
                    throw new RuntimeException('Die Sicherung ist beschädigt (Spalten).');
                }
                $values = array_map(fn (mixed $v): mixed => is_array($v) && array_keys($v) === ['base64'] ? base64_decode((string) $v['base64'], true) : $v, $data);
                $row($state['table'], array_combine($state['columns'], $values));
                $state['count']++;

                return;
            }
            if (is_array($data) && isset($data['table'], $data['columns']) && $state['table'] === null) {
                $state['table'] = (string) $data['table'];
                $state['columns'] = array_map('strval', (array) $data['columns']);
                $state['count'] = 0;

                return;
            }
            if (is_array($data) && isset($data['end']) && $data['end'] === $state['table']) {
                if ((int) ($data['rows'] ?? -1) !== $state['count']) {
                    throw new RuntimeException('Die Sicherung ist beschädigt (Zeilenzahl).');
                }
                $state['tables'][$state['table']] = $state['count'];
                $state['table'] = null;

                return;
            }
            if (is_array($data) && ($data['end_of_backup'] ?? false) === true && $state['table'] === null) {
                if ((array) ($data['tables'] ?? []) != $state['tables']) {
                    throw new RuntimeException('Die Sicherung ist beschädigt (Tabellen).');
                }
                $state['done'] = true;

                return;
            }
            throw new RuntimeException('Die Sicherung ist beschädigt.');
        };
        try {
            BackupCipher::decrypt($in, $keypair, function (string $chunk) use (&$state, $inflate, $line): void {
                $state['buffer'] .= (string) inflate_add($inflate, $chunk, ZLIB_SYNC_FLUSH);
                while (($pos = strpos($state['buffer'], "\n")) !== false) {
                    $text = substr($state['buffer'], 0, $pos);
                    $state['buffer'] = substr($state['buffer'], $pos + 1);
                    $line($text);
                }
            });
        } finally {
            fclose($in);
        }
        if (! $state['done'] || $state['buffer'] !== '' || ! is_array($state['header'])) {
            throw new RuntimeException('Die Sicherung ist unvollständig.');
        }

        return ['header' => $state['header'], 'tables' => $state['tables']];
    }
}
