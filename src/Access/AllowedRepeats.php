<?php

namespace EduKSX\Core\Access;

use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gleiche erlaubte Zugriffe einer Person mit einem fachlichen Plattformrecht zusammenfassen (docs/KONZEPT-ROLLEN.md
 * E105, F105; Architektur RO23; #379): Der erste Zugriff steht sofort im Sicherheitsprotokoll, Wiederholungen im
 * Zeitfenster werden gezählt und beim Abschluss ein Eintrag mit Anzahl. So entsteht aus normaler Redaktionsarbeit kein
 * lückenloses Verhaltensprotokoll (E33).
 *
 * Es gibt nie weniger als einen gesicherten Eintrag je Fenster (E68): Ein Fenster öffnet erst, wenn der erste Eintrag
 * geschrieben ist, und nie in einer offenen Transaktion, weil der Eintrag mit ihr zurückgerollt werden könnte. Lässt
 * sich eine Wiederholung nicht zählen (Cache nicht erreichbar, Sperre nicht erhalten), wird sie einzeln geschrieben.
 *
 * Die Zähler sind von denen der Ablehnungen ({@see AccessAudit::deniedOnce()}) getrennt, damit sie einander nie
 * verdrängen.
 *
 * @internal
 */
final class AllowedRepeats
{
    private const ACTION = 'access.decision.allowed';

    private const INDEX = 'eduksx.access.allowed.open';

    /** Sekunden, die ein Zähler höchstens im Cache liegt: länger als jedes Fenster und als der Abstand des Befehls. */
    private const TTL = 172800;

    /** Sekunden, die die Löschmarke eines vergessenen Kontos gilt: länger als jede laufende Anfrage. */
    private const MARK_TTL = 600;

    /** Höchstzahl offener Zähler; darüber steht jeder Zugriff einzeln im Protokoll. */
    private const MAX = 5000;

    /**
     * Darf ein erlaubter Zugriff mit diesem Recht zusammengefasst werden? Nur fachliche Rechte der Plattform von
     * Personen, ohne besonders schützenswerte Daten, erhöhten Schutz, Freigabe oder Export. Fehlt eine Angabe oder ist
     * sie unlesbar: nein.
     *
     * @param  array<array-key, mixed>  $manifest
     */
    public static function combinable(array $manifest, string $ability, string $actor): bool
    {
        $definition = is_array($manifest['abilities'] ?? null) ? ($manifest['abilities'][$ability] ?? null) : null;

        return $actor === RoleClaim::PERSON
            && is_array($definition)
            && AccessManifest::context($manifest, $ability) === 'platform'
            && ($definition['category'] ?? null) === 'functional'
            && ($definition['protection'] ?? null) === 'privileged'
            && ($definition['sensitive'] ?? null) === false
            && ($definition['approval'] ?? null) === false
            && ($definition[AccessManifest::ELEVATED] ?? false) === false
            && ! str_starts_with(substr($ability, (int) strrpos($ability, '.') + 1), 'export')
            && ! str_starts_with($ability, 'access.')
            && ! str_starts_with($ability, 'backups.');
    }

    /** Zeitfenster in Minuten; 0 = jeder Zugriff einzeln. */
    public static function window(): int
    {
        $minutes = config('eduksx.security_log.allowed_window_minutes', 60);

        return is_int($minutes) ? max(0, min(1440, $minutes)) : 60;
    }

    /**
     * Schlüssel des Zählers als Hash: Organisation, Akteur, Recht, Grund, Zuweisungen, Konfigurationsversion und Kontext.
     * Eine neue Zuweisung oder Konfiguration ergibt so einen neuen Eintrag.
     *
     * @param  array{0: string, 1: string|null}  $actor
     * @param  array<string, mixed>  $details
     */
    public static function key(?string $organization, array $actor, array $details): ?string
    {
        if (self::window() === 0) {
            return null;
        }
        ksort($details);

        return 'eduksx.access.allowed.'.hash('sha256', (string) json_encode([$organization, $actor, $details], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Wiederholung im laufenden Fenster zählen. False: Der Zugriff ist einzeln zu schreiben. Ein abgelaufenes Fenster
     * wird vorher abgeschlossen; scheitert dieser Eintrag, bleibt der Zähler, und der Zugriff wird verweigert (E68).
     */
    public static function counted(string $key): bool
    {
        $counted = false;
        $expired = null;
        self::guarded($key, function () use ($key, &$counted, &$expired): void {
            $state = self::state($key);
            if ($state === null || self::forgotten($state['actor'][1], $state['details'])) {
                return;
            }
            $now = now()->getTimestamp();
            if ($now - $state['from'] < self::window() * 60) {
                $counted = Cache::put($key, [...$state, 'count' => $state['count'] + 1, 'last' => $now], self::TTL);

                return;
            }
            if (DB::transactionLevel() === 0) {
                Cache::forget($key);   // wer das Fenster abschliesst, schreibt den Eintrag; scheitert er, kommt der Zähler zurück
                $expired = $state;
            }
        });
        if ($expired !== null) {
            self::close($key, $expired);
        }

        return $counted;
    }

    /**
     * Fenster öffnen, nachdem der erste Eintrag gesichert ist.
     *
     * @param  array{0: string, 1: string|null}  $actor
     * @param  array<string, mixed>  $details
     */
    public static function open(string $key, ?string $organization, array $actor, array $details): void
    {
        if (DB::transactionLevel() > 0) {
            return;   // der Eintrag könnte noch zurückgerollt werden: weiter einzeln schreiben
        }
        // zuerst ins Verzeichnis, damit Befehl und Kontolöschung jeden offenen Zähler finden
        if (! self::index($key, true)) {
            return;
        }
        self::guarded($key, function () use ($key, $organization, $actor, $details): void {
            if (self::state($key) === null && ! self::forgotten($actor[1], $details)) {
                Cache::put($key, ['from' => now()->getTimestamp(), 'last' => null, 'count' => 0, 'organization' => $organization, 'actor' => $actor, 'details' => $details], self::TTL);
            }
        });
    }

    /**
     * Abgelaufene Fenster abschliessen (täglicher Befehl).
     *
     * @return int Anzahl der geschriebenen Einträge
     */
    public static function flush(): int
    {
        if (! SecurityLog::installed()) {
            return 0;
        }
        $written = 0;
        foreach (self::keys() as $key) {
            $expired = null;
            $done = self::guarded($key, function () use ($key, &$expired): void {
                $state = self::state($key);
                if ($state !== null && now()->getTimestamp() - $state['from'] >= self::window() * 60) {
                    Cache::forget($key);
                    $expired = $state;
                }
            });
            if ($expired !== null) {
                $written += self::close($key, $expired);
            }
            if ($done && self::state($key) === null) {
                self::index($key, false);
                if (Cache::has($key)) {
                    self::index($key, true);   // inzwischen neu geöffnet
                }
            }
        }

        return $written;
    }

    /**
     * Offene Zähler eines Kontos verwerfen, ohne Eintrag (Kontolöschung).
     *
     * @param  bool  $exact  Kennung aus Ident: nur in genau dieser Schreibweise
     * @return int Anzahl der verworfenen Zähler
     */
    public static function drop(string $account, bool $exact = false): int
    {
        $dropped = 0;
        if ($account !== '') {
            // wer gleichzeitig zählt oder abschliesst, schreibt die vergessene Kennung nicht zurück
            Cache::put(self::mark($exact ? $account : strtolower($account)), true, self::MARK_TTL);
        }
        foreach ($account === '' ? [] : self::keys() as $key) {
            $state = self::state($key);
            foreach ($state === null ? [] : [$state['actor'][1], $state['details']['by'] ?? null] as $value) {
                if (is_string($value) && ($exact ? $value === $account : strtolower($value) === strtolower($account))) {
                    self::guarded($key, fn () => Cache::forget($key));
                    Cache::forget($key);   // auch ohne Sperre
                    self::index($key, false);
                    $dropped++;
                    break;
                }
            }
        }

        return $dropped;
    }

    /**
     * Wiederholungen als ein Eintrag festhalten; ohne Wiederholung kein Eintrag. Scheitert er, kommt der Zähler zurück.
     *
     * @param  array{from: int, last: int|null, count: int, organization: string|null, actor: array{0: string, 1: string|null}, details: array<string, mixed>}  $state
     */
    private static function close(string $key, array $state): int
    {
        if ($state['count'] < 1 || self::forgotten($state['actor'][1], $state['details'])) {
            return 0;
        }
        try {
            SecurityLog::step(self::ACTION, null, 'ok', $state['organization'], [
                ...$state['details'], 'repeated' => $state['count'], 'window_from' => self::time($state['from']), 'last_at' => self::time($state['last'] ?? $state['from']),
            ], null, new Actor(...$state['actor']));
        } catch (Throwable $e) {
            self::guarded($key, fn () => Cache::add($key, $state, self::TTL));
            throw $e;
        }

        return 1;
    }

    /**
     * Wurde das Konto eben vergessen ({@see drop()})?
     *
     * @param  array<string, mixed>  $details
     */
    private static function forgotten(?string $actor, array $details): bool
    {
        foreach ([$actor, $details['by'] ?? null] as $value) {
            if (is_string($value) && (Cache::has(self::mark($value)) || Cache::has(self::mark(strtolower($value))))) {
                return true;
            }
        }

        return false;
    }

    /** Löschmarke im Cache: nur ein Hash, keine Kennung im Klartext. */
    private static function mark(string $account): string
    {
        return 'eduksx.access.allowed.forgotten.'.hash('sha256', $account);
    }

    private static function time(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }

    /** @return array{from: int, last: int|null, count: int, organization: string|null, actor: array{0: string, 1: string|null}, details: array<string, mixed>}|null */
    private static function state(string $key): ?array
    {
        $state = Cache::get($key);
        $actor = is_array($state) ? ($state['actor'] ?? null) : null;
        if (! is_array($state) || ! is_int($state['from'] ?? null) || ! is_int($state['count'] ?? null) || ! is_array($state['details'] ?? null)
            || ! is_array($actor) || ! is_string($actor[0] ?? null)) {
            return null;
        }
        /** @var array<string, mixed> $details */
        $details = $state['details'];

        return [
            'from' => $state['from'],
            'last' => is_int($state['last'] ?? null) ? $state['last'] : null,
            'count' => $state['count'],
            'organization' => is_string($state['organization'] ?? null) ? $state['organization'] : null,
            'actor' => [$actor[0], is_string($actor[1] ?? null) ? $actor[1] : null],
            'details' => $details,
        ];
    }

    /** @return list<string> */
    private static function keys(): array
    {
        $open = Cache::get(self::INDEX, []);

        return array_map(strval(...), array_keys(is_array($open) ? $open : []));
    }

    /** Zähler im Verzeichnis führen; false, wenn es voll oder nicht erreichbar ist. */
    private static function index(string $key, bool $open): bool
    {
        $stored = false;
        self::guarded(self::INDEX, function () use ($key, $open, &$stored): void {
            $list = array_fill_keys(self::keys(), true);
            if ($open && ! isset($list[$key]) && count($list) >= self::MAX) {
                return;
            }
            if ($open) {
                $list[$key] = true;
            } else {
                unset($list[$key]);
            }
            $stored = Cache::put(self::INDEX, $list, self::TTL);
        });

        return $stored;
    }

    /**
     * Unter einer Sperre ausführen, wenn der Cache Sperren kennt. False, wenn der Schritt nicht lief oder der Cache
     * versagte; der Zugriff wird dann einzeln geschrieben.
     */
    private static function guarded(string $name, Closure $step): bool
    {
        try {
            if (Cache::getStore() instanceof LockProvider) {
                $lock = Cache::lock($name.'.lock', 5);
                if ($lock instanceof Lock) {
                    $lock->betweenBlockedAttemptsSleepFor(20);   // häufiger Weg: kurz warten statt 250 ms
                }
                $lock->block(1, $step);
            } else {
                $step();
            }

            return true;
        } catch (Throwable $e) {
            Log::warning('eduksx.access_audit.counter_failed', ['exception' => $e::class]);

            return false;
        }
    }
}
