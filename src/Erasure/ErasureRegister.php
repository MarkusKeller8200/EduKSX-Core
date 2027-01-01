<?php

namespace EduKSX\Core\Erasure;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\RowSecurity;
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

    private const CHUNK = 500;

    /** Zeilen des Registers über sich selbst: Löschung abgebrochen (ID ist der Hash ihrer Zeile), nach einem Notfall neu begonnen. */
    private const VOID = 'void';

    private const RESTARTED = 'restarted';

    /** @var array<string, list<string>> */
    private static array $targets = [];

    /** @var array<string, Closure(list<string>, ?string): int> */
    private static array $callbacks = [];

    /** Eingerichtet, sobald ein gültiger Schlüssel gesetzt ist. */
    public static function enabled(): bool
    {
        return self::file()->enabled();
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
        if (! self::enabled()) {
            Log::warning('eduksx.erasure.disabled', ['kind' => $kind]);

            return null;
        }

        $entry = new ErasureEntry($kind, $id, ($at ?? CarbonImmutable::now())->utc(), $reason);
        ErasureGuard::append($entry->toArray());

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
     * @param  (Closure(list<string>, ?string): int)|null  $callback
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
     *
     * @throws ErasureRegisterUnavailable
     */
    public static function apply(?CarbonImmutable $backupCreatedAt = null, ?string $connection = null): array
    {
        $header = self::file()->header();
        if ($backupCreatedAt !== null && $backupCreatedAt->lessThan($header['since'])) {
            throw new ErasureRegisterUnavailable('Die Sicherung ist älter als der Stichtag des Löschregisters; Wiederherstellen nur über den Notfallweg N3.');
        }

        ErasureGuard::assertComplete($connection);

        return self::applyAll($connection);
    }

    /**
     * Notfallweg (#653), wenn das Register fehlt, gekürzt oder unlesbar ist (KONZEPT-NOTFALL N1, N3): anwenden, was sich noch
     * lesen lässt, und damit ein neues beginnen, mit heutigem Stichtag; ältere Sicherungen sind danach gesperrt. Das bisherige
     * bleibt in einem Unterordner. Was fehlte, gleicht der Betrieb von Hand mit Ident und den Gesuchen ab.
     *
     * @param  string  $reference  Geschäftsnummer des Auftrags
     * @param  bool  $keyLost  der Schlüssel des bisherigen Registers ist verloren: Dessen Einträge lassen sich nicht mehr anwenden
     * @return array{applied: array<string, int>, entries: int}
     *
     * @throws ErasureRegisterUnavailable
     */
    public static function recover(string $reference, bool $keyLost = false): array
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9.\/_-]{2,59}$/D', $reference) !== 1) {
            throw new InvalidArgumentException('Die Geschäftsnummer besteht aus 3 bis 60 Buchstaben, Ziffern und . / _ -, ohne Namen und Adressen.');
        }
        if (! self::enabled()) {
            throw new ErasureRegisterUnavailable('Löschregister: Der Schlüssel (EDUKSX_ERASURE_KEY) fehlt oder ist ungültig. Zuerst den bisherigen Schlüssel einsetzen; nur wenn er verloren ist, einen neuen.');
        }
        ErasureGuard::forget();
        if (ErasureGuard::status() !== ErasureGuard::BROKEN) {
            throw new ErasureRegisterUnavailable('Löschregister: Der Notfallweg ist nicht nötig, das Register ist vollständig und lesbar.');
        }
        if (! $keyLost && self::file()->tipNeedsOtherKey()) {
            throw new ErasureRegisterUnavailable('Löschregister: Die letzte Zeile gehört zu einem anderen Schlüssel. Den bisherigen einsetzen (auch unter eduksx.erasure.previous_keys); nur wenn er verloren ist, mit --schluessel-verloren.');
        }
        // was sich bis zur ersten unlesbaren Zeile lesen lässt, zuerst anwenden: Bricht es ab, bleibt das bisherige Register stehen
        $entries = [];
        try {
            foreach (self::file()->read() as $hash => $data) {
                if (($data['kind'] ?? null) === self::VOID) {
                    unset($entries[is_string($data['id'] ?? null) ? $data['id'] : '']);
                } elseif (($data['kind'] ?? null) !== self::RESTARTED) {
                    $entries[$hash] = self::entry($data);
                }
            }
        } catch (ErasureRegisterUnavailable) {
            // der Rest ist verloren
        }
        $counts = self::erase(self::ids($entries), null);
        // immer neu beginnen, auch bei gültiger Kette: Der neue Stichtag sperrt Sicherungen von vor den verlorenen Löschungen,
        // und die erste Zeile zeigt, dass davor etwas fehlen kann
        self::file()->archive();
        self::file()->initialize();
        self::file()->append(self::line(self::RESTARTED, $reference));
        foreach ($entries as $entry) {
            self::file()->append($entry->toArray());
        }
        ErasureGuard::applyUntil(self::file()->position());
        if (SecurityLog::installed()) {
            SecurityLog::step('erasure.recovered', null, 'ok', null, ['rows' => array_sum($counts), 'entries' => count($entries)], $reference, new Actor('console'));
        }

        return ['applied' => $counts, 'entries' => count($entries)];
    }

    /**
     * Zeile einer abgebrochenen Löschung widerrufen.
     *
     * @internal
     *
     * @return array{0: string, 1: string} Hash der Zeile davor und der eigenen
     */
    public static function void(string $line): array
    {
        return self::file()->append(self::line(self::VOID, $line));
    }

    /**
     * Begann das Register nach einem Notfall neu ({@see recover()})?
     *
     * @internal
     */
    public static function restarted(): bool
    {
        if (self::file()->started()) {
            foreach (self::file()->read() as $data) {
                return ($data['kind'] ?? null) === self::RESTARTED;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    private static function line(string $kind, string $id): array
    {
        $now = CarbonImmutable::now('UTC')->toIso8601ZuluString();

        return ['kind' => $kind, 'id' => $id, 'at' => $now, 'reason' => $kind, 'w' => $now];
    }

    /**
     * Wie viele Zeilen {@see apply()} je Ziel in der Datenbank löschen würde; ändert nichts.
     *
     * @return array<string, int>
     *
     * @throws ErasureRegisterUnavailable
     */
    public static function preview(): array
    {
        ErasureGuard::assertComplete();

        return self::erase(self::ids(self::read()), null, true);
    }

    /**
     * @param  iterable<ErasureEntry>  $entries
     * @return array<string, array<string, true>>
     */
    private static function ids(iterable $entries): array
    {
        $ids = [];
        foreach ($entries as $entry) {
            $ids[$entry->kind][$entry->id] = true;
        }

        return $ids;
    }

    /** @return array<string, int> */
    private static function applyAll(?string $connection): array
    {
        $guarded = $connection === null || self::isDefault($connection);
        $counts = [];
        for ($i = 0; $i < 5; $i++) {
            $position = self::file()->position();   // vor dem Lesen: was danach dazukommt, verlangt eine weitere Runde
            foreach (self::erase(self::ids(self::read()), $connection) as $target => $count) {
                $counts[$target] = ($counts[$target] ?? 0) + $count;
            }
            // kam während des Anwendens eine Löschung dazu: nochmals, sonst bliebe sie der Datenbank unbekannt
            if (! $guarded || ErasureGuard::applyUntil($position, $connection)) {
                break;
            }
        }

        return $counts;
    }

    /**
     * @param  array<string, array<string, true>>  $ids
     * @return array<string, int>
     */
    private static function erase(array $ids, ?string $connection, bool $count = false): array
    {
        $schema = Schema::connection($connection);
        $db = DB::connection($connection);
        $counts = [];
        try {
            // alles oder nichts: ein Fehler mitten im Lauf hinterlässt keinen Teilstand in der Datenbank
            $db->transaction(function () use ($ids, $schema, $db, $count, &$counts): void {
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
                            $counts[$target] += $count ? $query->count() : $query->delete();
                        }
                    }
                }
            });
            if ($count) {
                return $counts;
            }
            foreach (array_keys($ids) as $kind) {
                if (isset(self::$callbacks[$kind])) {
                    $counts[$kind.':extern'] = (self::$callbacks[$kind])(array_map('strval', array_keys($ids[$kind])), $connection);   // die Verbindung zählt mit Row-Level Security (#566)
                }
            }
            // leerbare Angaben im Sicherheitsprotokoll nachholen (DB-Standard A7a Regel 10 f), z. B. Datensatz-Referenzen der
            // eingeschränkten Bearbeitung; nur in der Verbindung, in die das Protokoll schreibt
            if (self::isDefault($connection) && $ids !== []) {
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

    /** Dieselbe Datenbank wie jene der Anwendung, auch über einen anderen Zugang (#566)? */
    private static function isDefault(?string $connection): bool
    {
        $of = fn (?string $name): array => array_map(fn (string $key): mixed => DB::connection($name)->getConfig($key), ['driver', 'host', 'port', 'database']);

        return $connection === null || $connection === DB::getDefaultConnection() || ($of($connection) === $of(null) && RowSecurity::supported(DB::connection($connection)));
    }

    /**
     * Ganzes Register lesen und prüfen: Kette, Schlüssel, Format. Wirft bei jeder Abweichung.
     *
     * @return array{since: string, entries: int, files: int, kinds: array<string, int>}
     */
    public static function verify(): array
    {
        $header = self::file()->header();
        $kinds = [];
        $count = 0;
        foreach (self::read() as $entry) {
            $kinds[$entry->kind] = ($kinds[$entry->kind] ?? 0) + 1;
            $count++;
        }
        ksort($kinds);

        return ['since' => $header['since']->toIso8601ZuluString(), 'entries' => $count, 'files' => self::file()->count(), 'kinds' => $kinds];
    }

    /**
     * Register einrichten: Ordner und Kopf mit Stichtag anlegen (oder bestehenden Kopf behalten).
     *
     * @return array{since: string, created: bool}
     */
    public static function initialize(): array
    {
        return self::file()->initialize();
    }

    /**
     * Zeilen für die Systemseite (eingebaute Prüfung `erasure`): eingerichtet, lesbar, getrennte Ablage. Feste Hinweise
     * ohne Pfad und ohne Schlüssel.
     *
     * @return list<array{name: string, status: string, hint: string, public?: string}>
     */
    public static function health(): array
    {
        if (! self::enabled()) {
            return [['name' => 'Eingerichtet', 'status' => 'warning', 'hint' => 'EDUKSX_ERASURE_KEY fehlt: Löschungen werden nicht registriert, Wiederherstellen aus Sicherungen ist gesperrt.']];
        }
        try {
            $status = self::verify();
            $rows = [['name' => 'Eingerichtet', 'status' => 'ok', 'hint' => "{$status['entries']} Einträge seit ".CarbonImmutable::parse($status['since'])->format('d.m.Y')]];
        } catch (ErasureRegisterUnavailable $e) {
            $rows = [['name' => 'Eingerichtet', 'status' => 'error', 'hint' => $e->getMessage().' Einrichten: eduksx:loeschregister --einrichten.', 'public' => 'Das Löschregister ist nicht lesbar oder nicht eingerichtet. Einrichten: eduksx:loeschregister --einrichten.']];
        }
        $status = ErasureGuard::active() ? ErasureGuard::status() : null;
        $rows[] = match (true) {
            $status === ErasureGuard::OK => ['name' => 'Datenbank', 'status' => 'ok', 'hint' => ErasureGuard::MESSAGES[$status]],
            $status !== null => ['name' => 'Datenbank', 'status' => 'error', 'hint' => ErasureGuard::MESSAGES[$status]],
            default => ['name' => 'Datenbank', 'status' => 'warning', 'hint' => 'Der Wächter ist aus: Eine Datenbank, die ohne eduksx:wiederherstellen zurückkommt, bleibt unbemerkt (Migration eduksx-erasure-migrations, EDUKSX_ERASURE_GUARD).'],
        };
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

    /** @return iterable<ErasureEntry> ohne Zeilen abgebrochener Löschungen */
    public static function read(): iterable
    {
        $void = [];
        foreach (self::file()->read() as $data) {
            if (($data['kind'] ?? null) === self::VOID) {
                $void[(string) ($data['id'] ?? '')] = true;
            }
        }
        foreach (self::file()->read() as $hash => $data) {
            if (! isset($void[$hash]) && ! in_array($data['kind'] ?? null, [self::VOID, self::RESTARTED], true)) {
                yield self::entry($data);
            }
        }
    }

    /** @param  array<array-key, mixed>  $data */
    private static function entry(array $data): ErasureEntry
    {
        if (! is_string($data['kind'] ?? null) || ! is_string($data['id'] ?? null) || ! is_string($data['at'] ?? null) || ! is_string($data['reason'] ?? null)) {
            throw new ErasureRegisterUnavailable('Löschregister enthält eine Zeile, die sich nicht entschlüsseln lässt.');
        }

        return new ErasureEntry($data['kind'], $data['id'], CarbonImmutable::parse($data['at'])->utc(), $data['reason']);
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
        if (preg_match(self::KIND_PATTERN, $kind) !== 1 || in_array($kind, [self::VOID, self::RESTARTED], true)) {
            throw new InvalidArgumentException("Art «{$kind}» passt nicht zum Muster (Kleinbuchstaben, z. B. person).");
        }
    }

    /** @internal */
    public static function file(): SealedRegister
    {
        return new SealedRegister('Löschregister', self::FORMAT, self::directory(), 'eduksx.erasure', 'EDUKSX_ERASURE_KEY', 'eduksx-erasure');
    }
}
