<?php

namespace EduKSX\Core\Database;

use Carbon\CarbonImmutable;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;

/**
 * Abgelaufene Zeilen der Tabelle `cache` entfernen (#525). Laravel löscht sie im Treiber `database` erst beim nächsten Lesen
 * desselben Schlüssels; Zähler der Drosselung liest danach niemand mehr. Der Core plant den Lauf täglich ein
 * (`eduksx-cache-prune`). Liegt der Zwischenspeicher nicht in der Datenbank, geschieht nichts: Redis und Memcached löschen selbst.
 *
 * @internal
 */
final class CacheTable
{
    /** @return int Anzahl entfernter Zeilen */
    public static function prune(): int
    {
        $removed = 0;
        // der Speicher der Drosselung kann ein anderer sein als der allgemeine
        foreach (array_unique(array_filter([config('cache.default'), config('cache.limiter')], is_string(...))) as $name) {
            $store = Cache::store($name)->getStore();
            if (! $store instanceof DatabaseStore) {
                continue;
            }
            $config = (array) config('cache.stores.'.$name);
            $table = is_string($config['table'] ?? null) ? $config['table'] : 'cache';
            $locks = is_string($config['lock_table'] ?? null) ? $config['lock_table'] : 'cache_locks';
            $now = CarbonImmutable::now()->getTimestamp();
            $removed += $store->getConnection()->table($table)->where('expiration', '<=', $now)->delete();
            $locking = $store->getLockConnection();
            if ($locking instanceof Connection && $locking->getSchemaBuilder()->hasTable($locks)) {
                $removed += $locking->table($locks)->where('expiration', '<=', $now)->delete();
            }
        }

        return $removed;
    }
}
