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

    private const KINDS = [self::ASSIGNMENT, self::PLATFORM, self::REVOKED, self::LINKED, self::UNLINKED, self::LED, self::RELEASED];

    /** So viele Sekunden darf die Datenbank zurückliegen: Eine Anfrage schreibt die Zeile vor dem Abschluss ihrer Transaktion. */
    private const TOLERANCE = 30;

    public static function enabled(): bool
    {
        return self::file()->enabled() && KnownTables::has(self::TABLE);
    }

    /** Eingerichtet mit eigener Ablage ausserhalb des Speichers des Moduls? Bedingung für die Produktion (M7, A5). */
    public static function separate(): bool
    {
        $path = config('eduksx.rest_register.path');

        return self::file()->enabled() && is_string($path) && $path !== '' && ! str_starts_with(rtrim($path, '/').'/', rtrim(storage_path(), '/').'/');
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
     */
    public static function record(string $kind, string $id, ?CarbonImmutable $at = null, ?string $identId = null): void
    {
        if (! in_array($kind, self::KINDS, true) || $id === '' || strlen($id) > 255 || preg_match('/[\s@]/', $id) === 1) {
            throw new InvalidArgumentException('Ruheregister: Art oder Kennung ungültig.');
        }
        if (! self::enabled()) {
            return;
        }
        if (self::position() === null) {
            self::initialize();
        } else {
            self::file()->header();   // eingerichtet, aber der Kopf fehlt: nicht still neu beginnen
        }
        [$before, $after] = self::file()->append(['kind' => $kind, 'id' => $id, 'at' => ($at ?? CarbonImmutable::now())->utc()->toIso8601ZuluString(),
            ...($identId !== null ? ['ident' => $identId] : [])]);
        // nur weiterrücken, wenn die Datenbank die Zeile davor kennt: ein Rückstand bleibt sichtbar
        DB::table(self::TABLE)->where('id', 1)->where('position', $before)->update(['position' => $after, 'updated_at' => self::now()]);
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
            } catch (ErasureRegisterUnavailable $e) {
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

        return DB::transaction(function (): array {
            $result = self::file()->initialize();
            if (self::position() !== null) {
                return $result;
            }
            if (! $result['created'] && self::file()->count() > 0) {
                throw new ErasureRegisterUnavailable('Ruheregister: Die Datenbank kennt dieses Register nicht; sie stammt aus einer älteren Sicherung. Mit «--alles-ruhen» neu beginnen.');
            }
            self::settle(self::file()->position());
            self::baseline();

            return $result;
        });
    }

    /**
     * Wirken lokale Zuweisungen vorübergehend nur für Notfallkonten (MX6, M5)? Ja, solange nach dem Zurückspielen der
     * Pflichtlauf offen ist, das Register weiter ist als die Datenbank oder es sich nicht lesen lässt.
     */
    public static function paused(): bool
    {
        if (! AccessState::connected() || ! KnownTables::has(self::TABLE)) {
            return false;
        }
        $row = self::row();

        return ($row !== null && $row->pending_at !== null) || self::behind();
    }

    /** Kennt die Datenbank die letzte Zeile des Registers nicht, oder ist es nicht lesbar? */
    public static function behind(): bool
    {
        if (! self::enabled()) {
            return false;
        }
        $known = self::position();
        if ($known === null) {
            return self::file()->count() > 0;   // noch nie eingerichtet: nichts, wohinter sie liegen könnte
        }
        try {
            if (hash_equals($known, self::file()->position())) {
                return false;
            }
        } catch (ErasureRegisterUnavailable) {
            return true;
        }
        $changed = self::file()->changedAt();

        return $changed === null || $changed < time() - self::TOLERANCE;
    }

    /**
     * Warum lässt sich eine Sicherung von diesem Zeitpunkt nicht zurückspielen? Null, wenn nichts dagegen spricht. Für
     * die Prüfung vor dem Zurückspielen, wie beim Löschregister.
     */
    public static function refusal(CarbonImmutable $backupCreatedAt): ?string
    {
        if (! self::enabled() || ! AccessState::connected()) {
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
        if (! AccessState::connected() || ! KnownTables::has(self::TABLE)) {
            return 0;
        }

        return DB::transaction(function (): int {
            $known = self::row() === null ? null : self::position();
            $rested = 0;
            if (self::enabled()) {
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
     * Notfallweg: alle lokalen Zuweisungen ruhen lassen ausser den festen Rollen der Notfallkonten, und den Stand des
     * Registers neu übernehmen. Nicht umkehrbar: Jede Rolle vergibt danach eine andere Person neu (MX6).
     *
     * @param  string  $reference  Geschäfts- oder Beschlussnummer des Auftrags
     *
     * @throws AssignmentRefused
     * @throws ErasureRegisterUnavailable
     */
    public static function restEverything(string $reference): int
    {
        self::assertReference($reference);
        if (! KnownTables::has(self::TABLE)) {
            throw new ErasureRegisterUnavailable('Ruheregister: Tabelle fehlt.');
        }

        return DB::transaction(function () use ($reference): int {
            if (self::file()->enabled()) {
                self::file()->initialize();
                self::settle(self::file()->position());
            }
            $rested = DormantAssignments::restAll();
            if (self::file()->enabled()) {
                self::baseline();
            }
            self::settle(null, true);
            self::log('access.rest_register.everything_rested', ['rested' => $rested], trim($reference), new Actor('console'));

            return $rested;
        });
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
        if ($released) {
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
        foreach (self::file()->read() as $hash => $entry) {
            $found = $found || hash_equals($known, $hash);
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
        $issuer = IdentAccounts::issuer();
        foreach ($accounts as $account => $entry) {
            foreach ([false, true] as $platform) {
                $rested += DormantAssignments::fromRegister($platform, ['subject' => (string) $account], $entry['at'], $entry['linked'] ? null : $entry['at']);
            }
            if (! $entry['linked'] && $issuer !== null && KnownTables::has(Federation::TABLE)) {
                // seither gelöst: Die Sicherung brächte sie zurück, und die Anmeldung über Ident führte wieder in dieses Konto
                DB::table(Federation::TABLE)->where('account_id', (string) $account)->where('issuer', $issuer)->delete();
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
        $now = self::now();
        DB::table(self::TABLE)->insertOrIgnore(['id' => 1, 'created_at' => $now, 'updated_at' => $now]);
        DB::table(self::TABLE)->where('id', 1)->update([...($position !== null ? ['position' => $position] : []), ...($pending ? ['pending_at' => $now] : []), 'updated_at' => $now]);
    }

    private static function position(): ?string
    {
        $position = self::row()?->position;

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
