<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\EndsFederatedSessions;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;

/**
 * Ruhende lokale Zuweisungen (Architektur KONZEPT-ROLLEN §8h MX6, MX7, MX9; docs/KONZEPT-ROLLEN.md E108; #442). Eine
 * ruhende Zuweisung bleibt gespeichert, wirkt aber in keiner Sitzung und zählt nirgends mit. Gründe:
 *
 * - {@see LINKED}: Das Konto ist mit Ident verknüpft.
 * - {@see ORGANIZATION}: Ident führt die Organisation.
 * - {@see PLATFORM}: Plattformrolle ohne fachliche Kennzeichnung, sie kommt nur noch aus Ident.
 * - {@see REGISTER}: aus dem Ruheregister nach dem Zurückspielen einer Sicherung.
 * - {@see MODE}: Das Konto darf sich im geltenden Anmeldemodus nicht lokal anmelden.
 *
 * Nichts weckt sie von selbst, auch nicht das Lösen der Verknüpfung, das Ausschalten von Ident oder ein Befehl. Zurück
 * kommt sie nur als neue Vergabe durch eine andere Person: `Assignments::reinstate()`,
 * `PlatformAssignments::reinstate()`. Sie endet mit ihrem Ablauf, spätestens nach {@see MAX_MONTHS} Monaten.
 *
 * @experimental
 */
final class DormantAssignments
{
    public const LINKED = 'linked';

    public const ORGANIZATION = 'organization';

    public const PLATFORM = 'platform';

    public const MODE = 'mode';

    /** Nach dem Zurückspielen einer Sicherung aus dem Ruheregister ({@see RestRegister}), mit dem Zeitpunkt von damals. */
    public const REGISTER = 'register';

    /** Spätestens nach so vielen Monaten endet eine ruhende Zuweisung (MX6; Frist ZU PRÜFEN). */
    public const MAX_MONTHS = 12;

    private const OPEN = ['requested', 'active', 'suspended'];

    /** Tabelle → Anfang der Aktion und Art des Ziels im Sicherheitsprotokoll. */
    private const TABLES = [
        'access_assignments' => ['access.assignment.', 'assignment'],
        PlatformAssignments::TABLE => ['access.platform.', PlatformAssignments::TARGET],
    ];

    /**
     * Alle lokalen Zuweisungen des Kontos ruhen lassen, beim Verknüpfen in derselben Transaktion. Hängt nur daran, ob
     * Ident angeschlossen ist, nicht am Schalter für den lokalen Teil.
     *
     * @return int Anzahl der Zuweisungen, die neu ruhen
     */
    public static function restAccount(string $account, string $reason = self::LINKED): int
    {
        $count = 0;
        foreach (array_keys(self::TABLES) as $table) {
            foreach (self::rows($table, ['subject' => $account]) as $row) {
                $count += $row->actor === Assignment::PERSON ? self::rest($table, $row, $reason) : 0;
            }
        }

        return $count;
    }

    /** Zuweisungen in einer Organisation ruhen lassen, die Ident führt: besonders geschützte sofort, übrige nach der Frist (MX9). */
    public static function restOrganization(string $organizationId): int
    {
        $started = IdentTransitions::ledSince($organizationId);
        if ($started === null) {
            return 0;
        }
        $over = CarbonImmutable::now('UTC')->greaterThanOrEqualTo($started->addDays(LocalStanding::TRANSITION_DAYS));
        $count = 0;
        foreach (self::rows('access_assignments', ['organization_id' => strtolower($organizationId)]) as $row) {
            if ($over || $row->state === Assignments::REQUESTED || Assignments::sharp($row)) {
                $count += self::rest('access_assignments', $row, self::ORGANIZATION);
            }
        }

        return $count;
    }

    /**
     * Täglich und nach einem Wechsel des Anmeldemodus: festhalten, was nach den geltenden Regeln nicht mehr wirkt, und
     * ruhende Zuweisungen nach der Frist beenden. Läuft auch, wenn der lokale Teil ausgeschaltet ist.
     *
     * @return array{rested: int, ended: int}
     */
    public static function run(): array
    {
        $result = ['rested' => 0, 'ended' => 0];
        if (! SecurityLog::installed()) {
            return $result;
        }
        if (AccessState::connected()) {
            IdentTransitions::connect();
            PlatformCutover::expireOpen();
            $platformRested = 0;
            $settles = PlatformCutover::settles();
            $today = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
            foreach (IdentTransitions::led() as $organizationId) {
                $result['rested'] += self::restOrganization($organizationId);
            }
            foreach (array_keys(self::TABLES) as $table) {
                $platform = $table === PlatformAssignments::TABLE;
                foreach (self::rows($table) as $row) {
                    $account = (string) $row->subject;
                    $reason = match (true) {
                        $platform && (string) $row->valid_until <= $today => null,   // abgelaufen: wirkt nicht und endet mit ihrem Ablauf
                        $platform && $row->actor === Assignment::SERVICE => $settles ? self::PLATFORM : null,   // PE6
                        $row->actor !== Assignment::PERSON => null,
                        LocalStanding::isLinked($account) => IdentAccounts::misconfigured() ? null : self::LINKED,   // sonst schriebe ein Fehler der Einstellungen das Ruhen fest (#474); wirksam ist sie ohnehin nicht
                        $platform && ! AccessState::beside() && ($row->tier ?? null) !== EmergencyRole::TIER && $settles
                            && PlatformCutover::stays(Assignment::PERSON, $account, (string) $row->role) === false => self::PLATFORM,   // sonst wirkte sie nach dem Ausschalten von Ident wieder (PE7)
                        ! AccessState::beside() => null,   // Notfallkonten und Externe kennt nur der eingeschaltete lokale Teil
                        LocalStanding::isEmergency($account) => ($row->tier ?? null) === EmergencyRole::TIER ? null : self::PLATFORM,   // nur die feste Rolle (MX10)
                        ($row->tier ?? null) === EmergencyRole::TIER => null,   // kein Notfallkonto mehr: wirkt nicht, der Befehl entfernt sie
                        $platform => $settles && PlatformCutover::stays(Assignment::PERSON, $account, (string) $row->role) === false ? self::PLATFORM : null,
                        ! LocalStanding::allows($account) => self::MODE,
                        default => null,
                    };
                    $rested = $reason === null ? 0 : self::rest($table, $row, $reason);
                    $result['rested'] += $rested;
                    $platformRested += $reason === self::PLATFORM ? $rested : 0;
                }
            }
            PlatformCutover::report($platformRested);
        }
        $before = CarbonImmutable::now('UTC')->subMonths(self::MAX_MONTHS)->format('Y-m-d H:i:s');
        foreach (self::TABLES as $table => [$action, $target]) {
            if (! self::ready($table)) {
                continue;
            }
            foreach (DB::table($table)->whereIn('state', self::OPEN)->where('dormant_at', '<=', $before)->orderBy('id')->get() as $row) {
                DB::transaction(fn () => self::end($table, $row, 'system'));
                self::log($action.'dormancy_ended', $target, $row, []);
                $result['ended']++;
            }
        }

        return $result;
    }

    /**
     * Austritt aus einer Organisation (MX6): ruhende Zuweisungen des Kontos dort beenden. Die übrigen beendet das Modul mit
     * `AccountLifecycle::removeMembership()`.
     *
     * @internal
     */
    public static function leave(string $account, string $organizationId): void
    {
        $table = 'access_assignments';
        if (! self::ready($table)) {
            return;
        }
        foreach (DB::table($table)->where('subject', $account)->whereIn('organization_id', IdentTransitions::sameOrganization($organizationId))
            ->whereIn('state', self::OPEN)->whereNotNull('dormant_at')->orderBy('id')->get() as $row) {
            DB::transaction(fn () => self::end($table, $row, 'system'));
            self::log('access.assignment.dormancy_ended', 'assignment', $row, ['reason' => 'left']);
        }
    }

    /**
     * Ruhende Zuweisungen eines Kontos für die Auskunft (MX6), ohne Geltungsbereiche. Prüft kein Recht und
     * protokolliert nichts: Das ist Sache der Auskunft im Modul.
     *
     * @return list<array{id: string, organization_id: string|null, role: string|null, dormant_at: DateTimeImmutable, reason: string, valid_until: DateTimeImmutable|null}>
     */
    public static function of(string $account): array
    {
        $out = [];
        foreach (array_keys(self::TABLES) as $table) {
            if (! self::ready($table)) {
                continue;
            }
            $platform = $table === PlatformAssignments::TABLE;
            foreach (DB::table($table)->where('subject', $account)->whereIn('state', self::OPEN)->whereNotNull('dormant_at')->orderBy('id')->get() as $row) {
                $role = $platform ? $row->role : $row->function_role;
                $out[] = ['id' => (string) $row->id, 'organization_id' => $platform ? null : (string) $row->organization_id, 'role' => $role === null ? null : (string) $role,
                    'dormant_at' => self::read((string) $row->dormant_at), 'reason' => (string) $row->dormant_reason,
                    'valid_until' => $row->valid_until === null ? null : self::read((string) $row->valid_until)];
            }
        }

        return $out;
    }

    /**
     * Was nach dem Ruheregister ruhen muss, mit dem Zeitpunkt aus dem Register: Fristen laufen weiter (MX6).
     *
     * @internal für {@see RestRegister}
     *
     * @param  array<string, string>  $where
     * @param  CarbonImmutable|null  $createdBefore  nur bis zu diesem Zeitpunkt angelegte Zeilen
     */
    public static function fromRegister(bool $platform, array $where, CarbonImmutable $at, ?CarbonImmutable $createdBefore = null): int
    {
        $table = $platform ? PlatformAssignments::TABLE : 'access_assignments';
        if (! self::ready($table)) {
            return 0;
        }

        return DB::table($table)->where($where)->whereIn('actor', $platform ? [Assignment::PERSON, Assignment::SERVICE] : [Assignment::PERSON])->whereIn('state', self::OPEN)->whereNull('dormant_at')
            ->when($platform, fn ($query) => $query->where('tier', '<>', EmergencyRole::TIER))
            ->when($createdBefore !== null, fn ($query) => $query->where('created_at', '<=', $createdBefore?->format('Y-m-d H:i:s')))
            ->update(['dormant_at' => $at->format('Y-m-d H:i:s'), 'dormant_reason' => self::REGISTER, 'updated_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'), 'updated_by_id' => 'system',
                ...($platform ? [] : ['lock_version' => DB::raw('lock_version + 1')])]);
    }

    /**
     * Alle lokalen Zuweisungen von Personen und die Plattformrollen von Servicekonten ruhen lassen, ausser den festen Rollen der Notfallkonten (Notfallweg).
     *
     * @internal für {@see RestRegister}
     */
    public static function restAll(): int
    {
        $count = 0;
        foreach (array_keys(self::TABLES) as $table) {
            foreach (self::rows($table) as $row) {
                $count += ($row->tier ?? null) === EmergencyRole::TIER || ($row->actor !== Assignment::PERSON && $table !== PlatformAssignments::TABLE) ? 0 : self::rest($table, $row, self::REGISTER);
            }
        }

        return $count;
    }

    /**
     * Was jetzt ruht, für den Anfang des Ruheregisters.
     *
     * @internal für {@see RestRegister}
     *
     * @return iterable<array{0: bool, 1: string, 2: CarbonImmutable}>
     */
    public static function open(): iterable
    {
        foreach (array_keys(self::TABLES) as $table) {
            if (self::ready($table)) {
                foreach (DB::table($table)->whereIn('state', self::OPEN)->whereNotNull('dormant_at')->orderBy('id')->get(['id', 'dormant_at']) as $row) {
                    yield [$table === PlatformAssignments::TABLE, (string) $row->id, CarbonImmutable::parse((string) $row->dormant_at, 'UTC')];
                }
            }
        }
    }

    /**
     * Offener Antrag auf eine Plattformrolle verfällt mit dem Anschluss an Ident (PE5).
     *
     * @internal für {@see PlatformCutover}
     */
    public static function expireRequest(stdClass $row): bool
    {
        return DB::transaction(function () use ($row): bool {
            $open = DB::table(PlatformAssignments::TABLE)->where('id', $row->id)->where('state', 'requested')->lockForUpdate()->first();
            if ($open === null) {
                return false;
            }
            self::end(PlatformAssignments::TABLE, $open, 'system');
            self::log('access.platform.rejected', PlatformAssignments::TARGET, $open, ['reason' => PlatformCutover::REASON]);

            return true;
        });
    }

    /**
     * Ruhende Zeile beenden; der Aufrufer protokolliert.
     *
     * @internal
     */
    public static function end(string $table, stdClass $row, string $by): void
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $open = $row->state === 'requested';
        // schon während des Ruhens abgelaufen: Ende ist der Ablauf, sonst begänne die Aufbewahrung neu (PE8)
        $until = $row->valid_until === null ? $now : CarbonImmutable::parse((string) $row->valid_until, 'UTC');
        $ended = $until->lessThan($now) ? $until : $now;
        DB::table($table)->where('id', $row->id)->update([
            ...($open ? ['state' => 'rejected', 'decided_by_id' => $by, 'decided_at' => $now] : ['state' => 'revoked', 'ended_by_id' => $by, 'ended_at' => $ended]),
            'updated_at' => $now, 'updated_by_id' => $by, ...self::version($table, $row),
        ]);
    }

    private static function rest(string $table, stdClass $row, string $reason): int
    {
        [$action, $target] = self::TABLES[$table];
        $now = CarbonImmutable::now('UTC')->startOfSecond();

        return DB::transaction(function () use ($table, $row, $reason, $action, $target, $now): int {
            $changed = DB::table($table)->where('id', $row->id)->whereNull('dormant_at')->whereIn('state', self::OPEN)
                ->update(['dormant_at' => $now, 'dormant_reason' => $reason, 'updated_at' => $now, 'updated_by_id' => 'system', ...self::version($table, $row)]);
            if ($changed !== 1) {
                return 0;
            }
            RestRegister::record($table === PlatformAssignments::TABLE ? RestRegister::PLATFORM : RestRegister::ASSIGNMENT, (string) $row->id, $now);
            self::log($action.'dormant', $target, $row, ['reason' => $reason]);
            if ($table === PlatformAssignments::TABLE && $reason === self::PLATFORM) {
                DB::afterCommit(fn () => self::announce($row, $now));
            }
            // was aus dieser Zuweisung delegiert ist, ruht mit
            foreach ($table === 'access_assignments' ? self::rows($table, ['delegated_from' => $row->id]) : [] as $delegation) {
                $changed += self::rest($table, $delegation, $reason);
            }

            return $changed;
        });
    }

    /** Meldung an die Person (PE8) und Ende ihrer Sitzungen, soweit das Modul es anbietet (PE4). Ein Fehler hält den Lauf nicht auf. */
    private static function announce(stdClass $row, CarbonImmutable $at): void
    {
        rescue(function () use ($row): void {
            $accounts = Federation::accounts();
            if ($row->actor === Assignment::PERSON && $accounts instanceof EndsFederatedSessions) {
                $accounts->endingAllSessions((string) $row->subject);
            }
        });
        rescue(fn () => event(new PlatformRoleRested((string) $row->id, (string) $row->actor, (string) $row->subject, (string) $row->role, $at->format('Y-m-d\TH:i:s\Z'))));
    }

    /**
     * Offene, wirksame und gesperrte Zuweisungen, die noch nicht ruhen.
     *
     * @param  array<string, mixed>  $where
     * @return list<stdClass>
     */
    private static function rows(string $table, array $where = []): array
    {
        return self::ready($table) ? array_values(DB::table($table)->where($where)->whereIn('state', self::OPEN)->whereNull('dormant_at')->orderBy('id')->get()->all()) : [];
    }

    private static function ready(string $table): bool
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, 'dormant_at');
    }

    /** @return array<string, int> */
    private static function version(string $table, stdClass $row): array
    {
        return $table === 'access_assignments' ? ['lock_version' => (int) $row->lock_version + 1] : [];
    }

    /** @param  array<string, string>  $details */
    private static function log(string $action, string $target, stdClass $row, array $details): void
    {
        if (SecurityLog::installed()) {
            SecurityLog::step($action, ['type' => $target, 'id' => (string) $row->id], 'ok', isset($row->organization_id) ? (string) $row->organization_id : null,
                ['assignment_id' => (string) $row->id, 'source' => AccessState::LOCAL, ...$details], null, Actor::system());
        }
    }

    private static function read(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable(substr($time, 0, 19), new DateTimeZone('UTC'));
    }
}
