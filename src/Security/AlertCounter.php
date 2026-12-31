<?php

namespace EduKSX\Core\Security;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Zähler für {@see Alerts} und die Kontosperre in `Auth\LoginThrottle` (#298, #385): nur im Zwischenspeicher, nie in der Datenbank.
 * Konto, Adresse und Datensatz stehen dort nur als HMAC mit dem App-Schlüssel, je Zähler verschieden. Ein Zähler deckt ein
 * gleitendes Zeitfenster ab und verfällt mit ihm, spätestens nach 24 Stunden; {@see forget()} löscht alle Zähler eines Kontos.
 *
 * @internal
 */
final class AlertCounter
{
    private const PREFIX = 'eduksx.alerts.';

    private const PURPOSE = 'eduksx-alerts';

    private const DAY = 86400;

    /** Höchstzahl der Zähler, die das Löschen eines Kontos findet; weitere verfallen mit ihrem Zeitfenster. */
    private const INDEXED = 100;

    /**
     * Zählen und den Stand im Zeitfenster zurückgeben. Mit `$distinct` zählt jeder Wert einmal, höchstens `$cap` verschiedene;
     * ohne zählt jeder Aufruf.
     *
     * @param  list<string>|null  $distinct
     */
    public static function add(string $owner, string $name, int $minutes, ?array $distinct = null, int $cap = 1000): int
    {
        $key = self::key($owner, $name);
        $window = min(self::DAY, max(1, $minutes) * 60);
        $total = 0;
        self::locked($key, function () use ($key, $owner, $window, $distinct, $cap, &$total): void {
            $stored = Cache::get($key);
            $now = now()->getTimestamp();
            $state = [];
            $last = 0;
            foreach (is_array($stored) ? $stored : [] as $entry => $value) {
                if (is_array($value) && is_int($value[0] ?? null) && is_int($value[1] ?? null) && $value[0] > $now - $window) {
                    $state[(string) $entry] = [$value[0], $value[1]];
                    $last = max($last, $value[0]);
                }
            }
            if ($distinct === null) {
                $entry = 'm'.intdiv($now, 60);
                $state[$entry] = [$now, ($state[$entry][1] ?? 0) + 1];
            }
            foreach ($distinct ?? [] as $value) {
                $entry = substr(PseudonymousKey::of(self::PURPOSE.'-value', $key.'|'.$value), 0, 24);
                if (isset($state[$entry]) || count($state) < $cap) {
                    $state[$entry] = [$now, 1];
                }
            }
            Cache::put($key, $state, $window);
            $total = array_sum(array_column($state, 1));
            if (intdiv($last, 3600) !== intdiv($now, 3600)) {   // neu oder in dieser Stunde zum ersten Mal: Sonst überlebt ein Dauerzähler sein Verzeichnis
                self::index($owner, $key);
            }
        });

        return $total;
    }

    /** Höchstens einmal je Zeitspanne wahr, z. B. eine Meldung je Muster und Konto in der Stunde. */
    public static function once(string $owner, string $name, int $seconds): bool
    {
        $key = self::key($owner, 'once.'.$name);
        if (! Cache::add($key, 1, min(self::DAY, $seconds))) {
            return false;
        }
        self::index($owner, $key);

        return true;
    }

    /** Vermerk bis zu einem Zeitpunkt (Unix-Zeit), z. B. die Kontosperre. */
    public static function until(string $owner, string $name, int $timestamp): void
    {
        $key = self::key($owner, 'until.'.$name);
        Cache::put($key, $timestamp, min(self::DAY, max(1, $timestamp - now()->getTimestamp())));
        self::index($owner, $key);
    }

    /** Sekunden bis zum Ende eines Vermerks von {@see until()}, 0 = keiner. */
    public static function remaining(string $owner, string $name): int
    {
        $until = Cache::get(self::key($owner, 'until.'.$name));

        return is_int($until) ? max(0, $until - now()->getTimestamp()) : 0;
    }

    public static function drop(string $owner, string $name): void
    {
        Cache::forget(self::key($owner, $name));
    }

    /** Zähler eines weiteren Schlüssels mit dem Konto löschen: Fehlanmeldungen zählen nach der Eingabe, nicht nach dem Konto. */
    public static function link(string $owner, string $other): void
    {
        self::index($owner, self::indexKey($other));
    }

    /** Alle Zähler und Vermerke eines Kontos löschen. */
    public static function forget(string $owner): int
    {
        return self::clear(self::indexKey($owner), true);
    }

    private static function clear(string $index, bool $follow): int
    {
        $dropped = 0;
        $keys = Cache::pull($index);
        foreach (is_array($keys) ? array_keys($keys) : [] as $key) {
            if (str_starts_with((string) $key, self::PREFIX.'of.')) {
                $dropped += $follow ? self::clear((string) $key, false) : 0;
            } else {
                $dropped += Cache::forget((string) $key) ? 1 : 0;
            }
        }

        return $dropped;
    }

    private static function index(string $owner, string $key): void
    {
        $index = self::indexKey($owner);
        self::locked($index, function () use ($index, $key): void {
            $keys = Cache::get($index);
            $keys = is_array($keys) ? $keys : [];
            unset($keys[$key]);
            $keys[$key] = true;
            Cache::put($index, array_slice($keys, -self::INDEXED, null, true), self::DAY);
        });
    }

    private static function key(string $owner, string $name): string
    {
        return self::PREFIX.PseudonymousKey::of(self::PURPOSE, $name.'|'.$owner);
    }

    private static function indexKey(string $owner): string
    {
        return self::PREFIX.'of.'.PseudonymousKey::of(self::PURPOSE.'-index', $owner);
    }

    /** @param  Closure(): void  $step */
    private static function locked(string $name, Closure $step): void
    {
        if (! Cache::getStore() instanceof LockProvider) {
            $step();

            return;
        }
        try {
            Cache::lock($name.'.lock', 5)->block(1, $step);
        } catch (LockTimeoutException) {
            $step();   // lieber ungenau gezählt als eine Anmeldung aufgehalten
        }
    }
}
