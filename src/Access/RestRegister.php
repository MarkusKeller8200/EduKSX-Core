<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use Closure;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use EduKSX\Core\Erasure\SealedRegister;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\ManagesIdentityLinks;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use stdClass;
use Throwable;

/**
 * Ruheregister ausserhalb der Datenbank (Architektur KONZEPT-ROLLEN §8h MX6; docs/KONZEPT-ROLLEN.md F108 m; #442): Eine
 * zurückgespielte Sicherung darf keine ruhende Zuweisung wecken und keine gelöste Verknüpfung zurückbringen.
 *
 * 1. Gebaut wie das Löschregister ({@see SealedRegister}), mit eigenem Ordner und eigenem Schlüssel
 *    (`EDUKSX_REST_REGISTER_KEY`). Eine Zeile nennt nur Art, ID und Zeitpunkt, nie Rolle, Grund oder Kennung aus Ident.
 * 2. Was schützt (ruhen, verknüpft, von Ident geführt, entzogen), steht vor dem Abschluss der Transaktion im Register;
 *    was lockert (gelöst, freigegeben), erst danach. Lässt sich ein eingerichtetes Register nicht schreiben, scheitert
 *    der schützende Schritt.
 * 3. Die Datenbank merkt sich die letzte Zeile, die sie kennt. Liegt sie zurück, kommt sie aus einer Sicherung: Dann
 *    wirken lokale Zuweisungen nur für Notfallkonten ({@see paused()}), bis das Register angewendet ist und der
 *    Bestandsabgleich einmal gelungen ist (M5). Das gilt auch, wenn jemand ohne `eduksx:wiederherstellen`
 *    zurückspielt.
 * 4. Kennt die Datenbank das Register gar nicht oder passt die Kette nicht, hilft nur ein ausdrücklicher Auftrag:
 *    `eduksx:ruheregister --alles-ruhen` lässt alle lokalen Zuweisungen ruhen.
 *
 * 5. Der tägliche Lauf kürzt das Register ({@see shorten()}, #559), sobald der Betrieb die Aufbewahrung seiner Sicherungen
 *    einträgt (`eduksx.rest_register.backup_days`); ohne diese Angabe nie.
 *
 * @experimental
 */
final class RestRegister
{
    public const FORMAT = 'eduksx-rest-register/1';

    /** Eine Zeile: letzte bekannte Zeile des Registers und offener Pflichtlauf. */
    public const TABLE = 'access_rest_register';

    /** Zuweisung ruht. */
    public const ASSIGNMENT = 'assignment';

    /** Plattformrolle ruht. */
    public const PLATFORM = 'platform_assignment';

    /** Plattformrolle entzogen, die von allein nie endet (Rolle eines Notfallkontos). */
    public const REVOKED = 'platform_revoked';

    /** Konto mit Ident verknüpft bzw. nicht mehr verknüpft. */
    public const LINKED = 'linked';

    public const UNLINKED = 'unlinked';

    /** Ident führt die Organisation bzw. führt sie nicht mehr. */
    public const LED = 'led';

    public const RELEASED = 'released';

    /** Organisation von Ident auf die lokale Anmeldung zurückgekehrt (KONZEPT-ANMELDUNG AU4, #632). */
    public const RETURNED = 'returned';

    /** Zeile aus einem abgebrochenen Schritt: gilt nicht. Die ID ist der Hash der Zeile. */
    private const VOID = 'void';

    private const KINDS = [self::ASSIGNMENT, self::PLATFORM, self::REVOKED, self::LINKED, self::UNLINKED, self::LED, self::RELEASED, self::RETURNED];

    /** Beim Kürzen: ID einer Zeile ohne Inhalt; sie hält nur eine Stelle im Register fest ({@see plan()}). */
    private const MARK = '-';

    /** So viele Tage bleiben Einträge mindestens (KONZEPT-DATENSICHERUNG SI14; Frist ZU PRÜFEN, EduKSX-Architektur #22). */
    public const MIN_DAYS = 30;

    /** Warum der Pflichtlauf offen ist: Sicherung zurückgespielt bzw. nur alles ruhen gelassen. */
    private const RESTORED = 'restored';

    private const RESTED = 'rested';

    /** So viele Sekunden darf die Datenbank zurückliegen: Eine Anfrage schreibt die Zeile vor dem Abschluss ihrer Transaktion. */
    private const TOLERANCE = 30;

    /** So viele Sekunden gilt die Antwort von {@see paused()} im selben Prozess; eigene Schritte verwerfen sie. */
    private const MEMO = 1.0;

    public static function enabled(): bool
    {
        return self::file()->enabled() && KnownTables::has(self::TABLE);
    }

    /**
     * Voraussetzung für die Produktion (M7, A5): eigener Schlüssel, eigene Ablage ausserhalb des Speichers des Moduls und
     * mit `--einrichten` begonnen. Ein späterer Ausfall der Ablage zählt nicht dazu; er sperrt nur ({@see paused()}).
     */
    public static function ready(): bool
    {
        return self::memo('ready', fn (): bool => self::separate() && KnownTables::has(self::TABLE) && (self::position() !== null || self::file()->started()));
    }

    /** Eigener Schlüssel und eigener Ordner, nicht jene des Löschregisters, ausserhalb der Anwendung und ihres Speichers? */
    public static function separate(): bool
    {
        $path = config('eduksx.rest_register.path');
        if (! self::file()->enabled() || ! is_string($path) || $path === '' || str_contains($path, '..') || config('eduksx.rest_register.key') === config('eduksx.erasure.key')) {
            return false;
        }
        $erasure = config('eduksx.erasure.path');
        $path = realpath($path) ?: $path;
        foreach ([storage_path(), base_path(), is_string($erasure) && $erasure !== '' ? $erasure : storage_path()] as $other) {
            if (str_starts_with(rtrim($path, '/').'/', rtrim(realpath($other) ?: $other, '/').'/')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Gelten die Regeln dieses Bausteins? Mit Ident immer; danach, solange das Register eingerichtet ist oder die Datenbank
     * eines kennt: Das Ruhen überdauert das Ausschalten, auch wenn der Schlüssel verloren geht (MX6).
     */
    private static function applies(): bool
    {
        if (! KnownTables::has(self::TABLE)) {
            return false;
        }
        if (AccessState::connected() || self::file()->enabled()) {
            return true;
        }
        $row = self::row();

        return ($row !== null && ($row->position !== null || $row->pending_at !== null)) || self::file()->started();
    }

    public static function directory(): string
    {
        $configured = config('eduksx.rest_register.path');

        return rtrim(is_string($configured) && $configured !== '' ? $configured : storage_path('app/eduksx/ruheregister'), '/');
    }

    /**
     * Schützenden Schritt festhalten, in der Transaktion des Schritts. Ohne eingerichtetes Register geschieht nichts.
     *
     * @internal
     *
     * @throws ErasureRegisterUnavailable
     * @throws InvalidArgumentException
     */
    public static function record(string $kind, string $id, ?CarbonImmutable $at = null, ?string $identId = null): void
    {
        if (! KnownTables::has(self::TABLE) || (self::position() === null && ! self::file()->started())) {
            return;   // noch nicht eingerichtet: Der Zustandsbefehl meldet es
        }
        if (! self::file()->enabled()) {
            throw new ErasureRegisterUnavailable('Ruheregister: begonnen, aber der Schlüssel (EDUKSX_REST_REGISTER_KEY) fehlt oder ist ungültig.');
        }
        if (! in_array($kind, self::KINDS, true) || $id === '' || strlen($id) > 255 || preg_match('/[\s@]/', $id) === 1) {
            throw new InvalidArgumentException('Ruheregister: Art oder Kennung ungültig.');
        }
        DB::transaction(function () use ($kind, $id, $at, $identId): void {
            // eine nach der anderen, bis zum Abschluss der äusseren Transaktion: Sonst kennte die Datenbank eine Zeile nicht,
            // die ein gleichzeitiger Schritt gerade anhängt, und gälte als zurückgespielt
            $known = self::position(true) ?? throw new ErasureRegisterUnavailable('Ruheregister: Die Datenbank kennt dieses Register nicht. Mit «eduksx:ruheregister --alles-ruhen» neu beginnen.');
            self::file()->header();   // eingerichtet, aber der Kopf fehlt: nicht still neu beginnen
            [$before, $after] = self::append($kind, $id, $at, $identId);
            // lag sie schon vorher zurück, darf der Abbruch das nicht verdecken
            $expected = hash_equals($known, $before) ? $known : null;
            DB::afterRollBack(fn () => self::undo($expected, $after));
            if (hash_equals($known, $before)) {   // sonst bleibt der Rückstand sichtbar
                self::settle($after);
            }
        });
    }

    /** @return array{0: string, 1: string} Hash der Zeile davor und der eigenen */
    private static function append(string $kind, string $id, ?CarbonImmutable $at = null, ?string $identId = null): array
    {
        self::forget();
        $now = CarbonImmutable::now()->utc();

        return self::file()->append(['kind' => $kind, 'id' => $id, 'at' => ($at ?? $now)->utc()->toIso8601ZuluString(), 'w' => $now->toIso8601ZuluString(),
            ...($identId !== null ? ['ident' => $identId] : [])]);
    }

    /**
     * Der Schritt ist abgebrochen, seine Zeile gilt nicht: im Register vermerken und die Datenbank nachführen. Scheitert
     * das, gilt die Datenbank als zurückliegend; das sperrt, gibt aber nie Rechte.
     */
    private static function undo(?string $known, string $line): void
    {
        // nur ein Teilschritt ist abgebrochen: erst nachführen, wenn feststeht, was aus dem ganzen wird
        if (DB::transactionLevel() > 0 && ! self::outermost()) {
            DB::afterCommit(fn () => self::undo($known, $line));
            DB::afterRollBack(fn () => self::undo($known, $line));

            return;
        }
        // eigene Transaktion am Laravel-Verwalter vorbei: DB::transaction() führte hier auch die afterCommit-Schritte der
        // abgebrochenen Transaktion aus
        $pdo = DB::connection()->getPdo();
        $own = ! $pdo->inTransaction();
        try {
            if ($own) {
                $pdo->beginTransaction();
            }
            $position = self::position(true);
            [$before, $after] = self::append(self::VOID, $line);
            if ($position !== null && in_array($position, [$known, $before], true)) {
                self::settle($after);
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($own) {
                rescue(fn () => $pdo->rollBack(), null, false);   // ohne Wirkung, wenn schon der Beginn scheiterte
            }
            Log::warning('eduksx.rest_register.not_undone', ['error' => class_basename($e)]);
        }
    }

    /** Läuft keine Transaktion, auf deren Abschluss sich warten lässt (in Tests zählt die umschliessende nicht)? */
    private static function outermost(): bool
    {
        return app('db.transactions')->callbackApplicableTransactions()->isEmpty();
    }

    /**
     * Lockernden Schritt festhalten, erst nach dem Abschluss der Transaktion. Scheitert das, bleibt es beim strengeren
     * Eintrag; der Schritt selbst gilt.
     *
     * @param  (Closure(): bool)|null  $when  nach dem Abschluss geprüft; ohne Angabe immer
     *
     * @internal
     */
    public static function recordAfterCommit(string $kind, string $id, ?Closure $when = null): void
    {
        DB::afterCommit(function () use ($kind, $id, $when): void {
            if ($when !== null && ! $when()) {
                return;
            }
            try {
                self::record($kind, $id);
            } catch (ErasureRegisterUnavailable|InvalidArgumentException $e) {
                Log::warning('eduksx.rest_register.not_written', ['kind' => $kind, 'error' => $e->getMessage()]);
            }
        });
    }

    /**
     * Register einrichten und den heutigen Stand festhalten: was schon ruht, wer verknüpft ist, was Ident führt.
     *
     * @return array{since: string, created: bool}
     *
     * @throws ErasureRegisterUnavailable
     */
    public static function initialize(): array
    {
        if (! KnownTables::has(self::TABLE)) {
            throw new ErasureRegisterUnavailable('Ruheregister: Tabelle fehlt (php artisan vendor:publish --tag=eduksx-access-assignment-migrations, dann migrate).');
        }

        $created = false;
        try {
            return DB::transaction(function () use (&$created): array {
                $known = self::position(true);
                if ($known !== null || self::file()->started()) {
                    self::file()->header();   // fehlt nur der Kopf: nicht still einen neuen anlegen
                }
                $result = self::file()->initialize();
                $created = $result['created'];
                if ($known !== null) {
                    return $result;
                }
                if (! $created && self::file()->count() > 0) {
                    throw new ErasureRegisterUnavailable('Ruheregister: Die Datenbank kennt dieses Register nicht; sie stammt aus einer älteren Sicherung. Mit «--alles-ruhen» neu beginnen.');
                }
                self::settle(self::file()->position());
                self::baseline();

                return $result;
            });
        } catch (Throwable $e) {
            if ($created) {
                self::file()->archive();   // angefangen, aber nicht übernommen: beim nächsten Mal von vorn
            }
            throw $e;
        }
    }

    /**
     * Wirken lokale Zuweisungen vorübergehend nur für Notfallkonten (MX6, M5)? Ja, solange nach dem Zurückspielen der
     * Pflichtlauf offen ist, das Register weiter ist als die Datenbank oder es sich nicht lesen lässt.
     */
    public static function paused(): bool
    {
        if (! self::applies()) {
            return false;
        }

        return self::memo('paused', function (): bool {
            $row = self::row();

            return ($row !== null && $row->pending_at !== null) || self::behind();
        });
    }

    /** @param  callable(): bool  $answer */
    private static function memo(string $name, callable $answer): bool
    {
        $key = self::class.'.'.$name;
        $memo = app()->bound($key) ? app($key) : null;
        if (is_array($memo) && hrtime(true) - $memo['at'] < self::MEMO * 1e9) {
            return $memo['answer'] === true;
        }
        $value = $answer();
        app()->instance($key, ['at' => hrtime(true), 'answer' => $value]);

        return $value;
    }

    /**
     * Gemerkte Antworten verwerfen.
     *
     * @internal
     */
    public static function forget(): void
    {
        app()->forgetInstance(self::class.'.paused');
        app()->forgetInstance(self::class.'.ready');
    }

    /** Kennt die Datenbank die letzte Zeile des Registers nicht, oder ist es nicht lesbar? */
    public static function behind(): bool
    {
        if (! KnownTables::has(self::TABLE)) {
            return false;
        }
        $known = self::position();
        if (! self::file()->enabled()) {
            return $known !== null || self::file()->started();   // begonnen, aber der Schlüssel fehlt: nicht lesbar
        }
        if ($known === null) {
            return self::file()->started();   // noch nie eingerichtet: nichts, wohinter sie liegen könnte
        }
        try {
            $header = self::file()->header()['hash'];   // fehlt der Kopf, ist das Register nicht brauchbar
            if (hash_equals($known, self::file()->position())) {
                return false;
            }
            // die erste Zeile, die die Datenbank nicht kennt: eben erst geschrieben gehört sie zu einer laufenden Transaktion
            $found = hash_equals($known, $header);
            foreach (self::entries() as $hash => $entry) {
                if ($found) {
                    return ! is_string($entry['w'] ?? null) || CarbonImmutable::parse($entry['w'])->lessThan(CarbonImmutable::now()->subSeconds(self::TOLERANCE));
                }
                $found = hash_equals($known, $hash);
            }

            return ! $found;
        } catch (ErasureRegisterUnavailable) {
            return true;
        }
    }

    /**
     * Warum lässt sich eine Sicherung von diesem Zeitpunkt nicht zurückspielen? Null, wenn nichts dagegen spricht. Für
     * die Prüfung vor dem Zurückspielen, wie beim Löschregister.
     */
    public static function refusal(CarbonImmutable $backupCreatedAt): ?string
    {
        if (! KnownTables::has(self::TABLE) || (self::position() === null && ! self::file()->started())) {
            return null;   // nie begonnen
        }
        try {
            foreach (self::file()->read() as $ignored) {
                // ganz lesen: prüft Kette und Schlüssel
            }

            return $backupCreatedAt->lessThan(self::file()->header()['since'])
                ? 'Die Sicherung ist älter als der Stichtag des Ruheregisters; nur über den Notfallweg N3, danach eduksx:ruheregister --alles-ruhen.' : null;
        } catch (ErasureRegisterUnavailable $e) {
            return $e->getMessage();
        }
    }

    /**
     * Nach dem Zurückspielen, nach dem Löschregister und vor dem Pflichtlauf: Register anwenden und sperren, bis der
     * Bestandsabgleich gelungen ist ({@see release()}). Die Sperre hängt nicht am Schalter des Abgleichs.
     *
     * @return int Anzahl der Zuweisungen, die dadurch ruhen
     *
     * @throws ErasureRegisterUnavailable
     */
    public static function restored(): int
    {
        if (! self::applies()) {
            return 0;
        }

        self::repair();

        return DB::transaction(function (): int {
            $known = self::position(true);
            $rested = 0;
            if ($known !== null || self::file()->started()) {
                if ($known === null) {
                    throw new ErasureRegisterUnavailable('Ruheregister: Die Datenbank kennt dieses Register nicht. Mit «eduksx:ruheregister --alles-ruhen» neu beginnen.');
                }
                $rested = self::apply($known);
            }
            self::settle(null, self::RESTORED);
            self::log('access.rest_register.applied', ['rested' => $rested]);

            return $rested;
        });
    }

    /**
     * Notfallweg: alle lokalen Zuweisungen von Personen ruhen lassen und das Register neu beginnen; das bisherige bleibt
     * im Unterordner erhalten. Nicht umkehrbar: Jede Rolle vergibt danach eine andere Person neu (MX6). Vorher gilt, was
     * sich im bisherigen Register noch lesen lässt: entzogene Rollen von Notfallkonten, gelöste Verknüpfungen, geführte
     * Organisationen; das neue Register übernimmt es. Ist das bisherige nicht ganz lesbar, fehlt es oder kommt der Stand
     * der Datenbank darin nicht vor, enden auch die festen Rollen der Notfallkonten; `eduksx:notfallkonto-rolle` setzt sie
     * neu. Ohne Schlüssel ist das Register danach aufgegeben.
     *
     * @param  string  $reference  Geschäfts- oder Beschlussnummer des Auftrags
     * @return array{rested: int, complete: bool} `complete`: Das bisherige Register deckte den Stand der Datenbank ganz ab;
     *                                            sonst die Verknüpfungen mit Ident von Hand prüfen
     *
     * @throws AssignmentRefused
     * @throws ErasureRegisterUnavailable
     */
    public static function restEverything(string $reference): array
    {
        self::assertReference($reference);
        if (! self::applies()) {
            throw new ErasureRegisterUnavailable('Ruheregister: nicht eingerichtet (Schlüssel oder Tabelle fehlt); es gibt nichts zu tun.');
        }

        $archive = null;
        try {
            return DB::transaction(function () use ($reference, &$archive): array {
                $known = self::position(true);
                $before = self::row()?->pending_reason;
                [$complete, $moved, $revoked, $unlinked] = self::salvage($known);
                if (! $complete) {
                    $revoked = [...$revoked, ...EmergencyRole::endAll()];
                }
                $archive = self::file()->archive();
                if (self::file()->enabled()) {
                    self::file()->initialize();
                    self::settle(self::file()->position());
                } else {
                    DB::table(self::TABLE)->where('id', 1)->update(['position' => null]);
                }
                $rested = DormantAssignments::restAll();
                if (self::file()->enabled()) {
                    foreach ($unlinked as $account => $at) {
                        self::record(self::UNLINKED, (string) $account, $at);   // vor dem heutigen Stand: Wer seither neu verknüpft ist, bleibt es
                    }
                    self::baseline();
                    foreach (array_unique($revoked) as $id) {
                        self::record(self::REVOKED, $id);
                    }
                }
                self::settle(null, $before === self::RESTORED || $moved ? self::RESTORED : self::RESTED);
                self::log('access.rest_register.everything_rested', ['rested' => $rested, 'complete' => $complete ? 1 : 0], trim($reference), new Actor('console'));

                return ['rested' => $rested, 'complete' => $complete];
            });
        } catch (Throwable $e) {
            if ($archive !== null) {
                self::file()->restore($archive);   // nichts übernommen: das bisherige Register gilt weiter
            }
            throw $e;
        }
    }

    /**
     * Lesbare Einträge anwenden, die sonst mit dem alten Register verloren gingen.
     *
     * @return array{0: bool, 1: bool, 2: list<string>, 3: array<array-key, CarbonImmutable>} deckte das Register den Stand der
     *                                                                                        Datenbank ganz ab; ist es weiter
     *                                                                                        als sie, kam also eine Sicherung zurück;
     *                                                                                        entzogene feste Rollen; Konten mit
     *                                                                                        dem Zeitpunkt des letzten Lösens
     */
    private static function salvage(?string $known): array
    {
        if (! self::file()->enabled() || ! self::file()->started()) {
            return [false, false, [], []];
        }
        $entries = [];
        $complete = $moved = false;
        try {
            $complete = $known !== null && hash_equals($known, self::file()->header()['hash']);
            foreach (self::entries() as $hash => $entry) {
                $entries[$hash] = $entry;
                $complete = $complete || ($known !== null && hash_equals($known, $hash));
            }
            $moved = $known === null || ! hash_equals($known, self::file()->position());
        } catch (ErasureRegisterUnavailable) {
            $complete = false;
        }
        $content = self::collect($entries, false, $complete ? $known : null);
        self::applyOrganizations($content['organizations']);
        foreach ($content['revoked'] as $id) {
            EmergencyRole::fromRegister($id);
        }
        $unlinked = [];
        foreach ($content['accounts'] as $account => $entry) {
            if ($entry['unlinked_at'] !== null) {
                self::detach((string) $account, $entry);
                $unlinked[$account] = $entry['unlinked_at'];
            }
        }

        return [$complete, $moved, $content['revoked'], $unlinked];
    }

    /**
     * Zeilen unter der Kennung, die eine Sicherung kennen kann: Beim Kürzen neu geschriebene behalten jene von früher (`h`).
     *
     * @return iterable<string, array<array-key, mixed>>
     *
     * @throws ErasureRegisterUnavailable
     */
    private static function entries(): iterable
    {
        foreach (self::file()->read() as $hash => $entry) {
            yield is_string($entry['h'] ?? null) ? $entry['h'] : $hash => $entry;
        }
    }

    /**
     * Aufbewahrung der Sicherungen in Tagen, wie sie der Betrieb eingetragen hat; null ohne oder mit ungültiger Angabe.
     * Massgebend ist die älteste Sicherung, die sich noch zurückspielen lässt, auch an einem anderen Ort.
     */
    public static function backupDays(): ?int
    {
        $days = filter_var(config('eduksx.rest_register.backup_days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3660]]);

        return is_int($days) ? $days : null;
    }

    /**
     * Einträge kürzen, die keine Sicherung mehr braucht (MX6 c, #559); läuft täglich. Es bleiben: alles, was jünger ist als die älteste
     * Sicherung (mindestens {@see MIN_DAYS} Tage und so lange wie die Sicherungen des Core, dazu ein Tag Reserve), und was noch gilt
     * (ruht, verknüpft, von Ident geführt). Abgelöste Register (`alt-…`) gehen nach derselben Frist. Ohne Angabe des Betriebs, bei offenem
     * Pflichtlauf und bei einem Rückstand der Datenbank ändert der Lauf nichts.
     *
     * @return int Anzahl der entfernten Einträge
     *
     * @throws ErasureRegisterUnavailable
     */
    public static function shorten(): int
    {
        if (! self::enabled() || self::position() === null) {
            return 0;
        }
        $days = self::backupDays();
        if ($days === null) {
            Log::warning('eduksx.rest_register.backup_days_missing');

            return 0;
        }
        self::repair();
        self::forget();
        if (self::paused()) {
            return 0;
        }
        $before = CarbonImmutable::now('UTC')->subDays(max(self::MIN_DAYS, $days, (int) config('eduksx.backups.retention_days', 0)) + 1);
        $archive = null;
        try {
            return DB::transaction(function () use ($before, &$archive): int {
                $known = self::position(true);   // hält zugleich jeden anderen Schritt am Register an
                if ($known === null || ! hash_equals($known, self::file()->position())) {
                    return 0;
                }
                self::file()->header();   // ganz vorhanden: Ein liegen gebliebener Entwurf wird nicht mehr gebraucht
                self::file()->discardDrafts();
                $registers = self::file()->discardBefore($before);
                [$keep, $removed] = self::plan($before);
                if ($removed > 0) {
                    $since = self::file()->header()['since'];
                    // die letzte Zeile ist immer neu: Ihre Kennung kennt nur diese Datenbank, nie eine Sicherung von vorher
                    $archive = self::file()->replace([...$keep, ['kind' => self::VOID, 'id' => self::MARK, 'at' => self::zulu(), 'w' => self::zulu()]], $since->max($before));
                    self::settle(self::file()->position());
                }
                if ($removed > 0 || $registers > 0) {
                    self::log('access.rest_register.shortened', ['removed' => $removed, 'registers' => $registers]);
                }
                if ($archive !== null) {
                    $old = $archive;
                    DB::afterCommit(fn () => self::file()->discard($old));
                }

                return $removed;
            });
        } catch (Throwable $e) {
            if ($archive !== null && is_dir($archive)) {
                self::file()->restore($archive);
            }
            self::forget();
            throw $e;
        }
    }

    /**
     * Was bleibt und wie viele Einträge wegfallen. Die letzte alte Zeile bleibt immer, notfalls ohne Inhalt: Die älteste
     * Sicherung kennt genau sie, auch wenn danach lange nichts geschah.
     *
     * @return array{0: list<array<string, string>>, 1: int}
     */
    private static function plan(CarbonImmutable $before): array
    {
        $entries = [...self::entries()];
        $valid = self::valid($entries);
        $group = fn (array $entry): string => match ($entry['kind'] ?? null) {
            self::LINKED, self::UNLINKED => 'account',
            self::LED, self::RELEASED, self::RETURNED => 'organization',
            default => (string) ($entry['kind'] ?? ''),
        }.'|'.strtolower((string) ($entry['id'] ?? ''));
        $last = $recent = [];
        $anchor = null;
        foreach ($entries as $hash => $entry) {
            // ohne lesbaren Zeitpunkt des Schreibens bleibt die Zeile
            $old = is_string($entry['w'] ?? null) && CarbonImmutable::parse($entry['w'])->lessThan($before);
            if ($old) {
                $anchor = $hash;
            }
            if (isset($valid[$hash])) {
                $old ? $last[$group($entry)] = $hash : $recent[$group($entry)] = true;
            }
            $entries[$hash]['old'] = $old;
        }
        $current = self::current();
        $keep = [];
        $removed = 0;
        $reached = false;
        foreach ($entries as $hash => $entry) {
            $key = $group($entry);
            $stays = ! $entry['old'] || (($last[$key] ?? null) === $hash
                && (isset($recent[$key]) || (isset($current[$key]) && in_array($entry['kind'], [self::ASSIGNMENT, self::PLATFORM, self::LINKED, self::LED], true))));
            unset($entry['old']);
            if (! $stays) {
                $removed += $entry['kind'] === self::VOID ? 0 : 1;
                if ($hash !== $anchor) {
                    continue;
                }
                $entry = ['kind' => self::VOID, 'id' => self::MARK, 'at' => $entry['w'], 'w' => $entry['w']];
            }
            // Eine frühere Kennung trägt erst die Marke und was danach kam: Kennt die Datenbank nur eine Zeile davor, fehlt dazwischen
            // Entferntes; ihr Stand darf dann nicht als bekannt gelten
            $reached = $reached || $anchor === null || $hash === $anchor;
            unset($entry['h']);
            $keep[] = [...array_filter($entry, is_string(...)), ...($reached ? ['h' => $hash] : [])];
        }

        return [$keep, $removed];
    }

    /** Endete der Prozess mitten im Ersetzen des Registers, das bisherige zurückholen, wenn es genau den Stand der Datenbank trägt. */
    private static function repair(): void
    {
        DB::transaction(function (): void {
            $known = self::position(true);
            if ($known !== null && self::file()->enabled() && self::file()->recover($known)) {
                self::forget();
                Log::warning('eduksx.rest_register.recovered');
            }
        });
    }

    /** @return array<string, true> Was heute ruht, verknüpft ist oder von Ident geführt wird: Gruppe und ID wie in {@see plan()} */
    private static function current(): array
    {
        $current = [];
        foreach (DormantAssignments::open() as [$platform, $id]) {
            $current[($platform ? self::PLATFORM : self::ASSIGNMENT).'|'.strtolower($id)] = true;
        }
        if (KnownTables::has(Federation::TABLE)) {
            $issuer = IdentAccounts::issuerOrFail();   // ohne Ident zählt jede Verknüpfung: Das Ruhen überdauert das Ausschalten
            foreach (DB::table(Federation::TABLE)->when($issuer !== null, fn ($query) => $query->where('issuer', $issuer))->distinct()->pluck('account_id') as $id) {
                $current['account|'.strtolower((string) $id)] = true;
            }
        }
        foreach ([AccessState::PLATFORM, ...IdentTransitions::led()] as $id) {   // der Beginn der Plattform bleibt immer (MX7)
            $current['organization|'.strtolower($id)] = true;
        }

        return $current;
    }

    private static function zulu(): string
    {
        return CarbonImmutable::now('UTC')->toIso8601ZuluString();
    }

    /**
     * Stand für die Systemprüfung (#559); leer, solange kein Register eingerichtet ist.
     *
     * @return list<array{0: 'ok'|'warning'|'error', 1: string}>
     */
    public static function health(): array
    {
        if (! KnownTables::has(self::TABLE) || (self::position() === null && ! self::file()->started())) {
            return [];
        }
        if (self::behind()) {
            return [['error', 'Das Register ist nicht lesbar oder weiter als die Datenbank: Es wirken nur Notfallkonten. Mit eduksx:ruheregister prüfen.']];
        }
        $days = self::backupDays();

        $open = count(array_filter(IdentTransitions::returns(), fn (bool $reconciled): bool => ! $reconciled));
        $returned = $open === 0 ? [] : [['warning', "Rückweg von Ident: Konten von {$open} Organisationen noch nicht abgeglichen. Nach dem Zurückspielen einer Sicherung zuerst eduksx:ident-rueckweg wiederholen, dann --abgeglichen."]];

        return [...$returned, $days === null
            ? [app()->environment(AccessState::BESIDE_ENVIRONMENTS) ? 'warning' : 'error', 'Aufbewahrung der Sicherungen fehlt: EDUKSX_REST_REGISTER_BACKUP_DAYS setzen (Alter der ältesten Sicherung in Tagen). Bis dahin wird nichts gekürzt, und im Betrieb wirken neben Ident keine lokalen Rollen.']
            : ['ok', "Einträge werden nach {$days} Tagen gekürzt, frühestens nach ".self::MIN_DAYS.'.']];
    }

    /**
     * Ohne die Zeilen abgebrochener Schritte.
     *
     * @param  array<string, array<array-key, mixed>>  $entries
     * @return array<string, array<array-key, mixed>>
     */
    private static function valid(array $entries): array
    {
        $void = array_flip(array_filter(array_map(fn (array $entry): mixed => ($entry['kind'] ?? null) === self::VOID ? $entry['id'] ?? null : null, $entries), is_string(...)));

        return array_filter($entries, fn (array $entry, string $hash): bool => ($entry['kind'] ?? null) !== self::VOID && ! isset($void[$hash]), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Seither gelöst: Die Sicherung brächte die Verknüpfung zurück, und die Anmeldung über Ident führte wieder in dieses
     * Konto. Ist das Konto seither neu verknüpft, fällt nur weg, was vor dem Lösen bestand. Ist Ident nicht mehr
     * eingetragen, zählen alle Aussteller, die das Modul nicht mehr kennt; sonst wäre die Verknüpfung mit dem nächsten
     * Anschluss wieder da. Wer gelöst hat, weiss das Register nicht: Kann das Modul freigeben, verknüpft die Person darum
     * erst nach der Freigabe durch die Kontoverwaltung neu (KONZEPT-ANMELDUNG VK4).
     *
     * @param  array{at: CarbonImmutable, linked: bool, unlinked_at: CarbonImmutable|null, later: bool}  $entry
     */
    private static function detach(string $account, array $entry): void
    {
        if (! KnownTables::has(Federation::TABLE) || $entry['unlinked_at'] === null) {
            return;
        }
        $issuer = IdentAccounts::issuerOrFail();
        if ($issuer === null) {
            Federation::providers();   // bricht bei einem ungültigen Eintrag ab: Seine Verknüpfungen gälten sonst als solche von Ident
        }
        $subjects = [];
        $issuers = $issuer !== null && $entry['later'] ? [$issuer] : [];   // auch wenn die Sicherung die Verknüpfung noch nicht kannte
        foreach (DB::table(Federation::TABLE)->where('account_id', $account)->get(['id', 'issuer', 'subject', 'linked_at']) as $link) {
            if (! IdentAccounts::isIdentIssuer((string) $link->issuer)
                || ($entry['linked'] && self::linkedAt((string) $link->linked_at)->greaterThan($entry['unlinked_at']))) {   // gleiche Sekunde: strenger
                continue;
            }
            if (KnownTables::has('access_state_entries')) {
                AccessState::keepLocks((string) $link->subject, $account);   // eine Sperre aus Ident überdauert das Lösen (F108 b)
            }
            DB::table(Federation::TABLE)->where('id', $link->id)->delete();
            $issuers[] = (string) $link->issuer;
            $subjects[(string) $link->issuer][] = (string) $link->subject;
        }
        $accounts = Federation::accounts();
        if ($accounts instanceof ManagesIdentityLinks && KnownTables::has(IdentityLinks::BLOCKS) && $accounts->find($account) !== null) {   // nie für gelöschte Konten
            foreach (array_unique($issuers) as $gone) {
                if (! IdentityLinks::linkedTo($gone, $account)) {
                    foreach ($subjects[$gone] ?? [null] as $subject) {
                        IdentityLinks::block($gone, $account, subject: $subject, unlinkedAt: $entry['unlinked_at']);   // auch kein neues Konto für diese Identität (#497)
                    }
                }
            }
        }
    }

    /**
     * `linked_at` steht in der Zeitzone des Moduls, das Register in UTC. In der doppelten Stunde der Zeitumstellung zählt der
     * frühere Zeitpunkt.
     */
    private static function linkedAt(string $stored): CarbonImmutable
    {
        $at = CarbonImmutable::parse($stored, date_default_timezone_get());
        $earlier = $at->utc()->subHour()->setTimezone($at->getTimezone());

        return ($earlier->format('Y-m-d H:i:s') === $at->format('Y-m-d H:i:s') ? $earlier : $at)->utc();
    }

    /**
     * Pflichtlauf gelungen: Was nicht ruht, wirkt wieder. Ein Rückstand der Datenbank bleibt gesperrt.
     *
     * @param  string|null  $reference  Auftrag, wenn eine Person ohne Bestandsabgleich freigibt
     *
     * @internal
     */
    public static function release(?string $reference = null): bool
    {
        if ($reference !== null) {
            self::assertReference($reference);
        }
        if (! KnownTables::has(self::TABLE)) {
            return false;
        }
        // in einer Transaktion: Scheitert ein Empfänger, bleibt es gesperrt, und der Anlass geht nicht verloren
        try {
            $released = DB::transaction(function () use ($reference): bool {
                $restored = self::row()?->pending_reason !== self::RESTED;
                $released = DB::table(self::TABLE)->where('id', 1)->whereNotNull('pending_at')->update(['pending_at' => null, 'pending_reason' => null, 'updated_at' => self::now()]) === 1;
                self::forget();
                if ($released) {
                    self::log('access.rest_register.released', [], $reference === null ? null : trim($reference), $reference === null ? Actor::system() : new Actor('console'));
                    RestRegisterReleased::dispatch($restored);
                }

                return $released;
            });
        } finally {
            self::forget();
        }

        return $released;
    }

    /**
     * Zustand für den Befehl und die Systemseite, ohne IDs.
     *
     * @return array{enabled: bool, separate: bool, entries: int, since: string|null, behind: bool, pending: bool, problem: string|null}
     */
    public static function status(): array
    {
        $out = ['enabled' => self::enabled(), 'separate' => self::separate(), 'entries' => 0, 'since' => null, 'behind' => false, 'pending' => false, 'problem' => null];
        if (KnownTables::has(self::TABLE)) {
            $row = self::row();
            $out['pending'] = $row !== null && $row->pending_at !== null;
        }
        $out['behind'] = self::behind();
        if (! $out['enabled']) {
            return $out;
        }
        try {
            $out['since'] = self::file()->header()['since']->toIso8601ZuluString();
            foreach (self::file()->read() as $ignored) {
                $out['entries']++;
            }
        } catch (ErasureRegisterUnavailable $e) {
            $out['problem'] = $e->getMessage();
        }

        return $out;
    }

    /** Alle Zeilen anwenden. Liest das ganze Register: Die Datenbank kann auch Früheres nicht kennen. */
    private static function apply(string $known): int
    {
        $found = hash_equals($known, self::file()->header()['hash']);
        $entries = [];
        foreach (self::entries() as $hash => $entry) {
            $found = $found || hash_equals($known, $hash);
            $entries[$hash] = $entry;
        }
        ['assignments' => $assignments, 'revoked' => $revoked, 'accounts' => $accounts, 'organizations' => $organizations] = self::collect($entries, true, $known);
        if (! $found) {
            throw new ErasureRegisterUnavailable('Ruheregister: Der Stand der Datenbank kommt darin nicht vor. Mit «eduksx:ruheregister --alles-ruhen» neu beginnen.');
        }

        self::applyOrganizations($organizations);
        $rested = 0;
        foreach ($assignments as $kind => $ids) {
            foreach ($ids as $id => $at) {
                $rested += DormantAssignments::fromRegister($kind === self::PLATFORM, ['id' => (string) $id], $at);
            }
        }
        foreach ($accounts as $account => $entry) {
            foreach ([false, true] as $platform) {
                $rested += DormantAssignments::fromRegister($platform, ['subject' => (string) $account], $entry['at'], $entry['linked'] ? null : $entry['at']);
            }
            self::detach((string) $account, $entry);
        }
        foreach ($revoked as $id) {
            EmergencyRole::fromRegister($id);
        }
        self::settle(self::file()->position());

        return $rested;
    }

    /**
     * Letzter Stand je Zuweisung, Konto und Organisation.
     *
     * @param  array<string, array<array-key, mixed>>  $entries
     * @param  bool  $strict  unlesbare oder unbekannte Zeilen abweisen statt übergehen
     * @param  string|null  $known  letzte Zeile, die die Datenbank kennt; `later` nennt Konten, die danach gelöst wurden (null: alle)
     * @return array{assignments: array<string, array<array-key, CarbonImmutable>>, revoked: list<string>, accounts: array<array-key, array{at: CarbonImmutable, linked: bool, unlinked_at: CarbonImmutable|null, later: bool}>, organizations: array<array-key, array{at: CarbonImmutable, ident: string|null, led: bool, returned: CarbonImmutable|null}>}
     *
     * @throws ErasureRegisterUnavailable
     */
    private static function collect(array $entries, bool $strict, ?string $known): array
    {
        $assignments = $revoked = $accounts = $organizations = [];
        $hashes = array_flip(array_keys($entries));
        $from = $known === null ? -1 : ($hashes[$known] ?? -1);
        foreach (self::valid($entries) as $hash => $entry) {   // die Stelle gilt vor dem Weglassen ungültiger Zeilen: Die Datenbank kann eine solche kennen
            $kind = $entry['kind'] ?? null;
            $id = $entry['id'] ?? null;
            if (! is_string($id) || ! is_string($entry['at'] ?? null) || ! in_array($kind, self::KINDS, true)) {
                if ($strict) {
                    throw new ErasureRegisterUnavailable('Ruheregister enthält eine unlesbare Zeile oder eine unbekannte Art; bitte die Version des Moduls prüfen.');
                }

                continue;
            }
            $at = CarbonImmutable::parse($entry['at'])->utc();
            match ($kind) {
                self::ASSIGNMENT, self::PLATFORM => $assignments[$kind][$id] = $at,
                self::REVOKED => $revoked[] = $id,
                self::LINKED => $accounts[$id] = ['at' => $at, 'linked' => true, 'unlinked_at' => $accounts[$id]['unlinked_at'] ?? null, 'later' => $accounts[$id]['later'] ?? false],
                self::UNLINKED => $accounts[$id] = ['at' => $accounts[$id]['at'] ?? $at, 'linked' => false, 'unlinked_at' => $at, 'later' => ($accounts[$id]['later'] ?? false) || $hashes[$hash] > $from],
                self::LED => $organizations[$id] = ['at' => $at, 'led' => true, 'returned' => null, 'ident' => is_string($entry['ident'] ?? null) ? $entry['ident'] : null],
                self::RELEASED => $organizations[$id] = [...($organizations[$id] ?? ['at' => $at, 'ident' => null, 'returned' => null]), 'led' => false],
                self::RETURNED => $organizations[$id] = ['at' => $organizations[$id]['at'] ?? $at, 'ident' => is_string($entry['ident'] ?? null) ? $entry['ident'] : null, 'led' => false, 'returned' => $at],
            };
        }

        return ['assignments' => $assignments, 'revoked' => $revoked, 'accounts' => $accounts, 'organizations' => $organizations];
    }

    /** @param  array<array-key, array{at: CarbonImmutable, ident: string|null, led: bool, returned: CarbonImmutable|null}>  $organizations */
    private static function applyOrganizations(array $organizations): void
    {
        foreach ($organizations as $id => $entry) {
            IdentTransitions::fromRegister((string) $id, $entry['at'], $entry['ident'], $entry['led'], $entry['returned']);
        }
    }

    /** Heutigen Stand ins Register schreiben. */
    private static function baseline(): void
    {
        foreach (DormantAssignments::open() as [$platform, $id, $at]) {
            self::record($platform ? self::PLATFORM : self::ASSIGNMENT, $id, $at);
        }
        $issuer = IdentAccounts::issuerOrFail();
        if ($issuer !== null && KnownTables::has(Federation::TABLE)) {
            foreach (DB::table(Federation::TABLE)->where('issuer', $issuer)->orderBy('id')->get(['account_id', 'linked_at']) as $link) {
                self::record(self::LINKED, (string) $link->account_id, self::linkedAt((string) $link->linked_at));
            }
        }
        $platform = IdentTransitions::startedAt(AccessState::PLATFORM);
        if ($platform !== null) {
            self::record(self::LED, AccessState::PLATFORM, $platform);
        }
        foreach (IdentTransitions::led() as $organizationId) {
            $ident = IdentTransitions::identOrganization($organizationId);
            self::record(self::LED, $organizationId, IdentTransitions::startedAt($organizationId), $ident === $organizationId ? null : $ident);
        }
        foreach (array_keys(IdentTransitions::returns()) as $organizationId) {
            $ident = IdentTransitions::identOrganization((string) $organizationId);
            self::record(self::RETURNED, (string) $organizationId, IdentTransitions::returnedAt((string) $organizationId), $ident === $organizationId ? null : $ident);
        }
    }

    /** Stand der Datenbank festhalten: letzte bekannte Zeile bzw. offener Pflichtlauf. */
    private static function settle(?string $position, ?string $pending = null): void
    {
        self::forget();
        $now = self::now();
        DB::table(self::TABLE)->insertOrIgnore(['id' => 1, 'created_at' => $now, 'updated_at' => $now]);
        DB::table(self::TABLE)->where('id', 1)->update([...($position !== null ? ['position' => $position] : []), ...($pending !== null ? ['pending_at' => $now, 'pending_reason' => $pending] : []), 'updated_at' => $now]);
    }

    /** @param  bool  $lock  die Zeile bis zum Abschluss der Transaktion sperren */
    private static function position(bool $lock = false): ?string
    {
        $position = $lock ? DB::table(self::TABLE)->where('id', 1)->lockForUpdate()->value('position') : self::row()?->position;

        return is_string($position) && $position !== '' ? $position : null;
    }

    private static function row(): ?stdClass
    {
        $row = DB::table(self::TABLE)->where('id', 1)->first();

        return $row instanceof stdClass ? $row : null;
    }

    private static function assertReference(string $reference): void
    {
        if (preg_match(PlatformAssignments::REFERENCE_PATTERN, trim($reference)) !== 1) {
            throw new AssignmentRefused([PlatformAssignments::REFERENCE_HINT]);
        }
    }

    /** @param  array<string, int>  $details */
    private static function log(string $action, array $details, ?string $reason = null, ?Actor $actor = null): void
    {
        if (SecurityLog::installed()) {
            SecurityLog::step($action, null, 'ok', null, $details, $reason, $actor ?? Actor::system());
        }
    }

    private static function file(): SealedRegister
    {
        return new SealedRegister('Ruheregister', self::FORMAT, self::directory(), 'eduksx.rest_register', 'EDUKSX_REST_REGISTER_KEY', 'eduksx-rest');
    }

    private static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
    }
}
