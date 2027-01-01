<?php

namespace EduKSX\Core\Erasure;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Register ausserhalb der Datenbank, nur anhängend, ausser beim Kürzen ({@see replace()}): verschlüsselte Zeilen in Monatsdateien, jede mit dem Hash der Zeile
 * davor. Gemeinsamer Bau des Löschregisters ({@see ErasureRegister}, DB-Standard B3) und des Ruheregisters der lokalen
 * Zuweisungen (`Access\RestRegister`, #442); jedes hat eigenen Ordner, eigenen Schlüssel und eigenes Format. Was eine
 * Zeile enthält und was sie bewirkt, legt das Register selbst fest.
 *
 * Meldungen sind feste Texte ohne Pfad, Schlüssel oder Inhalt.
 *
 * @internal
 */
final class SealedRegister
{
    private const HEADER = 'register.json';

    /** Zeigt, dass eine Datenbank ihren Stand zu diesem Register schon führte ({@see ErasureGuard}). */
    private const MARK = 'waechter';

    /**
     * @param  string  $label  Name des Registers für Meldungen
     * @param  string  $config  Stelle der Konfiguration mit `key` und `previous_keys`
     * @param  string  $keyName  Variable der Umgebung mit dem Schlüssel, für Meldungen
     * @param  string  $prefix  Vorsatz für die Kennung des Schlüssels
     */
    public function __construct(
        private readonly string $label,
        private readonly string $format,
        private readonly string $directory,
        private readonly string $config,
        private readonly string $keyName,
        private readonly string $prefix,
    ) {}

    /** Eingerichtet, sobald ein gültiger Schlüssel gesetzt ist. */
    public function enabled(): bool
    {
        return $this->key() !== null;
    }

    /**
     * Zeile anhängen; gibt den Hash der Zeile davor und den eigenen zurück. Angehängt wird immer an die Datei des laufenden Monats.
     *
     * @param  array<string, string>  $payload
     * @return array{0: string, 1: string}
     *
     * @throws ErasureRegisterUnavailable
     */
    public function append(array $payload): array
    {
        $key = $this->key();
        if ($key === null) {
            throw $this->unavailable("ist nicht eingerichtet ({$this->keyName} fehlt oder ist ungültig).");
        }
        $this->ensureHeader();
        // eine Sperre für das ganze Register: die Kette läuft über die Monatsdateien hinweg
        $lock = @fopen($this->directory.'/register.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw $this->unavailable('ist gesperrt.');
        }
        // die Datei richtet sich nach dem Zeitpunkt des Schreibens, nie nach dem Inhalt: angehängt wird nur an die neueste
        $file = $this->directory.'/register-'.CarbonImmutable::now('UTC')->format('Y-m').'.jsonl';
        $handle = @fopen($file, 'c+b');
        if ($handle === false) {
            flock($lock, LOCK_UN);
            fclose($lock);
            throw $this->unavailable('ist nicht beschreibbar.');
        }
        try {
            @chmod($file, 0600);
            $newer = array_filter($this->files(), fn (string $f): bool => strcmp($f, $file) > 0);
            if ($newer !== []) {
                throw $this->unavailable('enthält eine Datei aus der Zukunft; Uhrzeit des Servers prüfen.');
            }
            $stat = fstat($handle);
            if ($stat === false) {
                throw $this->unavailable('nicht lesbar.');
            }
            $size = max(0, (int) $stat['size']);
            if ($size > 0) {
                fseek($handle, -1, SEEK_END);
                if (fread($handle, 1) !== "\n") {
                    throw $this->unavailable('endet mit einer unvollständigen Zeile.');
                }
            }
            $previous = $this->lastLine($file);
            $prev = $previous !== null ? hash('sha256', $previous) : $this->previousFileHash($file);
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $plain = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $line = (string) json_encode([
                'v' => 1,
                'k' => $this->keyId($key),
                'p' => $prev,
                'b' => base64_encode($nonce.sodium_crypto_secretbox($plain, $nonce, $key)),
            ], JSON_UNESCAPED_SLASHES);
            fseek($handle, 0, SEEK_END);
            if (fwrite($handle, $line."\n") !== strlen($line) + 1 || ! fflush($handle)) {
                // halbe Zeile zurücknehmen, sonst wäre jede weitere Zeile unlesbar
                ftruncate($handle, $size);
                throw $this->unavailable('ist nicht beschreibbar.');
            }
        } finally {
            fclose($handle);
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return [$prev, hash('sha256', $line)];
    }

    /**
     * Alle Zeilen lesen und dabei Kette, Schlüssel und Form prüfen: Hash der Zeile → Inhalt.
     *
     * @return iterable<string, array<array-key, mixed>>
     *
     * @throws ErasureRegisterUnavailable
     */
    public function read(): iterable
    {
        $expected = $this->header()['hash'];
        $keys = $this->keys();
        foreach ($this->files() as $file) {
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                throw $this->unavailable('ist nicht lesbar.');
            }
            try {
                while (($raw = fgets($handle)) !== false) {
                    $line = rtrim($raw, "\n");
                    if ($line === '') {
                        continue;
                    }
                    $data = $this->decode($line, $expected, $keys);
                    $expected = hash('sha256', $line);
                    yield $expected => $data;
                }
            } finally {
                fclose($handle);
            }
        }
    }

    /**
     * Hash der letzten Zeile, ohne Einträge der des Kopfs.
     *
     * @throws ErasureRegisterUnavailable
     */
    public function position(): string
    {
        return $this->previousFileHash($this->directory.'/register-~');
    }

    /**
     * Passt ein Schlüssel zur letzten Zeile? Die ganze Kette prüft {@see read()}.
     *
     * @throws ErasureRegisterUnavailable
     */
    public function assertTipReadable(): void
    {
        foreach (array_reverse($this->files()) as $file) {
            $line = $this->lastLine($file);
            if ($line !== null) {
                $row = json_decode($line, true);
                $this->decode($line, is_array($row) && is_string($row['p'] ?? null) ? $row['p'] : '', $this->keys());

                return;
            }
        }
    }

    /** Nennt die letzte Zeile einen Schlüssel, der nicht eingesetzt ist? */
    public function tipNeedsOtherKey(): bool
    {
        foreach (array_reverse($this->files()) as $file) {
            $line = $this->lastLine($file);
            if ($line !== null) {
                $row = json_decode($line, true);

                return is_array($row) && is_string($row['k'] ?? null) && ! isset($this->keys()[$row['k']]);
            }
        }

        return false;
    }

    public function mark(): void
    {
        $file = $this->directory.'/'.self::MARK;
        if (is_dir($this->directory) && ! is_file($file)) {
            @touch($file);
            @chmod($file, 0600);
        }
    }

    public function marked(): bool
    {
        return is_file($this->directory.'/'.self::MARK);
    }

    /** Ist ein Register angefangen (Kopf oder Einträge vorhanden)? */
    public function started(): bool
    {
        return is_file($this->directory.'/'.self::HEADER) || $this->files() !== [];
    }

    /**
     * Bisheriges Register in einen Unterordner legen, damit ein neues beginnt. Es bleibt erhalten und lesbar.
     *
     * @return string|null Unterordner; null ohne bisheriges Register
     *
     * @throws ErasureRegisterUnavailable
     */
    public function archive(): ?string
    {
        if (! $this->started()) {
            return null;
        }
        $target = $this->directory.'/alt-'.CarbonImmutable::now('UTC')->format('Ymd-His').'-'.bin2hex(random_bytes(2));
        if (! @mkdir($target, 0700)) {
            throw $this->unavailable('ist nicht beschreibbar.');
        }
        // der Kopf zuerst: Endet der Prozess hier, gilt das Register sofort als unlesbar und nicht als unversehrt
        foreach ([$this->directory.'/'.self::HEADER, ...$this->files()] as $file) {
            if (is_file($file) && ! @rename($file, $target.'/'.basename($file))) {
                foreach (glob($target.'/*') ?: [] as $moved) {
                    @rename($moved, $this->directory.'/'.basename($moved));   // ganz oder gar nicht
                }
                @rmdir($target);
                throw $this->unavailable('ist nicht beschreibbar.');
            }
        }

        return $target;
    }

    /**
     * {@see archive()} rückgängig machen; das inzwischen begonnene Register kommt seinerseits in einen Unterordner.
     *
     * @throws ErasureRegisterUnavailable
     */
    public function restore(string $archive): void
    {
        $this->archive();
        $this->takeFrom($archive);
        @rmdir($archive);
    }

    /** Dateien aus einem Unterordner übernehmen, den Kopf zuletzt; vorhandene nie überschreiben. */
    private function takeFrom(string $source): void
    {
        foreach ([...(glob($source.'/register-*.jsonl') ?: []), $source.'/'.self::HEADER] as $file) {
            $target = $this->directory.'/'.basename($file);
            if (is_file($target) || ! @rename($file, $target)) {
                throw $this->unavailable('ist nicht beschreibbar.');
            }
        }
    }

    /**
     * Fehlt der Kopf, weil ein Prozess mitten in {@see archive()} oder {@see replace()} endete: das bisherige Register
     * zurückholen, aber nur, wenn es genau mit dieser Zeile endet.
     *
     * @throws ErasureRegisterUnavailable
     */
    public function recover(string $position): bool
    {
        if (is_file($this->directory.'/'.self::HEADER)) {
            return false;
        }
        $archives = glob($this->directory.'/alt-*', GLOB_ONLYDIR) ?: [];
        rsort($archives);
        foreach ($archives as $archive) {
            if (! is_file($archive.'/'.self::HEADER)) {
                continue;
            }
            $kept = new self($this->label, $this->format, $archive, $this->config, $this->keyName, $this->prefix);
            if (hash_equals($position, $kept->position())) {
                $this->restore($archive);

                return true;
            }
            $names = array_map(basename(...), $kept->files());
            $here = $this->files();
            if ($here !== [] && array_intersect($names, array_map(basename(...), $here)) === [] && hash_equals($position, $this->position())) {
                $this->takeFrom($archive);   // nur ein Teil war schon verschoben
                @rmdir($archive);

                return true;
            }

            return false;   // nur das jüngste kommt in Frage
        }

        return false;
    }

    /**
     * Register durch ein neu geschriebenes ersetzen (Kürzen). Das neue entsteht vollständig daneben; das bisherige kommt in einen
     * Unterordner, bis der Aufrufer es mit {@see discard()} vernichtet oder mit {@see restore()} zurückholt.
     *
     * @param  list<array<string, string>>  $payloads
     * @param  CarbonImmutable  $since  neuer Stichtag
     * @return string Unterordner mit dem bisherigen Register
     *
     * @throws ErasureRegisterUnavailable
     */
    public function replace(array $payloads, CarbonImmutable $since): string
    {
        $draft = $this->directory.'/neu-'.bin2hex(random_bytes(4));
        $next = new self($this->label, $this->format, $draft, $this->config, $this->keyName, $this->prefix);
        $archive = null;
        try {
            $next->ensureHeader($since);
            foreach ($payloads as $payload) {
                $next->append($payload);
            }
            foreach ([...$next->files(), $draft.'/'.self::HEADER] as $file) {
                self::sync($file);   // auf dem Datenträger, bevor das bisherige weicht
            }
            $archive = $this->archive() ?? throw $this->unavailable('ist nicht erreichbar.');
            $this->takeFrom($draft);
        } catch (Throwable $e) {
            if ($archive !== null) {
                $this->restore($archive);
            }
            throw $e;
        } finally {
            self::remove($draft);
        }

        return $archive;
    }

    /** Unterordner aus {@see archive()} oder {@see replace()} endgültig löschen. */
    public function discard(string $archive): void
    {
        if (dirname($archive) === $this->directory && preg_match('/^alt-\d{8}-\d{6}-[0-9a-f]{4}$/D', basename($archive)) === 1) {
            self::remove($archive);
        }
    }

    /** @return int Anzahl abgelöster Register, die vor diesem Zeitpunkt abgelöst und nun gelöscht wurden */
    public function discardBefore(CarbonImmutable $before): int
    {
        $count = 0;
        foreach (glob($this->directory.'/alt-*', GLOB_ONLYDIR) ?: [] as $archive) {
            $at = preg_match('/^alt-(\d{8}-\d{6})-/', basename($archive), $m) === 1 ? CarbonImmutable::createFromFormat('Ymd-His', $m[1], 'UTC') : null;
            if ($at instanceof CarbonImmutable && $at->lessThan($before)) {
                $this->discard($archive);
                $count += is_dir($archive) ? 0 : 1;
            }
        }

        return $count;
    }

    /** Entwürfe aus {@see replace()} löschen, die nach einem harten Abbruch liegen blieben. Nur mit einem vollständigen Register aufrufen. */
    public function discardDrafts(): void
    {
        foreach (glob($this->directory.'/neu-*', GLOB_ONLYDIR) ?: [] as $draft) {
            if (preg_match('/^neu-[0-9a-f]{8}$/D', basename($draft)) === 1) {
                self::remove($draft);
            }
        }
    }

    private static function sync(string $file): void
    {
        $handle = @fopen($file, 'r+b');
        if ($handle !== false) {
            fsync($handle);
            fclose($handle);
        }
    }

    /** Nur die Dateien eines Registers löschen; liegt sonst etwas im Ordner, bleibt er stehen. */
    private static function remove(string $directory): void
    {
        foreach ([...(glob($directory.'/register-*.jsonl') ?: []), $directory.'/'.self::HEADER, $directory.'/register.lock'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        if (is_dir($directory)) {
            @rmdir($directory);
        }
    }

    /**
     * Ordner und Kopf mit Stichtag anlegen oder den bestehenden Kopf behalten.
     *
     * @return array{since: string, created: bool}
     *
     * @throws ErasureRegisterUnavailable
     */
    public function initialize(): array
    {
        if ($this->key() === null) {
            throw $this->unavailable("ist nicht eingerichtet ({$this->keyName} fehlt oder ist ungültig).");
        }
        $created = $this->ensureHeader();

        return ['since' => $this->header()['since']->toIso8601ZuluString(), 'created' => $created];
    }

    /**
     * @return array{since: CarbonImmutable, hash: string}
     *
     * @throws ErasureRegisterUnavailable
     */
    public function header(): array
    {
        if ($this->key() === null) {
            throw $this->unavailable("ist nicht eingerichtet ({$this->keyName} fehlt oder ist ungültig).");
        }
        $path = $this->directory.'/'.self::HEADER;
        $raw = is_file($path) ? @file_get_contents($path) : false;
        if (! is_string($raw)) {
            throw $this->unavailable('ist nicht erreichbar (Kopf fehlt).');
        }
        $data = json_decode($raw, true);
        if (! is_array($data) || ($data['format'] ?? null) !== $this->format || ! is_string($data['since'] ?? null)) {
            throw $this->unavailable('ist nicht lesbar (Kopf ungültig).');
        }
        try {
            $since = CarbonImmutable::parse($data['since'])->utc();
        } catch (Throwable) {
            throw $this->unavailable('ist nicht lesbar (Kopf ungültig).');
        }

        return ['since' => $since, 'hash' => hash('sha256', $raw)];
    }

    /** Anzahl der Monatsdateien. */
    public function count(): int
    {
        return count($this->files());
    }

    /** @return bool angelegt */
    private function ensureHeader(?CarbonImmutable $since = null): bool
    {
        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw $this->unavailable('ist nicht beschreibbar.');
        }
        $path = $this->directory.'/'.self::HEADER;
        if (is_file($path)) {
            return false;
        }
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            if (is_file($path)) {
                return false; // gleichzeitig angelegt
            }
            throw $this->unavailable('ist nicht beschreibbar.');
        }
        @chmod($path, 0600);
        fwrite($handle, (string) json_encode(['format' => $this->format, 'since' => ($since ?? CarbonImmutable::now('UTC'))->utc()->toIso8601ZuluString()], JSON_UNESCAPED_SLASHES)."\n");
        fclose($handle);

        return true;
    }

    /**
     * @param  array<string, string>  $keys  Kennung → Schlüssel
     * @return array<array-key, mixed>
     */
    private function decode(string $line, string $expected, array $keys): array
    {
        $row = json_decode($line, true);
        if (! is_array($row) || ($row['v'] ?? null) !== 1 || ! is_string($row['p'] ?? null) || ! is_string($row['k'] ?? null) || ! is_string($row['b'] ?? null)) {
            throw $this->unavailable('enthält eine unlesbare Zeile.');
        }
        if (! hash_equals($expected, $row['p'])) {
            throw $this->unavailable('ist verändert (Kette unterbrochen).');
        }
        $key = $keys[$row['k']] ?? null;
        if ($key === null) {
            throw new ErasureRegisterUnavailable("{$this->label}: Schlüssel einer Zeile fehlt ({$this->keyName} bzw. frühere Schlüssel).");
        }
        $raw = base64_decode($row['b'], true);
        $plain = is_string($raw) && strlen($raw) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
            ? sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key)
            : false;
        $data = is_string($plain) ? json_decode($plain, true) : null;
        if (! is_array($data)) {
            throw $this->unavailable('enthält eine Zeile, die sich nicht entschlüsseln lässt.');
        }

        return $data;
    }

    /** @return list<string> Monatsdateien in zeitlicher Reihenfolge */
    private function files(): array
    {
        $files = glob($this->directory.'/register-*.jsonl') ?: [];
        sort($files);

        return $files;
    }

    /** Hash der letzten Zeile der Datei vor $file oder, wenn es keine gibt, des Kopfs. */
    private function previousFileHash(string $file): string
    {
        $before = array_values(array_filter($this->files(), fn (string $f): bool => strcmp($f, $file) < 0));
        for ($i = count($before) - 1; $i >= 0; $i--) {
            $line = $this->lastLine($before[$i]);
            if ($line !== null) {
                return hash('sha256', $line);
            }
        }

        return $this->header()['hash'];
    }

    private function lastLine(string $file): ?string
    {
        clearstatcache(true, $file);
        $size = (int) @filesize($file);
        if ($size === 0) {
            return null;
        }
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            throw $this->unavailable('ist nicht lesbar.');
        }
        $length = min($size, 8192);
        fseek($handle, -$length, SEEK_END);
        $tail = (string) fread($handle, $length);
        fclose($handle);
        $lines = array_values(array_filter(explode("\n", $tail), fn (string $l): bool => $l !== ''));

        return $lines === [] ? null : $lines[count($lines) - 1];
    }

    private function key(): ?string
    {
        return self::decodeKey(config($this->config.'.key'));
    }

    /** @return array<string, string> Kennung → Schlüssel, der aktuelle zuerst */
    private function keys(): array
    {
        $keys = [];
        foreach ([config($this->config.'.key'), ...(array) config($this->config.'.previous_keys', [])] as $value) {
            $key = self::decodeKey($value);
            if ($key !== null) {
                $keys[$this->keyId($key)] ??= $key;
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

    private function keyId(string $key): string
    {
        return substr(hash('sha256', $this->prefix.'|'.$key), 0, 16);
    }

    private function unavailable(string $problem): ErasureRegisterUnavailable
    {
        return new ErasureRegisterUnavailable($this->label.' '.$problem);
    }
}
