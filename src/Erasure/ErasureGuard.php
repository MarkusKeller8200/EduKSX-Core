<?php

namespace EduKSX\Core\Erasure;

use Carbon\CarbonImmutable;
use EduKSX\Core\Database\KnownTables;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Wächter über Löschregister und Datenbank (#653, DB-Standard B3): bemerkt eine Datenbank, die ohne `eduksx:wiederherstellen`
 * aus einer Sicherung zurückkam, und hält das Modul an, bis das Register angewendet ist.
 *
 * Die Datenbank merkt sich die letzte Zeile des Registers, die sie kennt ({@see TABLE}):
 *
 * - {@see OK}: Sie kennt die letzte Zeile, oder eine Löschung läuft gerade.
 * - {@see PENDING}: Das Register ist weiter als sie, oder sie kennt es nicht, obwohl es Einträge hat. Abhilfe:
 *   `eduksx:loeschregister --anwenden`.
 * - {@see BROKEN}: Das Register fehlt, ist gekürzt oder unlesbar. Anwenden hilft nicht; Notfallweg mit
 *   `eduksx:loeschregister --notfall=<Geschäftsnummer>`. Gilt auch, wenn die Datenbank ein Register nicht kennt, das nach einem
 *   Notfall neu begann: Was vorher gelöscht wurde, steht darin nicht vollständig.
 *
 * Solange nicht OK: `/health` meldet `deletion_register` «fail» (503), Anfragen erhalten 503, Zeitplan und Warteschlange
 * warten. Ausnahmen je Modul unter `eduksx.erasure_guard`. Von selbst wendet der Core das Register nie an: Das Zurückspielen
 * könnte noch laufen. Nicht bemerkt wird eine Sicherung, seit der nichts gelöscht wurde; mit ihr kommt auch niemand zurück.
 *
 * @experimental
 */
final class ErasureGuard
{
    public const TABLE = 'erasure_register_state';

    public const OK = 'ok';

    public const PENDING = 'pending';

    public const BROKEN = 'broken';

    /** Meldungen ohne Einzelheiten, auch für `/health`. */
    public const MESSAGES = [
        self::OK => 'Das Löschregister ist angewendet.',
        self::PENDING => 'Das Löschregister ist nicht angewendet: nach allen Migrationen eduksx:loeschregister --anwenden.',
        self::BROKEN => 'Das Löschregister fehlt, ist gekürzt oder nicht lesbar: Notfallweg nötig.',
    ];

    /** So viele Sekunden darf eine Zeile der Datenbank unbekannt sein: Sie steht vor dem Abschluss der Löschung im Register. */
    private const TOLERANCE = 30;

    /** So viele Sekunden gilt eine Antwort im selben Prozess; eigene Schritte verwerfen sie. */
    private const MEMO = 1.0;

    private const MEMO_KEY = 'eduksx.erasure-guard.status';

    /**
     * Eingeschaltet, und die Tabelle ist da oder war es schon? Eine Sicherung aus der Zeit vor der Tabelle hält so ebenfalls an;
     * davon zeugt eine Datei neben dem Register. Ist die Datenbank nicht erreichbar, zählt nur, ob es ein Register gibt.
     */
    public static function active(): bool
    {
        if (! (bool) config('eduksx.erasure_guard.enabled', true)) {
            return false;
        }
        try {
            return KnownTables::has(self::TABLE) || ErasureRegister::file()->marked();
        } catch (Throwable) {
            return ErasureRegister::file()->enabled() || ErasureRegister::file()->started();
        }
    }

    /** Darf das Modul arbeiten? */
    public static function applied(): bool
    {
        return ! self::active() || self::status() === self::OK;
    }

    /** @return self::OK|self::PENDING|self::BROKEN */
    public static function status(): string
    {
        $memo = app()->bound(self::MEMO_KEY) ? app(self::MEMO_KEY) : null;
        if (is_array($memo) && hrtime(true) - $memo['at'] < self::MEMO * 1e9) {
            return $memo['status'];
        }
        try {
            $status = self::check();
        } catch (Throwable $e) {
            // nicht feststellbar heisst anhalten; den Grund nennt das Protokoll
            Log::warning('eduksx.erasure.guard_failed', ['exception' => $e::class]);
            $status = self::BROKEN;
        }
        app()->instance(self::MEMO_KEY, ['at' => hrtime(true), 'status' => $status]);

        return $status;
    }

    /**
     * Gemerkte Antwort verwerfen.
     *
     * @internal
     */
    public static function forget(): void
    {
        app()->forgetInstance(self::MEMO_KEY);
    }

    /** Läuft dieser geplante Lauf auch, solange das Register nicht angewendet ist (`eduksx.erasure_guard.tasks`)? */
    public static function allows(ScheduledEvent $task): bool
    {
        return in_array((string) $task->description, (array) config('eduksx.erasure_guard.tasks', []), true) || self::applied();
    }

    /**
     * Zeile anhängen und der Datenbank merken, in derselben Transaktion wie die Löschung.
     *
     * @internal
     *
     * @param  array<string, string>  $payload
     *
     * @throws ErasureRegisterUnavailable
     */
    public static function append(array $payload): void
    {
        $register = ErasureRegister::file();
        $payload['w'] = CarbonImmutable::now('UTC')->toIso8601ZuluString();   // wann geschrieben; `at` ist der Zeitpunkt der Löschung
        if (! KnownTables::has(self::TABLE)) {
            $register->append($payload);

            return;
        }
        self::forget();
        DB::transaction(function () use ($register, $payload): void {
            // eine nach der anderen, bis zum Abschluss der äusseren Transaktion; die Sperre zeigt zugleich, dass die Löschung läuft
            $known = self::position(null, true);
            if ($known !== null) {
                $register->header();   // begonnen, aber der Kopf fehlt: nicht still neu beginnen
            } elseif (! $register->started()) {
                $register->initialize();
            }
            [$before, $after] = $register->append($payload);
            $current = hash_equals($known ?? $register->header()['hash'], $before);
            DB::afterRollBack(fn () => self::undo($current ? [$known] : [], $after));
            if ($current) {   // sonst bleibt der Rückstand sichtbar
                self::settle($after);
            }
        });
    }

    /**
     * Die Löschung ist abgebrochen: ihre Zeile im Register widerrufen, sonst löschte sie das nächste Anwenden doch, und der
     * Datenbank nachtragen, sonst gälte sie als zurückgespielt. Scheitert das, hält der Wächter das Modul an.
     *
     * @param  list<string|null>  $known  Stand der Datenbank vor der Löschung; leer, wenn sie schon vorher zurücklag
     */
    private static function undo(array $known, string $line): void
    {
        self::forget();
        // nur ein Teilschritt ist abgebrochen: erst nachführen, wenn feststeht, was aus dem ganzen wird
        if (DB::transactionLevel() > 0 && ! app('db.transactions')->callbackApplicableTransactions()->isEmpty()) {
            DB::afterCommit(fn () => self::undo($known, $line));
            DB::afterRollBack(fn () => self::undo($known, $line));

            return;
        }
        // eigene Transaktion am Laravel-Verwalter vorbei, wie beim Ruheregister: DB::transaction() führte hier auch die
        // afterCommit-Schritte der abgebrochenen Transaktion aus
        $pdo = DB::connection()->getPdo();
        $own = ! $pdo->inTransaction();
        try {
            if ($own) {
                $pdo->beginTransaction();
            }
            $position = self::position(null, true);
            [$before, $after] = ErasureRegister::void($line);
            if (in_array($position, [...$known, $before], true)) {
                self::settle($after);
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($own) {
                rescue(fn () => $pdo->rollBack(), null, false);
            }
            Log::warning('eduksx.erasure.guard_not_undone', ['exception' => $e::class]);
        }
    }

    /**
     * Lässt sich das Register auf diese Datenbank anwenden? Nicht, wenn sie eine Zeile kennt, die darin fehlt.
     *
     * @internal
     *
     * @throws ErasureRegisterUnavailable
     */
    public static function assertComplete(?string $connection = null): void
    {
        $known = Schema::connection($connection)->hasTable(self::TABLE) ? self::position($connection) : null;
        if ($known === null && ErasureRegister::restarted()) {
            throw new ErasureRegisterUnavailable('Das Löschregister begann nach einem Notfall neu, und die Datenbank kennt es nicht: Was vorher gelöscht wurde, steht darin nicht vollständig. Nur über den Notfallweg (eduksx:loeschregister --notfall=<Geschäftsnummer>).');
        }
        if ($known !== null && self::unknownSince($known) === false) {
            throw new ErasureRegisterUnavailable('Das Löschregister ist gekürzt oder ersetzt: Die Datenbank kennt eine Zeile, die darin fehlt. Nur über den Notfallweg (eduksx:loeschregister --notfall=<Geschäftsnummer>).');
        }
    }

    /**
     * Nach dem Anwenden: Die Datenbank kennt das Register bis zu dieser Zeile. False, wenn seither eine dazukam.
     *
     * @internal
     */
    public static function applyUntil(string $position, ?string $connection = null): bool
    {
        self::forget();
        if (! Schema::connection($connection)->hasTable(self::TABLE)) {
            return true;
        }

        return DB::connection($connection)->transaction(function () use ($position, $connection): bool {
            self::position($connection, true);
            if (! hash_equals($position, ErasureRegister::file()->position())) {
                return false;
            }
            self::settle($position, $connection);

            return true;
        });
    }

    /** @return self::OK|self::PENDING|self::BROKEN */
    private static function check(): string
    {
        $register = ErasureRegister::file();
        if (! KnownTables::has(self::TABLE)) {
            return self::PENDING;   // Datenbank aus der Zeit vor der Tabelle (siehe active()): migrieren und anwenden
        }
        $known = self::position();
        if (! $register->enabled()) {
            return $known !== null || $register->started() ? self::BROKEN : self::OK;   // begonnen, aber der Schlüssel fehlt
        }
        if (! $register->started()) {
            return $known !== null ? self::BROKEN : self::OK;   // noch nie eingerichtet: nichts, wohinter sie liegen könnte
        }
        try {
            $register->assertTipReadable();
            $header = $register->header()['hash'];
            if (hash_equals($known ?? $header, $register->position())) {
                return self::OK;
            }
            if (self::running()) {
                return self::OK;
            }
            $known = self::position();   // neu gelesen: Die Löschung kann eben abgeschlossen sein
            if ($known === null && ErasureRegister::restarted()) {
                return self::BROKEN;
            }
            $unknown = self::unknownSince($known ?? $header);
        } catch (ErasureRegisterUnavailable) {
            return self::BROKEN;
        }

        return match (true) {
            $unknown === false => self::BROKEN,
            $unknown === null, $unknown->diffInSeconds(CarbonImmutable::now('UTC'), true) <= self::TOLERANCE => self::OK,
            default => self::PENDING,
        };
    }

    /** Hält eine laufende Löschung die Zeile gesperrt? Nur PostgreSQL kann es sagen; sonst gilt die Toleranz. */
    private static function running(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql' && DB::table(self::TABLE)->where('id', 1)->exists()
            && DB::table(self::TABLE)->where('id', 1)->lock('for share skip locked')->first(['id']) === null;
    }

    /**
     * Wann die erste Zeile geschrieben wurde, die die Datenbank nicht kennt; null, wenn sie alle kennt; false, wenn ihre letzte
     * Zeile im Register fehlt.
     *
     * @throws ErasureRegisterUnavailable
     */
    private static function unknownSince(string $known): CarbonImmutable|false|null
    {
        $register = ErasureRegister::file();
        $found = hash_equals($known, $register->header()['hash']);
        foreach ($register->read() as $hash => $entry) {
            if ($found) {
                // vor 0.21.0 geschriebene Zeilen nennen den Zeitpunkt nicht und gelten als alt
                return is_string($entry['w'] ?? null) ? CarbonImmutable::parse($entry['w']) : CarbonImmutable::createFromTimestampUTC(0);
            }
            $found = hash_equals($known, $hash);
        }

        return $found ? null : false;
    }

    private static function settle(string $position, ?string $connection = null): void
    {
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
        $table = DB::connection($connection)->table(self::TABLE);
        $table->clone()->insertOrIgnore(['id' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $table->clone()->where('id', 1)->update(['position' => $position, 'updated_at' => $now]);
        ErasureRegister::file()->mark();
    }

    /** @param  bool  $lock  die Zeile bis zum Abschluss der Transaktion sperren */
    private static function position(?string $connection = null, bool $lock = false): ?string
    {
        $position = DB::connection($connection)->table(self::TABLE)->where('id', 1)->when($lock, fn ($query) => $query->lockForUpdate())->value('position');

        return is_string($position) && $position !== '' ? $position : null;
    }
}
