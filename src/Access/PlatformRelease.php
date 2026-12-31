<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\EmergencyAccess;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\ModeAccounts;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Weg zum Stichtag (Architektur KONZEPT-ROLLEN §8p PE2, PE3; docs/KONZEPT-ROLLEN.md F139; #563): Zwei Personen bestätigen über Ident,
 * dass ihre Betriebsrolle wirkt, danach gibt der Betrieb den Wechsel mit `eduksx:ident-wechsel` zu zweit frei. Ohne Freigabe weist
 * {@see AuthMode::switchTo()} den Wechsel ab und prüft dabei alles nochmals. {@see PlatformCutover} regelt die Wirkung.
 *
 * Nur wenn der lokale Teil neben Ident eingeschaltet ist und das Manifest eine Betriebsrolle kennt; sonst gibt es keine lokalen
 * Plattformrollen, die eine Lücke lassen könnten.
 *
 * @internal
 */
final class PlatformRelease
{
    public const TABLE = 'access_platform_cutover_marks';

    /** So lange gelten Bestätigung und Freigabe (PE2, PE3 b). */
    public const VALID_DAYS = 7;

    /** So viele Tage muss die Betriebsrolle in Ident schon bestehen (PE3 a, MX22). */
    public const HELD_DAYS = 7;

    /** So viele verschiedene Personen bestätigen. */
    public const OPERATORS = 2;

    public const RELEASE_MISSING = 'release_missing';

    public const OPERATORS_MISSING = 'operators_missing';

    public const EMERGENCY_MISSING = 'emergency_missing';

    public const SERVICES_UNANNOUNCED = 'services_unannounced';

    private const OPERATOR = 'operator';

    private const RELEASE = 'release';

    /** Braucht der Wechsel von `local` hier eine Freigabe? */
    public static function applies(): bool
    {
        return AccessState::enabled() && AccessState::beside() && AuthMode::current() === 'local' && AccessState::platformNeeded()
            && PlatformAssignments::operatorRole() !== null && KnownTables::has(PlatformAssignments::TABLE);
    }

    public static function installed(): bool
    {
        return KnownTables::has(self::TABLE);
    }

    /**
     * Stand für die Seite «Plattformbetrieb»; null, wenn nichts zu bestätigen ist.
     *
     * @return array{confirmed: int, needed: int, own_until: CarbonImmutable|null, may: bool, too_new: bool}|null
     */
    public static function status(string $account): ?array
    {
        if (! self::applies() || ! self::installed()) {
            return null;
        }
        $valid = self::valid();
        $entry = self::operatorEntry($account);

        return ['confirmed' => count($valid), 'needed' => self::OPERATORS, 'own_until' => $valid[$account] ?? null,
            'may' => $entry !== null && $entry->heldFor(self::HELD_DAYS, self::now()), 'too_new' => $entry !== null && ! $entry->heldFor(self::HELD_DAYS, self::now())];
    }

    /**
     * Die angemeldete Person bestätigt, dass ihre Betriebsrolle aus Ident wirkt (PE3 b). Geprüft am Token dieser Sitzung; gespeichert
     * werden nur Konto und Zeitpunkt.
     *
     * @throws AssignmentRefused
     */
    public static function confirm(string $account, bool $freshFactor): void
    {
        $entry = self::applies() ? self::operatorEntry($account) : null;
        $problem = match (true) {
            ! self::installed() => 'Die Tabelle der Bestätigungen fehlt (php artisan vendor:publish --tag=eduksx-access-assignment-migrations, dann migrate).',
            $entry === null => __('eduksx::access.cutover_not_operator'),
            ! $freshFactor => __('eduksx::access.hold_step_up'),
            ! $entry->heldFor(self::HELD_DAYS, self::now()) => __('eduksx::access.cutover_too_new', ['days' => self::HELD_DAYS]),
            default => null,
        };
        $actor = new Actor('user', Str::isUuid($account) ? $account : null);
        if ($problem !== null) {
            SecurityLog::step('access.cutover.confirmed', null, 'denied', null, PlatformAssignments::by($account), null, $actor);

            throw new AssignmentRefused([is_string($problem) ? $problem : 'access.cutover']);
        }
        DB::transaction(function () use ($account, $actor): void {
            AccessState::hold(AccessState::PLATFORM, AccessState::IDENT);   // ein Entzug zur selben Zeit kommt vorher oder nachher, nie dazwischen
            $entry = self::operatorEntry($account) ?? throw new AssignmentRefused([(string) trans('eduksx::access.cutover_not_operator')]);
            DB::table(self::TABLE)->where('account_id', $account)->delete();
            self::insert(self::OPERATOR, $account, null, CarbonImmutable::instance($entry->validUntil));
            SecurityLog::step('access.cutover.confirmed', null, 'ok', null, PlatformAssignments::by($account), null, $actor);
        });
    }

    /** Wie viele Personen haben ihre Betriebsrolle aus Ident gültig bestätigt? */
    public static function operators(): int
    {
        return count(self::valid());
    }

    /**
     * Was vor dem Wechsel noch fehlt (PE3), ohne die Freigabe selbst.
     *
     * @return list<self::OPERATORS_MISSING|self::EMERGENCY_MISSING>
     */
    public static function missing(): array
    {
        $accounts = Federation::accounts();

        return [
            ...(self::operators() < self::OPERATORS ? [self::OPERATORS_MISSING] : []),
            ...($accounts instanceof ModeAccounts && EmergencyAccess::ready($accounts) ? [] : [self::EMERGENCY_MISSING]),
        ];
    }

    /** Grund, warum die Oberfläche den Wechsel auf `$mode` abweist; null: frei. */
    public static function refusal(string $mode): ?string
    {
        if (! self::applies()) {
            return null;
        }
        $missing = self::missing();
        $released = self::installed() && DB::table(self::TABLE)->where('kind', self::RELEASE)->where('mode', $mode)->where('expires_at', '>', self::store(self::now()))->exists();

        return $missing[0] ?? ($released ? null : self::RELEASE_MISSING);
    }

    /**
     * Welche lokalen Plattformrollen mit dem Wechsel ruhen und welche bleiben, je Rolle mit den internen Kennungen (PE2). Nur für die
     * Ausgabe des Befehls; weder speichern noch exportieren.
     *
     * @return array{rests: array<string, list<string>>, stays: array<string, list<string>>}
     */
    public static function preview(string $mode): array
    {
        $out = ['rests' => [], 'stays' => []];
        $accounts = Federation::accounts();
        foreach (DB::table(PlatformAssignments::TABLE)->whereNull(PlatformAssignments::TABLE.'.dormant_at')->whereIn('state', [PlatformAssignments::ACTIVE, PlatformAssignments::SUSPENDED])
            ->where('valid_until', '>', self::store(self::now()))->orderBy('role')->orderBy('subject')->get(['actor', 'subject', 'role', 'tier']) as $row) {
            $subject = (string) $row->subject;
            $user = $row->actor === Assignment::PERSON ? $accounts?->find($subject) : null;
            $stays = $row->tier === EmergencyRole::TIER || ($mode === 'mixed' && $user !== null && $accounts instanceof ModeAccounts && $accounts->isExternal($user)
                && ! $accounts->isEmergency($user) && ! LocalStanding::isLinked($subject) && in_array((string) $row->role, PlatformAssignments::lightRoles(), true));
            $out[$stays ? 'stays' : 'rests'][(string) $row->role][] = $subject;
        }

        return $out;
    }

    /** Wechsel freigeben; im Protokoll stehen Auftrag und Anzahl je Rolle, die Kürzel im Eintrag des Befehls (PE8). */
    public static function release(string $mode, string $reference): CarbonImmutable
    {
        $counts = array_map(count(...), self::preview($mode)['rests']);

        return DB::transaction(function () use ($mode, $reference, $counts): CarbonImmutable {
            DB::table(self::TABLE)->where('kind', self::RELEASE)->delete();
            $until = self::insert(self::RELEASE, null, $mode);
            SecurityLog::step('access.cutover.released', null, 'ok', null, ['mode' => $mode, 'roles' => implode(', ', array_map(fn (string $role, int $count): string => $role.': '.$count, array_keys($counts), $counts))],
                $reference, new Actor('console'));

            return $until;
        });
    }

    /** Mit dem Wechsel gelöscht (PE3 b). */
    public static function clear(): void
    {
        if (self::installed()) {
            DB::table(self::TABLE)->delete();
        }
    }

    /** Bestätigung eines Kontos verwerfen, etwa wenn sich seine Verknüpfung ändert. */
    public static function forget(string $account): void
    {
        if (self::installed()) {
            DB::table(self::TABLE)->where('account_id', $account)->delete();
        }
    }

    /**
     * Ident oder das Modul hat etwas gesperrt, entzogen oder wieder freigegeben (PE3 b). Bei einem Konto verfällt seine Bestätigung,
     * bei einer Zuweisung, Rolle oder dem Modul verfallen alle: Welche Zuweisung zählte, speichert das Modul nicht.
     *
     * @internal für {@see AccessState}, in dessen Transaktion
     *
     * @param  list<array{kind: string, id: string, ...}>  $changes
     */
    public static function withdrawn(array $changes): void
    {
        if (! self::installed()) {
            return;
        }
        $kinds = array_column($changes, 'kind');
        if (array_intersect($kinds, [AccessState::ASSIGNMENT, AccessState::ROLE, AccessState::MODULE]) !== []) {
            DB::table(self::TABLE)->where('kind', self::OPERATOR)->delete();
        } elseif (in_array(AccessState::ACCOUNT, $kinds, true)) {
            $accounts = array_column(array_filter($changes, fn (array $change): bool => $change['kind'] === AccessState::ACCOUNT), 'id');
            foreach (DB::table(self::TABLE)->where('kind', self::OPERATOR)->pluck('account_id') as $id) {
                if (array_intersect(LocalStanding::references((string) $id), $accounts) !== []) {
                    self::forget((string) $id);
                }
            }
        }
    }

    /** @return int gelöschte, verfallene Vermerke */
    public static function prune(): int
    {
        if (! self::installed()) {
            return 0;
        }
        $valid = AccessState::connected() ? array_keys(self::valid(false)) : [];

        return DB::table(self::TABLE)->where(fn ($query) => $query->where('expires_at', '<=', self::store(self::now()))
            ->orWhere(fn ($query) => $query->where('kind', self::OPERATOR)->whereNotIn('account_id', $valid)))->delete();
    }

    /**
     * Gültige Bestätigungen: nicht verfallen, Konto verknüpft und nicht gesperrt, und der Stand von Ident ist aktuell. Was Ident seither
     * entzogen oder gesperrt hat, löscht {@see withdrawn()} schon beim Eintreffen.
     *
     * @param  bool  $current  nur mit aktuellem Stand von Ident: Ist er veraltet, zählt keine
     * @return array<string, CarbonImmutable> Konto → gültig bis
     */
    private static function valid(bool $current = true): array
    {
        $accounts = Federation::accounts();
        if (! self::installed() || $accounts === null || ($current && AccessState::isStale(AccessState::PLATFORM, AccessState::IDENT))) {
            return [];
        }
        $out = [];
        foreach (DB::table(self::TABLE)->where('kind', self::OPERATOR)->where('expires_at', '>', self::store(self::now()))->orderBy('id')->get() as $row) {
            $id = (string) $row->account_id;
            $user = $accounts->find($id);
            if ($user !== null && ! $accounts->isLocked($user) && LocalStanding::isLinked($id) && ! AccessState::isBlocked(AccessState::PLATFORM, AccessState::ACCOUNT, $id)) {
                $out[$id] = CarbonImmutable::parse((string) $row->expires_at, 'UTC');
            }
        }

        return $out;
    }

    /** Betriebsrolle aus dem Token von Ident dieser Sitzung; Notfall- und Servicekonten nie. */
    private static function operatorEntry(string $account): ?PlatformEntry
    {
        $role = PlatformAssignments::operatorRole();
        $own = array_filter(LocalStanding::isEmergencyAccount($account) ? [] : AccessSession::platformEntriesOf($account) ?? [], fn (PlatformEntry $entry): bool => $entry->role === $role);
        usort($own, fn (PlatformEntry $a, PlatformEntry $b): int => ($a->validFrom ?? $a->validUntil) <=> ($b->validFrom ?? $b->validUntil));   // die älteste zählt

        return $own[0] ?? null;
    }

    private static function insert(string $kind, ?string $account, ?string $mode, ?CarbonImmutable $end = null): CarbonImmutable
    {
        $now = self::now();
        $until = $now->addDays(self::VALID_DAYS);
        $until = $end !== null && $end->lessThan($until) ? $end->utc() : $until;   // nie länger als die Rolle in Ident
        DB::table(self::TABLE)->insert(['id' => (string) Str::uuid7(), 'kind' => $kind, 'account_id' => $account, 'mode' => $mode, 'created_at' => self::store($now), 'expires_at' => self::store($until)]);

        return $until;
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfSecond();
    }

    private static function store(CarbonImmutable $time): string
    {
        return $time->format('Y-m-d H:i:s');
    }
}
