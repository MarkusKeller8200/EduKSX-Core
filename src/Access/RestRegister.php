<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Erasure\ErasureRegisterUnavailable;
use EduKSX\Core\Erasure\SealedRegister;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use stdClass;
use Throwable;

/**
 * Ruheregister ausserhalb der Datenbank (Architektur KONZEPT-ROLLEN §8h MX6; docs/KONZEPT-ROLLEN.md F108 k; #442): Eine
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
 * Gekürzt wird das Register nie; das Verfahren dafür ist offen (Auflage A8).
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

    /** Zeile aus einem abgebrochenen Schritt: gilt nicht. Die ID ist der Hash der Zeile. */
    private const VOID = 'void';

    private const KINDS = [self::ASSIGNMENT, self::PLATFORM, self::REVOKED, self::LINKED, self::UNLINKED, self::LED, self::RELEASED];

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
        return self::separate() && KnownTables::has(self::TABLE) && (self::position() !== null || self::file()->started());
    }

    /** Eigener Schlüssel, nicht der des Löschregisters, und eigene Ablage ausserhalb des Speichers des Moduls? */
    public static function separate(): bool
    {
        $path = config('eduksx.rest_register.path');
        if (! self::file()->enabled() || ! is_string($path) || $path === '' || config('eduksx.rest_register.key') === config('eduksx.erasure.key')) {
            return false;
        }
        $within = fn (string $directory, string $parent): bool => str_starts_with(rtrim($directory, '/').'/', rtrim($parent, '/').'/');

        return ! str_contains($path, '..') && ! $within($path, storage_path())
            && ! $within(realpath($path) ?: $path, realpath(storage_path()) ?: storage_path());
    }

    /** Gelten die Regeln dieses Bausteins? Ja mit Ident und danach, solange das Register eingerichtet ist: Das Ruhen überdauert das Ausschalten (MX6). */
    private static function applies(): bool
    {
        return KnownTables::has(self::TABLE) && (AccessState::connected() || self::file()->enabled());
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
        if (! self::enabled() || (self::position() === null && ! self::file()->started())) {
            return;   // ohne Schlüssel oder noch nicht eingerichtet: Der Zustandsbefehl meldet es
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
     * @internal
     */
    public static function recordAfterCommit(string $kind, string $id): void
    {
        DB::afterCommit(function () use ($kind, $id): void {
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
                $result = self::file()->initialize();
                $created = $result['created'];
                if (self::position() !== null) {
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
        $memo = app()->bound(self::class.'.paused') ? app(self::class.'.paused') : null;
        if (is_array($memo) && hrtime(true) - $memo['at'] < self::MEMO * 1e9) {
            return $memo['paused'] === true;
        }
        $row = self::row();
        $paused = ($row !== null && $row->pending_at !== null) || self::behind();
        app()->instance(self::class.'.paused', ['at' => hrtime(true), 'paused' => $paused]);

        return $paused;
    }

    /**
     * Gemerkte Antwort von {@see paused()} verwerfen.
     *
     * @internal
     */
    public static function forget(): void
    {
        app()->forgetInstance(self::class.'.paused');
    }

    /** Kennt die Datenbank die letzte Zeile des Registers nicht, oder ist es nicht lesbar? */
    public static function behind(): bool
    {
        if (! self::enabled()) {
            return false;
        }
        $known = self::position();
        if ($known === null) {
            return self::file()->started();   // noch nie eingerichtet: nichts, wohinter sie liegen könnte
        }
        try {
            if (hash_equals($known, self::file()->position())) {
                return false;
            }
            // die erste Zeile, die die Datenbank nicht kennt: eben erst geschrieben gehört sie zu einer laufenden Transaktion
            $found = hash_equals($known, self::file()->header()['hash']);
            foreach (self::file()->read() as $hash => $entry) {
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
        if (! self::enabled() || ! self::file()->started()) {
            return null;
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

        return DB::transaction(function (): int {
            $known = self::row() === null ? null : self::position();
            $rested = 0;
            if (self::enabled() && self::file()->started()) {
                if ($known === null) {
                    throw new ErasureRegisterUnavailable('Ruheregister: Die Datenbank kennt dieses Register nicht. Mit «eduksx:ruheregister --alles-ruhen» neu beginnen.');
                }
                $rested = self::apply($known);
            }
            self::settle(null, true);
            self::log('access.rest_register.applied', ['rested' => $rested]);

            return $rested;
        });
    }

    /**
     * Notfallweg: alle lokalen Zuweisungen von Personen ruhen lassen und das Register neu beginnen; das bisherige bleibt
     * im Unterordner erhalten. Nicht umkehrbar: Jede Rolle vergibt danach eine andere Person neu (MX6). Vorher gilt, was
     * sich im bisherigen Register noch lesen lässt: entzogene Rollen von Notfallkonten und gelöste Verknüpfungen. Lässt es
     * sich nicht ganz lesen, enden auch die festen Rollen der Notfallkonten; `eduksx:notfallkonto-rolle` setzt sie neu.
     *
     * @param  string  $reference  Geschäfts- oder Beschlussnummer des Auftrags
     * @return array{rested: int, complete: bool} `complete`: das bisherige Register liess sich ganz lesen; sonst die
     *                                            Verknüpfungen mit Ident von Hand prüfen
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
                $complete = ! self::file()->enabled() || ! self::file()->started() || self::salvage();
                if (! $complete) {
                    EmergencyRole::endAll();
                }
                if (self::file()->enabled()) {
                    $archive = self::file()->archive();
                    self::file()->initialize();
                    self::settle(self::file()->position());
                }
                $rested = DormantAssignments::restAll();
                if (self::file()->enabled()) {
                    self::baseline();
                }
                self::settle(null, true);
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

    /** Lesbare Einträge anwenden, die sonst mit dem alten Register verloren gingen. Gibt zurück, ob es ganz lesbar war. */
    private static function salvage(): bool
    {
        $entries = [];
        $complete = true;
        try {
            foreach (self::file()->read() as $hash => $entry) {
                $entries[$hash] = $entry;
            }
        } catch (ErasureRegisterUnavailable) {
            $complete = false;
        }
        $linked = [];
        foreach (self::valid($entries) as $entry) {
            $id = is_string($entry['id'] ?? null) ? $entry['id'] : '';
            match ($entry['kind'] ?? null) {
                self::REVOKED => EmergencyRole::fromRegister($id),
                self::LINKED, self::UNLINKED => $linked[$id] = $entry['kind'] === self::LINKED,
                default => null,
            };
        }
        foreach (array_keys($linked, false, true) as $account) {
            self::detach((string) $account);
        }

        return $complete;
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

    /** Seither gelöst: Die Sicherung brächte die Verknüpfung zurück, und die Anmeldung über Ident führte wieder in dieses Konto. */
    private static function detach(string $account): void
    {
        $issuer = IdentAccounts::issuer();
        if ($issuer !== null && KnownTables::has(Federation::TABLE)) {
            DB::table(Federation::TABLE)->where('account_id', $account)->where('issuer', $issuer)->delete();
        }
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
        $released = DB::table(self::TABLE)->where('id', 1)->whereNotNull('pending_at')->update(['pending_at' => null, 'updated_at' => self::now()]) === 1;
        self::forget();
        if ($released) {
            RestRegisterReleased::dispatch();
            self::log('access.rest_register.released', [], $reference === null ? null : trim($reference), $reference === null ? Actor::system() : new Actor('console'));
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
        if (! $out['enabled']) {
            return $out;
        }
        $out['behind'] = self::behind();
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
        $assignments = $revoked = $accounts = $organizations = [];
        $found = hash_equals($known, self::file()->header()['hash']);
        $entries = [];
        foreach (self::file()->read() as $hash => $entry) {
            $found = $found || hash_equals($known, $hash);
            $entries[$hash] = $entry;
        }
        foreach (self::valid($entries) as $entry) {
            $kind = $entry['kind'] ?? null;
            $id = $entry['id'] ?? null;
            if (! is_string($id) || ! is_string($entry['at'] ?? null)) {
                throw new ErasureRegisterUnavailable('Ruheregister enthält eine unlesbare Zeile.');
            }
            $at = CarbonImmutable::parse($entry['at'])->utc();
            match ($kind) {
                self::ASSIGNMENT, self::PLATFORM => $assignments[$kind][$id] = $at,
                self::REVOKED => $revoked[] = $id,
                self::LINKED => $accounts[$id] = ['at' => $at, 'linked' => true],
                self::UNLINKED => $accounts[$id] = ['at' => $accounts[$id]['at'] ?? $at, 'linked' => false],
                self::LED => $organizations[$id] = ['at' => $at, 'led' => true, 'ident' => is_string($entry['ident'] ?? null) ? $entry['ident'] : null],
                self::RELEASED => $organizations[$id] = [...($organizations[$id] ?? ['at' => $at, 'ident' => null]), 'led' => false],
                default => throw new ErasureRegisterUnavailable('Ruheregister enthält eine unbekannte Art; bitte die Version des Moduls prüfen.'),
            };
        }
        if (! $found) {
            throw new ErasureRegisterUnavailable('Ruheregister: Der Stand der Datenbank kommt darin nicht vor. Mit «eduksx:ruheregister --alles-ruhen» neu beginnen.');
        }

        foreach ($organizations as $id => $entry) {
            IdentTransitions::fromRegister((string) $id, $entry['at'], $entry['ident'], $entry['led']);
        }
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
            if (! $entry['linked']) {
                self::detach((string) $account);
            }
        }
        foreach ($revoked as $id) {
            EmergencyRole::fromRegister($id);
        }
        self::settle(self::file()->position());

        return $rested;
    }

    /** Heutigen Stand ins Register schreiben. */
    private static function baseline(): void
    {
        foreach (DormantAssignments::open() as [$platform, $id, $at]) {
            self::record($platform ? self::PLATFORM : self::ASSIGNMENT, $id, $at);
        }
        $issuer = IdentAccounts::issuer();
        if ($issuer !== null && KnownTables::has(Federation::TABLE)) {
            foreach (DB::table(Federation::TABLE)->where('issuer', $issuer)->orderBy('id')->get(['account_id', 'linked_at']) as $link) {
                self::record(self::LINKED, (string) $link->account_id, CarbonImmutable::parse((string) $link->linked_at, 'UTC'));
            }
        }
        foreach (IdentTransitions::led() as $organizationId) {
            $ident = IdentTransitions::identOrganization($organizationId);
            self::record(self::LED, $organizationId, IdentTransitions::startedAt($organizationId), $ident === $organizationId ? null : $ident);
        }
    }

    /** Stand der Datenbank festhalten: letzte bekannte Zeile bzw. offener Pflichtlauf. */
    private static function settle(?string $position, bool $pending = false): void
    {
        self::forget();
        $now = self::now();
        DB::table(self::TABLE)->insertOrIgnore(['id' => 1, 'created_at' => $now, 'updated_at' => $now]);
        DB::table(self::TABLE)->where('id', 1)->update([...($position !== null ? ['position' => $position] : []), ...($pending ? ['pending_at' => $now] : []), 'updated_at' => $now]);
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
