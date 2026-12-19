<?php

namespace EduKSX\Core\Erasure;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * Löschregister ausserhalb der Datenbank (DB-Standard B3, KONZEPT-DATENSICHERUNG SI15, SI16; #276). Ein Zurückspielen
 * einer Sicherung darf gelöschte Personen nicht wiederbeleben.
 *
 * 1. Jede endgültige Löschung von Personendaten schreibt das Modul zusätzlich hierher: nur Art, ID, Zeitpunkt und Grund
 *    ({@see REASONS}), keine Personendaten. Der Core trägt selbst Konten ein, die Ident als gelöscht meldet
 *    (`ident.user.deleted`, Art `account`).
 *
 *        ErasureRegister::record('person', $person->id, 'retention');   // vor bzw. mit der endgültigen Löschung
 *
 * 2. Ablage nur anhängend in Monatsdateien unter `eduksx.erasure.path`, getrennt von den Datenbanksicherungen (eigenes
 *    Volumen, z. B. Objektspeicher mit Objektsperre). Jede Zeile ist mit libsodium (secretbox, Schlüssel
 *    `EDUKSX_ERASURE_KEY`) verschlüsselt und trägt den Hash der Zeile davor: {@see verify()} erkennt geänderte,
 *    entfernte oder eingeschobene Zeilen innerhalb der Kette. Fehlen die letzten Zeilen oder die neueste Monatsdatei,
 *    erkennt die Kette das **nicht**; davor schützt nur die Ablage (Objektsperre bzw. eigenes Volume, das nicht mit der
 *    Datenbank zurückgespielt wird). Dateien 0600, Ordner 0700.
 * 3. Nach jeder Wiederherstellung wendet {@see apply()} das Register vor dem ersten Aufruf an: Es löscht die
 *    registrierten IDs aus allen Zielen der Art (`eduksx.erasure.targets` bzw. {@see targets()}: «tabelle.spalte») und
 *    ruft die Rückrufe der Module für Ziele ausserhalb der Datenbank auf (Suchindex, Archive; {@see onApply()}).
 *    Ohne erreichbares, lesbares und unverändertes Register bricht apply() ab ({@see ErasureRegisterUnavailable}); ist
 *    die Sicherung älter als der Stichtag des Registers, ebenso – der einzige Ausweg ist der Notfallweg N3.
 *
 * Das Register hat eine eigene Aufbewahrung: Es wird nie automatisch gekürzt, weil jede noch vorhandene Sicherung
 * (auch die des Betriebs) auf seine Einträge angewiesen ist.
 *
 * @experimental
 */
final class ErasureRegister
{
    public const FORMAT = 'eduksx-erasure-register/1';

    /** Gründe einer endgültigen Löschung: Frist abgelaufen, Gesuch der Person, an der Quelle gelöscht (Ident), Austritt der Organisation. */
    public const REASONS = ['retention', 'request', 'source', 'withdrawal'];

    public const KIND_PATTERN = '/^[a-z][a-z0-9_]{0,39}$/';

    /** Ziel «tabelle.spalte», wahlweise mit einer Bedingung «tabelle.spalte[spalte=wert]» (z. B. Historie je Art). */
    public const TARGET_PATTERN = '/^([a-z_][a-z0-9_]{0,62})\.([a-z_][a-z0-9_]{0,62})(?:\[([a-z_][a-z0-9_]{0,62})=([A-Za-z0-9_.\\\\-]{1,120})\])?$/';

    private const HEADER = 'register.json';

    private const CHUNK = 500;

    /** @var array<string, list<string>> */
    private static array $targets = [];

    /** @var array<string, Closure(list<string>): int> */
    private static array $callbacks = [];

    /** Eingerichtet, sobald ein gültiger Schlüssel gesetzt ist. */
    public static function enabled(): bool
    {
        return self::key() !== null;
    }

    public static function directory(): string
    {
        $configured = config('eduksx.erasure.path');

        return rtrim(is_string($configured) && $configured !== '' ? $configured : storage_path('app/eduksx/loeschregister'), '/');
    }

    /**
     * Endgültige Löschung festhalten. $at ist der Zeitpunkt der Löschung (Inhalt); angehängt wird immer an die Datei des
     * laufenden Monats. Ohne eingerichtetes Register: nur eine Warnung im Protokoll und null; eine spätere
     * Wiederherstellung ist dann ohnehin gesperrt (Stichtag). Ist das Register eingerichtet, aber nicht beschreibbar,
     * wirft der Aufruf – die Löschroutine soll dann abbrechen und es später erneut versuchen.
     */
    public static function record(string $kind, string $id, string $reason, ?CarbonImmutable $at = null): ?ErasureEntry
    {
        self::assertKind($kind);
        if ($id === '' || strlen($id) > 255 || preg_match('/[\s@]/', $id) === 1) {
            throw new InvalidArgumentException('Die ID muss eine Kennung sein (keine Adresse, kein Name, höchstens 255 Zeichen).');
        }
        if (! in_array($reason, self::REASONS, true)) {
            throw new InvalidArgumentException("Unbekannter Grund «{$reason}». Erlaubt: ".implode(', ', self::REASONS));
        }
        $key = self::key();
        if ($key === null) {
            Log::warning('eduksx.erasure.disabled', ['kind' => $kind]);

            return null;
        }

        $entry = new ErasureEntry($kind, $id, ($at ?? CarbonImmutable::now())->utc(), $reason);
        self::ensureHeader();
        // eine Sperre für das ganze Register: die Kette läuft über die Monatsdateien hinweg
        $lock = @fopen(self::directory().'/register.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new ErasureRegisterUnavailable('Löschregister ist gesperrt.');
        }
        // die Datei richtet sich nach dem Zeitpunkt des Schreibens, nie nach $at: angehängt wird nur an die neueste Datei
        $file = self::directory().'/register-'.CarbonImmutable::now('UTC')->format('Y-m').'.jsonl';
        $handle = @fopen($file, 'c+b');
        if ($handle === false) {
            flock($lock, LOCK_UN);
            fclose($lock);
            throw new ErasureRegisterUnavailable('Löschregister ist nicht beschreibbar.');
        }
        try {
            @chmod($file, 0600);
            $newer = array_filter(self::files(), fn (string $f): bool => strcmp($f, $file) > 0);
            if ($newer !== []) {
                throw new ErasureRegisterUnavailable('Löschregister enthält eine Datei aus der Zukunft; Uhrzeit des Servers prüfen.');
            }
            $stat = fstat($handle);
            if ($stat === false) {
                throw new ErasureRegisterUnavailable('Löschregister nicht lesbar.');
            }
            $size = max(0, (int) $stat['size']);
            if ($size > 0) {
                fseek($handle, -1, SEEK_END);
                if (fread($handle, 1) !== "\n") {
                    throw new ErasureRegisterUnavailable('Löschregister endet mit einer unvollständigen Zeile.');
                }
            }
            $previous = self::lastLine($file);
            $prev = $previous !== null ? hash('sha256', $previous) : self::previousFileHash($file);
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $payload = (string) json_encode($entry->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $line = (string) json_encode([
                'v' => 1,
                'k' => self::keyId($key),
                'p' => $prev,
                'b' => base64_encode($nonce.sodium_crypto_secretbox($payload, $nonce, $key)),
            ], JSON_UNESCAPED_SLASHES);
            fseek($handle, 0, SEEK_END);
            if (fwrite($handle, $line."\n") !== strlen($line) + 1 || ! fflush($handle)) {
                // halbe Zeile zurücknehmen, sonst wäre jede weitere Zeile unlesbar
                ftruncate($handle, $size);
                throw new ErasureRegisterUnavailable('Löschregister ist nicht beschreibbar.');
            }
        } finally {
            fclose($handle);
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $entry;
    }

    /**
     * Ziele einer Art in der Datenbank («tabelle.spalte»), zusätzlich zu `eduksx.erasure.targets`. Fehlende Tabellen
     * und Spalten überspringt apply().
     *
     * @param  list<string>  $columns
     */
    public static function targets(string $kind, array $columns): void
    {
        self::assertKind($kind);
        foreach ($columns as $column) {
            if (preg_match(self::TARGET_PATTERN, $column) !== 1) {
                throw new InvalidArgumentException("Ziel «{$column}» hat nicht die Form tabelle.spalte.");
            }
        }
        self::$targets[$kind] = array_values(array_unique([...self::$targets[$kind] ?? [], ...$columns]));
    }

    /**
     * Rückruf für Ziele ausserhalb der Datenbank (Suchindex, Archive, Exporte). Erhält die IDs der Art und gibt die
     * Anzahl entfernter Einträge zurück. null entfernt den Rückruf.
     *
     * @param  (Closure(list<string>): int)|null  $callback
     */
    public static function onApply(string $kind, ?Closure $callback): void
    {
        self::assertKind($kind);
        if ($callback === null) {
            unset(self::$callbacks[$kind]);

            return;
        }
        self::$callbacks[$kind] = $callback;
    }

    /** Eingetragene Ziele und Rückrufe zurücksetzen (Tests). */
    public static function forget(): void
    {
        self::$targets = [];
        self::$callbacks = [];
    }

    /**
     * Register nach einer Wiederherstellung anwenden (B3 Regel 3), vor dem ersten Aufruf. Steht im
     * Sicherheitsprotokoll (`erasure.applied`), wenn dessen Tabelle da ist.
     *
     * @param  CarbonImmutable|null  $backupCreatedAt  Zeitpunkt der zurückgespielten Sicherung; älter als der Stichtag → Abbruch
     * @return array<string, int> entfernte Zeilen je Ziel («tabelle.spalte» bzw. «art:extern»)
     */
    public static function apply(?CarbonImmutable $backupCreatedAt = null, ?string $connection = null): array
    {
        $header = self::header();
        if ($backupCreatedAt !== null && $backupCreatedAt->lessThan($header['since'])) {
            throw new ErasureRegisterUnavailable('Die Sicherung ist älter als der Stichtag des Löschregisters; Wiederherstellen nur über den Notfallweg N3.');
        }

        /** @var array<string, array<string, true>> $ids */
        $ids = [];
        foreach (self::read() as $entry) {
            $ids[$entry->kind][$entry->id] = true;
        }

        $schema = Schema::connection($connection);
        $db = DB::connection($connection);
        $counts = [];
        try {
            // alles oder nichts: ein Fehler mitten im Lauf hinterlässt keinen Teilstand in der Datenbank
            $db->transaction(function () use ($ids, $schema, $db, &$counts): void {
                foreach ($ids as $kind => $set) {
                    $list = array_map('strval', array_keys($set));
                    foreach (self::targetsFor($kind) as $target) {
                        if (preg_match(self::TARGET_PATTERN, $target, $m) !== 1) {
                            continue;
                        }
                        [, $table, $column] = $m;
                        $counts[$target] ??= 0;
                        if (! $schema->hasTable($table) || ! $schema->hasColumn($table, $column) || (isset($m[3]) && ! $schema->hasColumn($table, $m[3]))) {
                            continue;
                        }
                        foreach (array_chunk($list, self::CHUNK) as $chunk) {
                            $query = $db->table($table)->whereIn($column, $chunk);
                            if (isset($m[3], $m[4])) {
                                $query->where($m[3], $m[4]);
                            }
                            $counts[$target] += $query->delete();
                        }
                    }
                }
            });
            foreach (array_keys($ids) as $kind) {
                if (isset(self::$callbacks[$kind])) {
                    $counts[$kind.':extern'] = (self::$callbacks[$kind])(array_map('strval', array_keys($ids[$kind])));
                }
            }
            // leerbare Angaben im Sicherheitsprotokoll nachholen (DB-Standard A7a Regel 10 f), z. B. Datensatz-Referenzen der
            // eingeschränkten Bearbeitung; nur in der Verbindung, in die das Protokoll schreibt
            if ($connection === null && $ids !== []) {
                $all = [];
                foreach ($ids as $set) {
                    $all = [...$all, ...array_map('strval', array_keys($set))];
                }
                $cleared = SecurityLog::clearErasableEndingWith($all)['cleared'];
                if ($cleared > 0) {
                    $counts['security_events.erasable_value'] = $cleared;
                }
            }
        } catch (Throwable $e) {
            if (SecurityLog::installed()) {
                SecurityLog::step('erasure.applied', null, 'failed', null, ['entries' => array_sum(array_map('count', $ids))]);
            }

            throw $e;
        }

        if (SecurityLog::installed()) {
            SecurityLog::record('erasure.applied', null, [
                'entries' => array_sum(array_map('count', $ids)),
                'rows' => array_sum($counts),
            ]);
        }

        return $counts;
    }

    /**
     * Ganzes Register lesen und prüfen: Kette, Schlüssel, Format. Wirft bei jeder Abweichung.
     *
     * @return array{since: string, entries: int, files: int, kinds: array<string, int>}
     */
    public static function verify(): array
    {
        $header = self::header();
        $kinds = [];
        $count = 0;
        foreach (self::read() as $entry) {
            $kinds[$entry->kind] = ($kinds[$entry->kind] ?? 0) + 1;
            $count++;
        }
        ksort($kinds);

        return ['since' => $header['since']->toIso8601ZuluString(), 'entries' => $count, 'files' => count(self::files()), 'kinds' => $kinds];
    }

    /**
     * Register einrichten: Ordner und Kopf mit Stichtag anlegen (oder bestehenden Kopf behalten).
     *
     * @return array{since: string, created: bool}
     */
    public static function initialize(): array
    {
        if (self::key() === null) {
            throw new ErasureRegisterUnavailable('Löschregister ist nicht eingerichtet (EDUKSX_ERASURE_KEY fehlt oder ist ungültig).');
        }
        $created = self::ensureHeader();

        return ['since' => self::header()['since']->toIso8601ZuluString(), 'created' => $created];
    }

    /**
     * Zeilen für die Systemseite (eingebaute Prüfung `erasure`): eingerichtet, lesbar, getrennte Ablage. Feste Hinweise
     * ohne Pfad und ohne Schlüssel.
     *
     * @return list<array{name: string, status: string, hint: string}>
     */
    public static function health(): array
    {
        if (self::key() === null) {
            return [['name' => 'Eingerichtet', 'status' => 'warning', 'hint' => 'EDUKSX_ERASURE_KEY fehlt: Löschungen werden nicht registriert, Wiederherstellen aus Sicherungen ist gesperrt.']];
        }
        try {
            $status = self::verify();
            $rows = [['name' => 'Eingerichtet', 'status' => 'ok', 'hint' => "{$status['entries']} Einträge seit ".CarbonImmutable::parse($status['since'])->format('d.m.Y')]];
        } catch (ErasureRegisterUnavailable $e) {
            $rows = [['name' => 'Eingerichtet', 'status' => 'error', 'hint' => $e->getMessage().' Einrichten: eduksx:loeschregister --einrichten.']];
        }
        $storage = rtrim(realpath(storage_path()) ?: storage_path(), '/').'/';
        $directory = rtrim(realpath(self::directory()) ?: self::directory(), '/').'/';
        $rows[] = str_starts_with($directory, $storage)
            ? ['name' => 'Getrennte Ablage', 'status' => 'warning', 'hint' => 'Das Register liegt im Speicher des Moduls und käme mit dessen Sicherung zurück; eigene Ablage einrichten (EDUKSX_ERASURE_PATH).']
            : ['name' => 'Getrennte Ablage', 'status' => 'ok', 'hint' => 'ausserhalb des Speichers des Moduls'];

        return $rows;
    }

    /** Neuer Schlüssel (base64) für EDUKSX_ERASURE_KEY. */
    public static function generateKey(): string
    {
        return base64_encode(sodium_crypto_secretbox_keygen());
    }

    /** @return iterable<ErasureEntry> */
    public static function read(): iterable
    {
        $header = self::header();
        $expected = $header['hash'];
        $keys = self::keys();
        foreach (self::files() as $file) {
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                throw new ErasureRegisterUnavailable('Löschregister ist nicht lesbar.');
            }
            try {
                while (($raw = fgets($handle)) !== false) {
                    $line = rtrim($raw, "\n");
                    if ($line === '') {
                        continue;
                    }
                    yield self::decode($line, $expected, $keys);
                    $expected = hash('sha256', $line);
                }
            } finally {
                fclose($handle);
            }
        }
    }

    /** @param  array<string, string>  $keys  Kennung → Schlüssel */
    private static function decode(string $line, string $expected, array $keys): ErasureEntry
    {
        $row = json_decode($line, true);
        if (! is_array($row) || ($row['v'] ?? null) !== 1 || ! is_string($row['p'] ?? null) || ! is_string($row['k'] ?? null) || ! is_string($row['b'] ?? null)) {
            throw new ErasureRegisterUnavailable('Löschregister enthält eine unlesbare Zeile.');
        }
        if (! hash_equals($expected, $row['p'])) {
            throw new ErasureRegisterUnavailable('Löschregister ist verändert (Kette unterbrochen).');
        }
        $key = $keys[$row['k']] ?? null;
        if ($key === null) {
            throw new ErasureRegisterUnavailable('Löschregister: Schlüssel einer Zeile fehlt (EDUKSX_ERASURE_KEY bzw. frühere Schlüssel).');
        }
        $raw = base64_decode($row['b'], true);
        $plain = is_string($raw) && strlen($raw) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
            ? sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key)
            : false;
        $data = is_string($plain) ? json_decode($plain, true) : null;
        if (! is_array($data) || ! is_string($data['kind'] ?? null) || ! is_string($data['id'] ?? null) || ! is_string($data['at'] ?? null) || ! is_string($data['reason'] ?? null)) {
            throw new ErasureRegisterUnavailable('Löschregister enthält eine Zeile, die sich nicht entschlüsseln lässt.');
        }

        return new ErasureEntry($data['kind'], $data['id'], CarbonImmutable::parse($data['at'])->utc(), $data['reason']);
    }

    /** @return array{since: CarbonImmutable, hash: string} */
    private static function header(): array
    {
        if (self::key() === null) {
            throw new ErasureRegisterUnavailable('Löschregister ist nicht eingerichtet (EDUKSX_ERASURE_KEY fehlt oder ist ungültig).');
        }
        $path = self::directory().'/'.self::HEADER;
        $raw = is_file($path) ? @file_get_contents($path) : false;
        if (! is_string($raw)) {
            throw new ErasureRegisterUnavailable('Löschregister ist nicht erreichbar (Kopf fehlt).');
        }
        $data = json_decode($raw, true);
        if (! is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ! is_string($data['since'] ?? null)) {
            throw new ErasureRegisterUnavailable('Löschregister ist nicht lesbar (Kopf ungültig).');
        }
        try {
            $since = CarbonImmutable::parse($data['since'])->utc();
        } catch (Throwable) {
            throw new ErasureRegisterUnavailable('Löschregister ist nicht lesbar (Kopf ungültig).');
        }

        return ['since' => $since, 'hash' => hash('sha256', $raw)];
    }

    /** @return bool angelegt */
    private static function ensureHeader(): bool
    {
        $directory = self::directory();
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new ErasureRegisterUnavailable('Löschregister ist nicht beschreibbar.');
        }
        $path = $directory.'/'.self::HEADER;
        if (is_file($path)) {
            return false;
        }
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            if (is_file($path)) {
                return false; // gleichzeitig angelegt
            }
            throw new ErasureRegisterUnavailable('Löschregister ist nicht beschreibbar.');
        }
        @chmod($path, 0600);
        fwrite($handle, (string) json_encode(['format' => self::FORMAT, 'since' => CarbonImmutable::now('UTC')->toIso8601ZuluString()], JSON_UNESCAPED_SLASHES)."\n");
        fclose($handle);

        return true;
    }

    /** @return list<string> Monatsdateien in zeitlicher Reihenfolge */
    private static function files(): array
    {
        $files = glob(self::directory().'/register-*.jsonl') ?: [];
        sort($files);

        return $files;
    }

    /** Hash der letzten Zeile der Datei vor $file oder, wenn es keine gibt, des Kopfs. */
    private static function previousFileHash(string $file): string
    {
        $before = array_values(array_filter(self::files(), fn (string $f): bool => strcmp($f, $file) < 0));
        for ($i = count($before) - 1; $i >= 0; $i--) {
            $line = self::lastLine($before[$i]);
            if ($line !== null) {
                return hash('sha256', $line);
            }
        }

        return self::header()['hash'];
    }

    private static function lastLine(string $file): ?string
    {
        $size = (int) @filesize($file);
        if ($size === 0) {
            return null;
        }
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            throw new ErasureRegisterUnavailable('Löschregister ist nicht lesbar.');
        }
        $length = min($size, 8192);
        fseek($handle, -$length, SEEK_END);
        $tail = (string) fread($handle, $length);
        fclose($handle);
        $lines = array_values(array_filter(explode("\n", $tail), fn (string $l): bool => $l !== ''));

        return $lines === [] ? null : $lines[count($lines) - 1];
    }

    /** @return list<string> */
    private static function targetsFor(string $kind): array
    {
        $configured = (array) (config('eduksx.erasure.targets')[$kind] ?? []);
        $all = array_values(array_unique([...array_map('strval', $configured), ...self::$targets[$kind] ?? []]));

        return array_values(array_filter($all, fn (string $t): bool => preg_match(self::TARGET_PATTERN, $t) === 1));
    }

    private static function assertKind(string $kind): void
    {
        if (preg_match(self::KIND_PATTERN, $kind) !== 1) {
            throw new InvalidArgumentException("Art «{$kind}» passt nicht zum Muster (Kleinbuchstaben, z. B. person).");
        }
    }

    private static function key(): ?string
    {
        return self::decodeKey(config('eduksx.erasure.key'));
    }

    /** @return array<string, string> Kennung → Schlüssel, der aktuelle zuerst */
    private static function keys(): array
    {
        $keys = [];
        foreach ([config('eduksx.erasure.key'), ...(array) config('eduksx.erasure.previous_keys', [])] as $value) {
            $key = self::decodeKey($value);
            if ($key !== null) {
                $keys[self::keyId($key)] ??= $key;
            }
        }

        return $keys;
    }

    private static function decodeKey(mixed $value): ?string
    {
        if (! is_string($value) || $value === '' || ! function_exists('sodium_crypto_secretbox')) {
            return null;
        }
        $raw = base64_decode($value, true);

        return $raw !== false && strlen($raw) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES ? $raw : null;
    }

    private static function keyId(string $key): string
    {
        return substr(hash('sha256', 'eduksx-erasure|'.$key), 0, 16);
    }
}
