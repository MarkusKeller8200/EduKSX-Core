<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Übernahme bestehender Rollen als Vorschlag (docs/KONZEPT-ROLLEN.md E83; Architektur KONZEPT-ROLLEN RO10; #292).
 * Stellt ein Modul auf das Rollenmodell um, wird keine bisherige Rolle still übernommen:
 *
 * - Das Modul nennt die Zuordnung «bisherige Rolle → Funktionsrolle» oder «→ Plattformrolle»
 *   (`eduksx.access_takeover.map`) und liefert die Konten mit ihren bisherigen Rollen. propose() legt daraus je Konto
 *   und Rolle einen Vorschlag an; wirksam wird nichts von selbst.
 * - Ein Vorschlag hat keinen Geltungsbereich. Wer ihn bestätigt, wählt den Geltungsbereich; daraus entsteht eine
 *   gewöhnliche Zuweisung mit allen Regeln von {@see Assignments::request()} (Recht, Befugnis, Funktionstrennung,
 *   zweite Person bei sensiblen Rollen). Niemand bestätigt den Vorschlag für sich selbst.
 * - Ein Vorschlag für eine Plattformrolle wird zum Antrag nach {@see PlatformAssignments::request()}: Er wirkt erst
 *   mit der Bestätigung einer zweiten Person des Plattformbetriebs.
 * - Offene Vorschläge verfallen nach `eduksx.access_takeover.valid_days` (30 Tagen); entschiedene und verfallene
 *   werden nach einem Jahr gelöscht.
 * - Anlegen, Einsehen, Bestätigen, Ablehnen, Verfall und abgewiesene Versuche stehen im Sicherheitsprotokoll: nur
 *   die ID des Vorschlags und die Auftragsreferenz, keine bisherige Rolle und kein Konto der betroffenen Person.
 * - Die bisherige Rolle wird mit dem Entscheid oder Verfall aus dem Vorschlag entfernt.
 *
 * Nur im lokalen Betrieb. Tabelle: `php artisan vendor:publish --tag=eduksx-access-assignment-migrations`.
 *
 * @experimental
 */
final class RoleProposals
{
    public const OPEN = 'open';

    public const CONFIRMED = 'confirmed';

    public const REJECTED = 'rejected';

    public const EXPIRED = 'expired';

    public const TABLE = 'access_role_proposals';

    /** Art des Ziels im Sicherheitsprotokoll. */
    public const TARGET = 'role_proposal';

    /** So lange bleiben entschiedene und verfallene Vorschläge als Nachweis (Tage). */
    public const KEEP_DAYS = 365;

    private const SYSTEM = 'system';

    private const NOT_ALLOWED = 'Für diesen Schritt fehlt das Recht oder die Befugnis (R26).';

    private const GONE = 'Den Vorschlag gibt es nicht oder er ist nicht mehr offen.';

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /** Frist für offene Vorschläge in Tagen (Vorgabe 30, höchstens 90). */
    public static function validDays(): int
    {
        $days = config('eduksx.access_takeover.valid_days', 30);

        return is_int($days) && $days >= 1 && $days <= 90 ? $days : 30;
    }

    /**
     * Zuordnung des Moduls, geprüft: bisherige Rolle → Ziel. Ein Text ist eine zuweisbare Funktionsrolle des Katalogs,
     * `['platform' => 'rolle']` eine Plattformrolle des Manifests. Ungültige Einträge fehlen im Ergebnis.
     *
     * @return array<string, array{platform: bool, role: string}>
     */
    public static function map(): array
    {
        $out = [];
        $platform = AccessState::platformNeeded() ? PlatformAssignments::roles() : [];
        foreach ((array) config('eduksx.access_takeover.map', []) as $previous => $target) {
            if (! is_string($previous) || $previous === '' || strlen($previous) > 100) {
                continue;
            }
            if (is_string($target) && RoleCatalog::isAssignable($target) && ! SupplementaryRoles::is($target)) {
                $out[$previous] = ['platform' => false, 'role' => $target];
            } elseif (is_array($target) && is_string($target['platform'] ?? null) && in_array($target['platform'], $platform, true)) {
                $out[$previous] = ['platform' => true, 'role' => $target['platform']];
            }
        }

        return $out;
    }

    /**
     * Vorschläge anlegen. Übersprungen wird, was keine gültige Zuordnung hat, und was für Konto, Organisation und
     * Rolle schon offen oder bestätigt ist oder unter demselben Auftrag abgelehnt wurde (der Befehl lässt sich
     * wiederholen, ohne Abgelehntes zurückzubringen).
     *
     * @param  iterable<array<string, mixed>>  $accounts  Konten mit ihrer bisherigen Rolle ({@see RoleTakeoverSource::accounts()}); geprüft wird jeder Eintrag, Ungültiges wird übersprungen
     * @param  string  $reference  Geschäfts- oder Beschlussnummer des Auftrags zur Umstellung, keine Namen
     * @param  bool  $dryRun  nur zählen, nichts schreiben
     * @return array{created: int, known: int, skipped: int}
     *
     * @throws AssignmentRefused
     */
    public static function propose(iterable $accounts, string $reference, bool $dryRun = false): array
    {
        self::assertWritable();
        $reference = trim($reference);
        if (preg_match(PlatformAssignments::REFERENCE_PATTERN, $reference) !== 1) {
            throw new AssignmentRefused([PlatformAssignments::REFERENCE_HINT]);
        }
        $map = self::map();
        $result = ['created' => 0, 'known' => 0, 'skipped' => 0];

        return DB::transaction(function () use ($accounts, $reference, $dryRun, $map, $result): array {
            $now = self::now();
            foreach ($accounts as $account) {
                $subject = $account['subject'] ?? null;
                $previous = $account['role'] ?? null;
                $target = is_string($previous) ? ($map[$previous] ?? null) : null;
                $organizationId = $account['organization_id'] ?? null;
                $organizationId = is_string($organizationId) && Str::isUuid($organizationId) && strtolower($organizationId) !== AccessState::PLATFORM ? strtolower($organizationId) : null;
                if (! is_string($subject) || ! is_string($previous) || $subject === '' || $subject === self::SYSTEM || strlen($subject) > 255 || preg_match('/[@\s]/', $subject) === 1
                    || $target === null || ($target['platform'] ? ($account['organization_id'] ?? null) !== null : $organizationId === null)) {
                    $result['skipped']++;

                    continue;
                }
                $known = DB::table(self::TABLE)->where('subject', $subject)->where('role', $target['role'])
                    ->where(fn ($q) => $q->whereIn('state', [self::OPEN, self::CONFIRMED])
                        ->orWhere(fn ($q) => $q->where('state', self::REJECTED)->where('reference', $reference)))   // Abgelehntes kommt mit demselben Auftrag nicht wieder
                    ->when($organizationId === null, fn ($q) => $q->whereNull('organization_id'), fn ($q) => $q->where('organization_id', $organizationId))->exists();
                if ($known) {
                    $result['known']++;

                    continue;
                }
                $result['created']++;
                if ($dryRun) {
                    continue;
                }
                $id = (string) Str::uuid7();
                DB::table(self::TABLE)->insert([
                    'id' => $id, 'organization_id' => $organizationId, 'subject' => $subject, 'previous_role' => $previous, 'role' => $target['role'],
                    'state' => self::OPEN, 'reference' => $reference, 'expires_at' => self::store($now->addDays(self::validDays())),
                    'created_at' => self::store($now), 'created_by_id' => self::SYSTEM, 'updated_at' => self::store($now), 'updated_by_id' => self::SYSTEM,
                ]);
                SecurityLog::step('access.proposal.created', ['type' => self::TARGET, 'id' => $id], null, $organizationId, ['proposal_id' => $id], $reference, Actor::system());
            }

            return $result;
        });
    }

    /**
     * Offene Vorschläge einer Organisation oder, ohne Organisation, der Plattform. Sehen darf sie, wer sie bestätigen
     * dürfte: in der Organisation mit `access.assignments.create` für die ganze Organisation, für die Plattform der
     * Plattformbetrieb. Die Abfrage steht im Sicherheitsprotokoll.
     *
     * @return list<array{id: string, subject: string, previous_role: string, role: string, expires_at: DateTimeImmutable}>
     *
     * @throws AssignmentRefused
     */
    public static function open(?string $organizationId, string $by): array
    {
        self::assertLocal();
        $organizationId = $organizationId !== null ? strtolower($organizationId) : null;
        if (! self::installed() || ! self::allowed($organizationId, $by)) {
            throw new AssignmentRefused([self::NOT_ALLOWED]);
        }
        $out = [];
        foreach (DB::table(self::TABLE)->where('state', self::OPEN)->where('expires_at', '>', self::store(self::now()))
            ->when($organizationId === null, fn ($q) => $q->whereNull('organization_id'), fn ($q) => $q->where('organization_id', $organizationId))
            ->orderBy('subject')->orderBy('id')->get() as $row) {
            $out[] = ['id' => (string) $row->id, 'subject' => (string) $row->subject, 'previous_role' => (string) $row->previous_role,
                'role' => (string) $row->role, 'expires_at' => self::read((string) $row->expires_at)];
        }
        if (SecurityLog::installed()) {
            SecurityLog::step('access.proposal.viewed', null, 'ok', $organizationId, ['count' => count($out), ...PlatformAssignments::by($by)], null,
                new Actor('user', Str::isUuid($by) ? $by : null));
        }

        return $out;
    }

    /**
     * Vorschlag in einer Organisation bestätigen und dabei den Geltungsbereich wählen (E29). Daraus entsteht eine
     * Zuweisung nach den Regeln von {@see Assignments::request()}; braucht sie eine zweite Person, bleibt sie ein Antrag.
     *
     * @param  array<string, string>  $scopes  Geltungsbereiche, Typ → ID
     * @param  DateTimeImmutable|null  $validUntil  Ende der Zuweisung, exklusiv
     * @return string ID der Zuweisung
     *
     * @throws AssignmentRefused
     */
    public static function confirm(string $id, string $by, array $scopes, ?DateTimeImmutable $validUntil = null, ?string $basis = null): string
    {
        return self::decide($id, $by, false, function (stdClass $row) use ($by, $scopes, $validUntil, $basis): string {
            return Assignments::request(new Assignment(Assignment::PERSON, (string) $row->subject, (string) $row->organization_id, (string) $row->role, [], $scopes,
                new DateTimeImmutable(self::store(self::now()), new DateTimeZone('UTC')), $validUntil, $basis), $by);
        });
    }

    /**
     * Vorschlag für eine Plattformrolle bestätigen: wird zum Antrag, den eine zweite Person des Plattformbetriebs
     * bestätigt (E41).
     *
     * @return string ID der Zuweisung der Plattformrolle (Zustand beantragt)
     *
     * @throws AssignmentRefused
     */
    public static function confirmPlatform(string $id, string $by, DateTimeImmutable $validUntil, bool $freshFactor): string
    {
        PlatformAssignments::assertOperator($by, $freshFactor, 'access.proposal.confirmed');   // vor der Transaktion: Die Abweisung bleibt im Protokoll

        return self::decide($id, $by, true, fn (stdClass $row): string => PlatformAssignments::request(Assignment::PERSON, (string) $row->subject, (string) $row->role, $validUntil, $by, $freshFactor));
    }

    /**
     * Vorschlag ablehnen. Ablehnen darf, wer bestätigen dürfte, und die betroffene Person selbst (niemand muss eine
     * Rolle annehmen).
     *
     * @throws AssignmentRefused
     */
    public static function reject(string $id, string $by): void
    {
        self::assertWritable();
        self::guarded('access.proposal.rejected', $id, $by, function () use ($id, $by): string {
            $row = self::locked($id);
            if ($by !== $row->subject && ! self::allowed($row->organization_id !== null ? (string) $row->organization_id : null, $by)) {
                throw new AssignmentRefused([self::NOT_ALLOWED]);
            }
            self::close($row, self::REJECTED, $by, null);

            return (string) $row->id;
        });
    }

    /**
     * Gehört der Vorschlag zu dieser Organisation (ohne Organisation: zur Plattform)? Für die Seiten, die nur den
     * eigenen Bestand bearbeiten.
     *
     * @internal
     */
    public static function belongsTo(string $id, ?string $organizationId): bool
    {
        if (! self::installed() || ! Str::isUuid($id)) {
            return false;
        }
        $row = DB::table(self::TABLE)->where('id', strtolower($id))->first(['organization_id']);

        return $row !== null && ($row->organization_id === null ? $organizationId === null
            : $organizationId !== null && strtolower((string) $row->organization_id) === strtolower($organizationId));
    }

    /**
     * Offene Vorschläge für Plattformrollen, die mit dem Anschluss an Ident nicht lokal bleiben, verfallen lassen (PE5).
     *
     * @internal für {@see PlatformCutover}
     */
    public static function expireForIdent(): int
    {
        if (! SecurityLog::installed() || ! self::installed()) {
            return 0;
        }

        return DB::transaction(function (): int {
            $count = 0;
            foreach (DB::table(self::TABLE)->where('state', self::OPEN)->whereNull('organization_id')->orderBy('id')->lockForUpdate()->get() as $row) {
                if (PlatformCutover::stays(Assignment::PERSON, (string) $row->subject, (string) $row->role) === false) {
                    self::lapse($row, CarbonImmutable::instance(self::now()), ['reason' => PlatformCutover::REASON]);
                    $count++;
                }
            }

            return $count;
        });
    }

    /** @param  array<string, string>  $details */
    private static function lapse(stdClass $row, CarbonImmutable $now, array $details = []): void
    {
        DB::table(self::TABLE)->where('id', $row->id)->update(['state' => self::EXPIRED, 'previous_role' => null, 'decided_at' => self::store($now), 'updated_at' => self::store($now), 'updated_by_id' => self::SYSTEM]);
        SecurityLog::step('access.proposal.expired', ['type' => self::TARGET, 'id' => (string) $row->id], 'ok',
            $row->organization_id !== null ? (string) $row->organization_id : null, ['proposal_id' => (string) $row->id, ...$details], null, Actor::system());
    }

    /**
     * Offene Vorschläge nach Ablauf der Frist verfallen lassen; entschiedene und verfallene nach einem Jahr löschen.
     *
     * @internal täglich mit `eduksx:zuweisungen-pruefen`
     *
     * @return array{expired: int, pruned: int}
     */
    public static function expire(?DateTimeImmutable $now = null): array
    {
        if (! SecurityLog::installed() || ! self::installed()) {
            return ['expired' => 0, 'pruned' => 0];   // verfällt und gelöscht wird auch nach dem Wechsel zu Ident
        }
        $now = CarbonImmutable::instance($now ?? self::now());

        return DB::transaction(function () use ($now): array {
            $expired = 0;
            foreach (DB::table(self::TABLE)->where('state', self::OPEN)->where('expires_at', '<=', self::store($now))->orderBy('id')->lockForUpdate()->get() as $row) {
                self::lapse($row, $now);
                $expired++;
            }
            $pruned = DB::table(self::TABLE)->where('state', '<>', self::OPEN)->where('decided_at', '<', self::store($now->subDays(self::KEEP_DAYS)))->delete();
            if ($pruned > 0) {
                SecurityLog::record('access.proposal.pruned', null, ['count' => $pruned], null, Actor::system());
            }

            return ['expired' => $expired, 'pruned' => $pruned];
        });
    }

    /**
     * @param  callable(stdClass): string  $assign  legt Zuweisung oder Antrag an und liefert die ID
     *
     * @throws AssignmentRefused
     */
    private static function decide(string $id, string $by, bool $platform, callable $assign): string
    {
        self::assertWritable();

        return self::guarded('access.proposal.confirmed', $id, $by, function () use ($id, $by, $platform, $assign): string {
            $row = self::locked($id);
            if (($row->organization_id === null) !== $platform) {
                throw new AssignmentRefused([self::GONE]);
            }
            if ($by === $row->subject) {
                throw new AssignmentRefused(['Niemand bestätigt einen Vorschlag für sich selbst.']);
            }
            $assignmentId = $assign($row);
            self::close($row, self::CONFIRMED, $by, $assignmentId);

            return $assignmentId;
        });
    }

    /**
     * Schritt in einer Transaktion; eine Abweisung steht nach dem Zurückrollen im Sicherheitsprotokoll (nur ID des
     * Vorschlags, kein Konto der betroffenen Person).
     *
     * @param  Closure(): string  $step
     *
     * @throws AssignmentRefused
     */
    private static function guarded(string $action, string $id, string $by, Closure $step): string
    {
        try {
            return DB::transaction($step);
        } catch (AssignmentRefused $e) {
            $known = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->first(['id', 'organization_id']) : null;
            SecurityLog::step($action, $known !== null ? ['type' => self::TARGET, 'id' => (string) $known->id] : null, 'denied',
                $known !== null && $known->organization_id !== null ? (string) $known->organization_id : null,
                [...($known !== null ? ['proposal_id' => (string) $known->id] : []), ...PlatformAssignments::by($by)], null,
                new Actor('user', Str::isUuid($by) ? $by : null));
            throw $e;
        }
    }

    /** @throws AssignmentRefused */
    private static function locked(string $id): stdClass
    {
        $row = Str::isUuid($id) ? DB::table(self::TABLE)->where('id', strtolower($id))->lockForUpdate()->first() : null;
        if ($row === null || $row->state !== self::OPEN || self::read((string) $row->expires_at) <= self::now()) {
            throw new AssignmentRefused([self::GONE]);
        }

        return $row;
    }

    private static function close(stdClass $row, string $state, string $by, ?string $assignmentId): void
    {
        $now = self::store(self::now());
        DB::table(self::TABLE)->where('id', $row->id)->update(['state' => $state, 'previous_role' => null, 'decided_by_id' => $by, 'decided_at' => $now, 'assignment_id' => $assignmentId,
            'updated_at' => $now, 'updated_by_id' => $by]);
        SecurityLog::step('access.proposal.'.$state, ['type' => self::TARGET, 'id' => (string) $row->id], 'ok',
            $row->organization_id !== null ? (string) $row->organization_id : null,
            ['proposal_id' => (string) $row->id, ...($assignmentId !== null ? ['assignment_id' => $assignmentId] : []), ...PlatformAssignments::by($by)], null,
            new Actor('user', Str::isUuid($by) ? $by : null));
    }

    /** Dürfte das Konto Vorschläge dieser Organisation bzw. der Plattform bestätigen? */
    private static function allowed(?string $organizationId, string $by): bool
    {
        if ($by === '' || $by === self::SYSTEM) {
            return false;
        }
        if ($organizationId === null) {
            return PlatformAssignments::enabled() && PlatformAssignments::isOperator($by);
        }
        if (! Str::isUuid($organizationId) || $organizationId === AccessState::PLATFORM) {
            return false;
        }
        $whole = new Assignment(Assignment::PERSON, 'vorschlag', $organizationId, Assignments::ORG_ADMIN, [], ['organization' => $organizationId], self::now());

        return GrantAuthority::problems(AccessAdministration::ASSIGNMENTS_CREATE, Assignments::own($organizationId, $by), $whole, Module::key()) === [];
    }

    private static function assertLocal(): void
    {
        if (! AccessState::enabled() || ! AccessState::local()) {
            throw new LogicException('Vorschläge zur Übernahme: nur im lokalen Betrieb mit eingeschaltetem Sperrstand.');
        }
    }

    private static function assertWritable(): void
    {
        self::assertLocal();
        if (! SecurityLog::installed() || ! self::installed()) {
            throw new LogicException('Vorschläge zur Übernahme: Tabelle oder Sicherheitsprotokoll fehlen (php artisan vendor:publish --tag=eduksx-access-assignment-migrations, --tag=eduksx-security-migrations).');
        }
    }

    private static function store(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function read(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable(substr($time, 0, 19), new DateTimeZone('UTC'));
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }
}
