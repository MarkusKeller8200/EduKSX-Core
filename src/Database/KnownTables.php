<?php

namespace EduKSX\Core\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use WeakMap;

/**
 * Gibt es die Tabelle? Ein Ja bleibt je Verbindung gemerkt, damit Prüfungen bei jeder Anfrage das Schema nicht mehrmals
 * lesen; ein Nein wird jedes Mal neu geprüft, damit eine nachgeholte Migration sofort zählt.
 *
 * @internal
 */
final class KnownTables
{
    /** @var WeakMap<Connection, array<string, true>>|null */
    private static ?WeakMap $known = null;

    public static function has(string $table): bool
    {
        $connection = DB::connection();
        self::$known ??= new WeakMap;
        $known = self::$known[$connection] ?? [];
        if (isset($known[$table])) {
            return true;
        }
        if (! Schema::hasTable($table)) {
            return false;
        }
        self::$known[$connection] = [...$known, $table => true];

        return true;
    }
}
