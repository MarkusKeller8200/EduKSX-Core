<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use stdClass;
use Throwable;

/**
 * Notfallzugriff des Plattformbetriebs im neuen Rollenmodell (docs/KONZEPT-ROLLEN.md R8, E42, E79, F90; #316).
 * Ein Plattformkonto erhält für höchstens 60 Minuten einzelne, ausdrücklich genannte Rechte einer Organisation; die
 * Organisation wird gemeldet, und ISV oder Datenschutz sichten den Zugriff danach.
 *
 *     $id = EmergencyGrants::start($platformClaim, $organizationId, ['pupils.support'], 'incident', 'INC-2026-118', 30);
 *     AccessCheck::decideEmergency($platformClaim, new AccessRequest('pupils.support', $organizationId, records: [$pupilId]));
 *     EmergencyGrants::end($platformClaim, $id);
 *     EmergencyGrants::review($organizationId, $id, $account, EmergencyGrants::APPROPRIATE);   // ISV oder Datenschutz
 *
 * Regeln:
 * - Start nur mit einer Plattformrolle aus {@see startRoles()} (Recht `access.emergency.start`, ab Werk die
 *   Betriebsrolle der Plattform), nur Personen, mit frischem zweitem Faktor und aktuellem Sperrstand der Plattform.
 * - Umfang: einzelne Rechte des Moduls im Kontext der Organisation, die `sensitive` oder `elevated` sind; nie ein
 *   Export (Q6). Anlass aus festem Satz und Auftragsreferenz ohne Leerzeichen (Q4); keine Verlängerung, je Konto und
 *   Organisation höchstens ein laufender Zugriff (Q5).
 * - Jede Nutzung steht mit den Referenzen der Datensätze im Sicherheitsprotokoll (`access.emergency_used`); ohne Eintrag
 *   kein Zugriff (Q2, Q7, E68).
 * - Sperre des Plattformkontos oder Verlust der Startrolle beendet den Zugriff sofort (Art «entzogen», Q3).
 * - Beginn, Ende, Ablauf, Entzug, häufige Starts, überfällige und kritische Sichtungen lösen
 *   {@see EmergencyGrantChanged} aus; das Modul stellt zu.
 * - Sichtung mit dem Organisationsrecht `access.emergency.review` (ab Werk ISV und Datenschutz, nie das auslösende
 *   Konto), Ergebnis aus festem Satz, einmalig, auch nach Fristablauf (Q1, Q10). Frist: 5 Arbeitstage (Mo–Fr, ohne
 *   Feiertage, Europe/Zurich) ab Ende; `eduksx.emergency.review_days` kann nur verkürzen.
 * - Die Zeile bleibt bis zur Sichtung oder Meldung ans Präsidium und danach 5 Jahre ab Ende; ein laufender Halt der
 *   Organisation hält sie zurück (Q12). Die Auftragsreferenz steht nur hier, nicht im Protokoll.
 *
 * Tabelle: `php artisan vendor:publish --tag=eduksx-access-assignment-migrations`. Die Sichtung prüft das Recht im
 * lokalen Betrieb selbst; mit Ident prüft das Modul es und ruft {@see review()} mit `$authorized = true` auf.
 *
 * @experimental
 */
final class EmergencyGrants
{
    public const TABLE = 'access_emergency_grants';

    /** Art des Ziels im Sicherheitsprotokoll. */
    public const TARGET = 'emergency_grant';

    /** Plattformrecht für den Start (Schutzklasse `system`: nur über {@see startRoles()}). */
    public const START = 'access.emergency.start';

    public const MAX_MINUTES = 60;

    /** Frist der Sichtung in Arbeitstagen ab Ende (Höchstwert). */
    public const REVIEW_DAYS = 5;

    /** Mehr Starts als so viele je Konto und Organisation in 24 Stunden werden gemeldet (Q5). */
    public const FREQUENT_STARTS = 3;

    public const RETENTION_YEARS = 5;

    public const TIMEZONE = 'Europe/Zurich';

    /** Anlass (Q4). */
    public const CAUSES = ['incident', 'outage', 'data_recovery', 'support_request'];

    public const ENDED = 'ended';

    public const EXPIRED = 'expired';

    public const REVOKED = 'revoked';

    public const APPROPRIATE = 'appropriate';

    public const NOT_APPROPRIATE = 'not_appropriate';

    public const UNCLEAR = 'unclear';

    public const RESULTS = [self::APPROPRIATE, self::NOT_APPROPRIATE, self::UNCLEAR];

    /** Empfänger der Meldungen zu Beginn und Ende (E42). */
    public const RECIPIENTS = ['org_admin', 'governance.security_officer', 'governance.data_protection_officer'];

    /** Kontrollrollen (E47). */
    public const CONTROL = ['governance.security_officer', 'governance.data_protection_officer'];

    public const PRESIDENT = 'board.president';

    /** Auftragsreferenz wie bei den Plattformrollen: Geschäftsnummer ohne Leerzeichen, mit mindestens einer Ziffer. */
    public const REFERENCE_PATTERN = PlatformAssignments::REFERENCE_PATTERN;

    private const NOT_ALLOWED = 'Für den Notfallzugriff fehlt die Plattformrolle mit dem Recht access.emergency.start (R8, E79).';

    /** Ist der Baustein nutzbar: Sicherheitsprotokoll und Tabelle vorhanden? */
    public static function installed(): bool
    {
        return SecurityLog::installed() && Schema::hasTable(self::TABLE);
    }

    /**
     * Plattformrollen mit dem Recht `access.emergency.start`: `eduksx.emergency.start_roles`, ab Werk die Betriebsrolle
     * der Plattform (`eduksx.access_platform.operator_role`).
     *
     * @return list<string>
     */
    public static function startRoles(): array
    {
        $roles = config('eduksx.emergency.start_roles');
        if (! is_array($roles) || $roles === []) {
            $operator = config('eduksx.access_platform.operator_role');
            $roles = is_string($operator) && $operator !== '' ? [$operator] : [];
        }

        return array_values(array_filter($roles, fn ($role): bool => is_string($role) && $role !== ''));
    }

    /**
     * Notfallzugriff beginnen. Gibt die ID zurück; jede Abweisung steht im Sicherheitsprotokoll.
     *
     * @param  list<string>  $abilities  einzelne Rechte des Moduls mit `sensitive` oder `elevated`
     *
     * @throws AssignmentRefused
     */
    public static function start(PlatformClaim $claim, string $organizationId, array $abilities, string $cause, string $reference, int $minutes = self::MAX_MINUTES): string
    {
        self::assertInstalled();
        $organization = Str::isUuid($organizationId) ? strtolower($organizationId) : null;
        $actor = self::actor($claim->subject);
        if ($organization === null) {
            self::refuse($claim, null, 'organization', 'Die Organisation fehlt.');
        }
        $permission = self::permission($claim);
        if ($permission !== null) {
            self::refuse($claim, $organization, $permission, match ($permission) {
                'step_up' => 'Der Notfallzugriff verlangt eine frische Bestätigung mit dem zweiten Faktor (R7).',
                'stale' => 'Der Sperrstand der Plattform ist nicht aktuell; der Notfallzugriff ist gesperrt (E62).',
                default => self::NOT_ALLOWED,
            });
        }
        if ($minutes < 1 || $minutes > self::MAX_MINUTES) {
            self::refuse($claim, $organization, 'minutes', 'Der Notfallzugriff dauert 1 bis 60 Minuten; eine Verlängerung gibt es nicht (Q5).');
        }
        if (! in_array($cause, self::CAUSES, true)) {
            self::refuse($claim, $organization, 'cause', 'Bitte einen Anlass aus der Liste wählen (Störung, Ausfall, Wiederherstellung, Supportfall).');
        }
        if (preg_match(self::REFERENCE_PATTERN, $reference) !== 1) {
            self::refuse($claim, $organization, 'reference', PlatformAssignments::REFERENCE_HINT);
        }
        $scope = self::scope($organization, $abilities);
        if ($scope === null) {
            self::refuse($claim, $organization, 'abilities', 'Der Umfang nennt einzelne Rechte des Moduls mit besonderem oder erhöhtem Schutz, keinen Export (Q6).');
        }

        $now = self::now();
        try {
            $result = self::insert($claim, $organization, $scope, $cause, $reference, $minutes, $now, $actor);
        } catch (UniqueConstraintViolationException) {
            $result = null;   // gleichzeitiger Start: der Index lässt nur einen laufenden Zugriff zu
        }
        if ($result === null) {
            self::refuse($claim, $organization, 'running', 'Für diese Organisation läuft schon ein Notfallzugriff; erst beenden, dann neu starten (Q5).');
        }
        self::notify($organization, $result['id'], 'started', $claim->subject, $scope, $now, $result['ends'], null);
        if ($result['starts'] > self::FREQUENT_STARTS) {
            SecurityLog::step('access.emergency_frequent', ['type' => self::TARGET, 'id' => $result['id']], 'ok', $organization, ['starts' => $result['starts']], null, Actor::system());
            self::notify($organization, $result['id'], 'frequent', $claim->subject, $scope, $now, $result['ends'], null, self::CONTROL);
        }

        return $result['id'];
    }

    /**
     * Eigenen Notfallzugriff vorzeitig beenden.
     *
     * @throws AssignmentRefused
     */
    public static function end(PlatformClaim $claim, string $grantId): void
    {
        self::assertInstalled();
        $row = Str::isUuid($grantId) ? DB::table(self::TABLE)->where('id', strtolower($grantId))->first() : null;
        if (! $row instanceof stdClass || (string) $row->subject !== $claim->subject || $row->ended_at !== null) {
            SecurityLog::step('access.emergency_end_denied', Str::isUuid($grantId) ? ['type' => self::TARGET, 'id' => strtolower($grantId)] : null, 'denied',
                $row instanceof stdClass ? (string) $row->organization_id : null, PlatformAssignments::by($claim->subject), null, self::actor($claim->subject));
            throw new AssignmentRefused(['Kein laufender Notfallzugriff dieses Kontos.']);
        }
        self::finish($row, self::ENDED, self::actor($claim->subject));
    }

    /**
     * Abgelaufene Zugriffe beenden und Zugriffe gesperrter Plattformkonten entziehen (Zeitplan jede Minute).
     *
     * @return int Anzahl beendeter Zugriffe
     */
    public static function expire(?DateTimeImmutable $now = null): int
    {
        if (! self::installed()) {
            return 0;
        }
        $now = CarbonImmutable::instance($now ?? self::now());
        $at = self::store($now);
        $count = 0;
        foreach (DB::table(self::TABLE)->whereNull('ended_at')->orderBy('id')->get() as $row) {
            $lost = self::lostRole((string) $row->subject);
            if ($lost || (string) $row->ends_at <= $at) {
                $count += self::finish($row, $lost ? self::REVOKED : self::EXPIRED, Actor::system(), $now) ? 1 : 0;
            }
        }

        return $count;
    }

    /**
     * Prüfung einer Nutzung (für {@see AccessCheck::decideEmergency()}): laufender Zugriff dieses Kontos für die
     * Organisation, Recht im Umfang, Startrolle noch wirksam, aktueller Sperrstand, frischer zweiter Faktor, gültige
     * Referenzen der Datensätze. Jede erlaubte Nutzung steht im Sicherheitsprotokoll; ohne Eintrag kein Zugriff.
     *
     * @internal
     */
    public static function decide(PlatformClaim $claim, AccessRequest $request): AccessDecision
    {
        $deny = fn (string $reason): AccessDecision => new AccessDecision(false, $reason, $request->ability, audit: true);
        if (! AccessState::enabled()) {
            return $deny(AccessDecision::STATE_DISABLED);
        }
        if (AccessState::localUnconfirmed()) {
            return $deny(AccessDecision::LOCAL_UNCONFIRMED);
        }
        if (! self::installed() || ! Str::isUuid($request->organizationId)) {
            return $deny(AccessDecision::NO_PATH);
        }
        $organization = strtolower($request->organizationId);
        $now = self::now();
        $row = DB::table(self::TABLE)->where('organization_id', $organization)->where('subject', $claim->subject)
            ->whereNull('ended_at')->where('ends_at', '>', self::store($now))->first();
        if (! $row instanceof stdClass || ! in_array($request->ability, self::abilitiesOf($row), true)) {
            return $deny(AccessDecision::NO_PATH);
        }
        $permission = self::permission($claim);
        if ($permission === 'role') {
            if (self::lostRole($claim->subject)) {
                self::finish($row, self::REVOKED, Actor::system());   // bekannte Sperre oder Entzug der Startrolle beendet den Zugriff (Q3)
            }

            return $deny(AccessDecision::NO_PATH);   // sonst nur verweigert, z. B. bei einem veralteten Token
        }
        if ($permission !== null) {
            return $deny($permission === 'stale' ? AccessDecision::STALE : AccessDecision::STEP_UP);
        }
        if (self::scope($organization, [$request->ability]) === null) {
            return $deny(AccessDecision::NO_PATH);   // Manifest geändert: kein besonderer Schutz mehr oder Export
        }
        $records = AccessCheck::recordRefs($request->records);
        if ($records === []) {
            return $deny(AccessDecision::RECORDS_MISSING);
        }
        try {
            SecurityLog::step('access.emergency_used', ['type' => self::TARGET, 'id' => (string) $row->id], 'ok', $organization,
                ['ability' => $request->ability, 'records' => $records, ...PlatformAssignments::by($claim->subject)], null, self::actor($claim->subject));
        } catch (Throwable) {
            return $deny(AccessDecision::AUDIT_UNAVAILABLE);   // Q2, E68
        }

        return new AccessDecision(true, AccessDecision::ALLOWED, $request->ability,
            [['assignment' => (string) $row->id, 'role' => 'emergency', 'source_role' => '', 'inherited' => false, 'delegated' => false, 'scopes' => []]], [], true);
    }

    /**
     * Sichtung eines beendeten Notfallzugriffs (E42): einmalig, Ergebnis aus {@see RESULTS}, nie durch das
     * auslösende Konto. Im lokalen Betrieb prüft der Core `access.emergency.review` für die ganze Organisation; mit
     * Ident prüft das Modul das Recht und übergibt `$authorized = true`.
     *
     * @throws AssignmentRefused
     */
    public static function review(string $organizationId, string $grantId, string $by, string $result, bool $authorized = false): void
    {
        self::assertInstalled();
        [$organization, $actor] = self::reviewer($organizationId, $by, $authorized, 'access.emergency_reviewed', $grantId);
        if (! in_array($result, self::RESULTS, true)) {
            throw new AssignmentRefused(['Bitte ein Ergebnis aus der Liste wählen (angemessen, nicht angemessen, unklar).']);
        }
        $now = self::now();
        $row = DB::transaction(function () use ($organization, $grantId, $by, $result, $now, $actor): stdClass {
            $row = Str::isUuid($grantId) ? DB::table(self::TABLE)->where('id', strtolower($grantId))->where('organization_id', $organization)->lockForUpdate()->first() : null;
            $problem = match (true) {
                ! $row instanceof stdClass => 'Diesen Notfallzugriff gibt es in dieser Organisation nicht.',
                $row->ended_at === null => 'Gesichtet wird erst nach dem Ende des Notfallzugriffs.',
                $row->reviewed_at !== null => 'Dieser Notfallzugriff ist schon gesichtet; das Ergebnis bleibt (Q10).',
                (string) $row->subject === $by => 'Wer den Notfallzugriff ausgelöst hat, sichtet ihn nicht selbst (Q1).',
                default => null,
            };
            if ($problem !== null) {
                throw new AssignmentRefused([$problem]);
            }
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'reviewed_at' => self::store($now), 'reviewed_by_id' => $by, 'review_result' => $result,
                'updated_at' => self::store($now), 'updated_by_id' => $by,
            ]);
            $late = CarbonImmutable::now(self::TIMEZONE)->toDateString() > substr((string) $row->review_due_on, 0, 10);
            SecurityLog::step('access.emergency_reviewed', ['type' => self::TARGET, 'id' => (string) $row->id], 'ok', $organization,
                ['result' => $result, 'late' => $late, ...PlatformAssignments::by($by)], null, $actor);

            return $row;
        });
        if ($result !== self::APPROPRIATE) {
            // nicht angemessen oder unklar: ans Präsidium, mit Hinweis auf einen Halt (Q10, E76)
            self::notify($organization, (string) $row->id, 'review_concern', (string) $row->subject, self::abilitiesOf($row), self::read((string) $row->started_at),
                self::read((string) $row->ends_at), self::read((string) $row->ended_at), [self::PRESIDENT], $result);
        }
    }

    /**
     * Notfallzugriffe der Organisation für die Sichtung: laufende, offene und überfällige, dazu die gesichteten der
     * letzten 90 Tage. Mit Auftragsreferenz (Q4). Die Abfrage steht im Sicherheitsprotokoll.
     *
     * @return list<array{id: string, subject: string, abilities: list<string>, cause: string, reference: string, started_at: DateTimeImmutable, ends_at: DateTimeImmutable, ended_at: DateTimeImmutable|null, end_kind: string|null, review_due_on: string|null, overdue: bool, review_result: string|null}>
     *
     * @throws AssignmentRefused
     */
    public static function overview(string $organizationId, string $by, bool $authorized = false): array
    {
        self::assertInstalled();
        [$organization, $actor] = self::reviewer($organizationId, $by, $authorized, 'access.emergency_viewed', null);
        $today = CarbonImmutable::now(self::TIMEZONE)->toDateString();
        $recent = self::store(self::now()->subDays(90));
        $out = [];
        foreach (DB::table(self::TABLE)->where('organization_id', $organization)
            ->where(fn ($q) => $q->whereNull('reviewed_at')->orWhere('reviewed_at', '>', $recent))->orderByDesc('started_at')->get() as $row) {
            $due = $row->review_due_on === null ? null : substr((string) $row->review_due_on, 0, 10);
            $out[] = [
                'id' => (string) $row->id, 'subject' => (string) $row->subject, 'abilities' => self::abilitiesOf($row), 'cause' => (string) $row->cause,
                'reference' => (string) $row->reference, 'started_at' => self::read((string) $row->started_at), 'ends_at' => self::read((string) $row->ends_at),
                'ended_at' => $row->ended_at === null ? null : self::read((string) $row->ended_at), 'end_kind' => $row->end_kind === null ? null : (string) $row->end_kind,
                'review_due_on' => $due, 'overdue' => $row->reviewed_at === null && $due !== null && $today > $due,
                'review_result' => $row->review_result === null ? null : (string) $row->review_result,
            ];
        }
        SecurityLog::step('access.emergency_viewed', null, 'ok', $organization, ['count' => count($out), ...PlatformAssignments::by($by)], null, $actor);

        return $out;
    }

    /**
     * Überfällige Sichtungen einmal ans Präsidium melden (täglicher Lauf, E42).
     *
     * @return int Anzahl Meldungen
     */
    public static function escalate(?DateTimeImmutable $now = null): int
    {
        if (! self::installed()) {
            return 0;
        }
        $at = CarbonImmutable::instance($now ?? self::now());
        $today = $at->setTimezone(self::TIMEZONE)->toDateString();
        $count = 0;
        foreach (DB::table(self::TABLE)->whereNull('reviewed_at')->whereNull('escalated_at')->whereNotNull('review_due_on')
            ->where('review_due_on', '<', $today)->orderBy('id')->get() as $row) {
            $done = DB::transaction(function () use ($row, $at): bool {
                $changed = DB::table(self::TABLE)->where('id', $row->id)->whereNull('escalated_at')->whereNull('reviewed_at')
                    ->update(['escalated_at' => self::store($at), 'updated_at' => self::store($at), 'updated_by_id' => 'system']);
                if ($changed === 1) {
                    SecurityLog::step('access.emergency_review_overdue', ['type' => self::TARGET, 'id' => (string) $row->id], 'ok', (string) $row->organization_id, [], null, Actor::system());
                }

                return $changed === 1;
            });
            if ($done) {
                $count++;
                self::notify((string) $row->organization_id, (string) $row->id, 'review_overdue', (string) $row->subject, self::abilitiesOf($row),
                    self::read((string) $row->started_at), self::read((string) $row->ends_at), self::read((string) $row->ended_at), [self::PRESIDENT]);
            }
        }

        return $count;
    }

    /**
     * Zeilen 5 Jahre nach Ende löschen, wenn gesichtet oder ans Präsidium gemeldet; Organisationen mit laufendem Halt
     * bleiben (Q12). Die Löschung steht als Zählung im Protokoll.
     */
    public static function prune(?DateTimeImmutable $now = null): int
    {
        if (! self::installed()) {
            return 0;
        }
        $before = self::store(CarbonImmutable::instance($now ?? self::now())->subYears(self::RETENTION_YEARS));
        $total = 0;
        $organizations = DB::table(self::TABLE)->whereNotNull('ended_at')->where('ended_at', '<', $before)->distinct()->pluck('organization_id');
        foreach ($organizations as $organization) {
            if (SecurityHolds::open((string) $organization) !== []) {
                continue;
            }
            $count = DB::table(self::TABLE)->where('organization_id', $organization)->whereNotNull('ended_at')->where('ended_at', '<', $before)
                ->where(fn ($q) => $q->whereNotNull('reviewed_at')->orWhereNotNull('escalated_at'))->delete();
            if ($count > 0) {
                SecurityLog::record('access.emergency_pruned', (string) $organization, ['count' => $count], null, Actor::system());
                $total += $count;
            }
        }

        return $total;
    }

    /**
     * Letzter Tag der Sichtung: so viele Arbeitstage (Mo–Fr, ohne Feiertage) nach dem Ende in Europe/Zurich, wie
     * `eduksx.emergency.review_days` nennt (1 bis 5, ab Werk 5).
     */
    public static function reviewDue(DateTimeImmutable $endedAt): string
    {
        $days = config('eduksx.emergency.review_days', self::REVIEW_DAYS);
        $days = is_int($days) && $days >= 1 ? min($days, self::REVIEW_DAYS) : self::REVIEW_DAYS;

        return CarbonImmutable::instance($endedAt)->setTimezone(self::TIMEZONE)->startOfDay()->addWeekdays($days)->toDateString();
    }

    /**
     * Zugriff anlegen und protokollieren, in einer Transaktion; null, wenn schon einer läuft.
     *
     * @param  list<string>  $scope
     * @return array{id: string, ends: CarbonImmutable, starts: int}|null
     */
    private static function insert(PlatformClaim $claim, string $organization, array $scope, string $cause, string $reference, int $minutes, CarbonImmutable $now, Actor $actor): ?array
    {
        /** @var array{id: string, ends: CarbonImmutable, starts: int}|null */
        return DB::transaction(function () use ($claim, $organization, $scope, $cause, $reference, $minutes, $now, $actor): ?array {
            $running = DB::table(self::TABLE)->where('organization_id', $organization)->where('subject', $claim->subject)
                ->whereNull('ended_at')->lockForUpdate()->exists();
            if ($running) {
                return null;
            }
            $id = strtolower((string) Str::uuid7());
            $ends = $now->addMinutes($minutes);
            DB::table(self::TABLE)->insert([
                'id' => $id, 'organization_id' => $organization, 'subject' => $claim->subject, 'abilities' => json_encode($scope, JSON_THROW_ON_ERROR),
                'cause' => $cause, 'reference' => $reference, 'started_at' => self::store($now), 'ends_at' => self::store($ends),
                'created_at' => self::store($now), 'created_by_id' => $claim->subject, 'updated_at' => self::store($now), 'updated_by_id' => $claim->subject,
            ]);
            // ohne Eintrag kein Zugriff: Fehler hier rollt den Start zurück
            SecurityLog::step('access.emergency_started', ['type' => self::TARGET, 'id' => $id], 'ok', $organization,
                ['abilities' => $scope, 'cause' => $cause, 'minutes' => $minutes, ...PlatformAssignments::by($claim->subject)], null, $actor);
            $starts = DB::table(self::TABLE)->where('organization_id', $organization)->where('subject', $claim->subject)
                ->where('started_at', '>', self::store($now->subDay()))->count();

            return ['id' => $id, 'ends' => $ends, 'starts' => $starts];
        });
    }

    /**
     * Abgewiesener Start: im Sicherheitsprotokoll festhalten, dann abweisen.
     *
     * @throws AssignmentRefused
     */
    private static function refuse(PlatformClaim $claim, ?string $organization, string $reason, string $message): never
    {
        SecurityLog::step('access.emergency_start_denied', null, 'denied', $organization, ['reason' => $reason, ...PlatformAssignments::by($claim->subject)], null, self::actor($claim->subject));
        throw new AssignmentRefused([$message]);
    }

    /**
     * Darf dieses Plattformkonto einen Notfallzugriff haben? null = ja; sonst `role`, `stale` oder `step_up`.
     */
    private static function permission(PlatformClaim $claim): ?string
    {
        if (! AccessState::enabled() || AccessState::localUnconfirmed() || $claim->actor !== RoleClaim::PERSON) {
            return 'role';
        }
        $roles = self::startRoles();
        $held = array_filter(AccessState::allowedPlatform($claim), fn (PlatformEntry $entry): bool => in_array($entry->role, $roles, true));
        if ($held === []) {
            return 'role';
        }
        if (! AccessSession::accepts($claim)) {
            return 'role';
        }
        if (AccessState::isStale(AccessState::PLATFORM, AccessState::sourceOf($claim))) {
            return 'stale';
        }

        return $claim->hasFreshSecondFactor(self::now()) ? null : 'step_up';
    }

    /**
     * Ist bekannt, dass das Plattformkonto gesperrt ist oder keine Startrolle mehr hat? Mit Ident: Sperre des Kontos
     * oder aller Startrollen im Sperrstand der Plattform; im lokalen Betrieb zusätzlich keine wirksame Startrolle.
     */
    private static function lostRole(string $subject): bool
    {
        if (! AccessState::enabled()) {
            return false;
        }
        $roles = self::startRoles();
        if (AccessState::isBlocked(AccessState::PLATFORM, AccessState::ACCOUNT, $subject) || $roles === []
            || array_filter($roles, fn (string $role): bool => ! AccessState::isBlocked(AccessState::PLATFORM, AccessState::ROLE, $role)) === []) {
            return true;
        }
        if (! AccessState::local() || ! Schema::hasTable(PlatformAssignments::TABLE)) {
            return false;
        }
        if (AccessState::beside() && IdentAccounts::of($subject)['subjects'] !== []) {
            return false;   // Rollen aus Ident kennt das Modul nicht (MX12); die Sperre oben gilt
        }

        return array_filter(PlatformAssignments::effective($subject), fn (array $entry): bool => in_array($entry['role'], $roles, true)) === [];
    }

    /**
     * Geprüfter Umfang oder null: einzelne, bekannte Rechte im Kontext der Organisation mit `sensitive` oder
     * `elevated`, kein Export.
     *
     * @param  array<array-key, mixed>  $abilities
     * @return list<string>|null
     */
    private static function scope(string $organizationId, array $abilities): ?array
    {
        if ($abilities === [] || ! array_is_list($abilities) || count($abilities) > 20) {
            return null;
        }
        $manifest = self::manifest($organizationId);
        $clean = [];
        foreach ($abilities as $ability) {
            if (! is_string($ability) || AccessManifest::context($manifest, $ability) !== 'organization'
                || ! (AccessManifest::sensitive($manifest, $ability) || AccessManifest::elevated($manifest, $ability))
                || preg_match('/(^|\.)export/', $ability) === 1) {
                return null;
            }
            $clean[] = $ability;
        }

        return array_values(array_unique($clean));
    }

    /**
     * Zugriff beenden (beendet, abgelaufen, entzogen), Frist der Sichtung setzen, protokollieren und melden.
     */
    private static function finish(stdClass $row, string $kind, Actor $actor, ?CarbonImmutable $now = null): bool
    {
        $now ??= self::now();
        $ended = min($now, CarbonImmutable::instance(self::read((string) $row->ends_at)));   // nie nach dem geplanten Ende
        $done = DB::transaction(function () use ($row, $kind, $ended, $now, $actor): bool {
            $changed = DB::table(self::TABLE)->where('id', $row->id)->whereNull('ended_at')->update([
                'ended_at' => self::store($ended), 'end_kind' => $kind, 'review_due_on' => self::reviewDue($ended),
                'updated_at' => self::store($now), 'updated_by_id' => $actor->type === 'system' ? 'system' : (string) $row->subject,
            ]);
            if ($changed === 1) {
                SecurityLog::step('access.emergency_'.$kind, ['type' => self::TARGET, 'id' => (string) $row->id], 'ok', (string) $row->organization_id,
                    ['minutes' => intdiv(max(0, $ended->getTimestamp() - self::read((string) $row->started_at)->getTimestamp()) + 59, 60)], null, $actor);
            }

            return $changed === 1;
        });
        if ($done) {
            self::notify((string) $row->organization_id, (string) $row->id, $kind, (string) $row->subject, self::abilitiesOf($row),
                self::read((string) $row->started_at), self::read((string) $row->ends_at), $ended);
        }

        return $done;
    }

    /**
     * Meldung auslösen; Empfänger nach Rolle, im lokalen Betrieb mit den nicht besetzten Rollen (Q9).
     *
     * @param  list<string>  $abilities
     * @param  list<string>  $recipients
     */
    private static function notify(string $organizationId, string $grantId, string $kind, string $subject, array $abilities, DateTimeImmutable $startedAt,
        DateTimeImmutable $endsAt, ?DateTimeImmutable $endedAt, array $recipients = self::RECIPIENTS, ?string $result = null): void
    {
        $unstaffed = [];
        if (AccessState::enabled() && AccessState::local() && Schema::hasTable('access_assignments')
            && (! AccessState::connected() || IdentTransitions::ledSince($organizationId) === null)) {   // wen Ident besetzt, kennt das Modul nicht
            foreach (array_unique([...$recipients, ...self::CONTROL, self::PRESIDENT]) as $role) {
                if (Assignments::holders($organizationId, [$role]) === []) {
                    $unstaffed[] = $role;
                }
            }
            if (array_diff(self::CONTROL, $unstaffed) === [] && ! in_array(self::PRESIDENT, $recipients, true)) {
                $recipients[] = self::PRESIDENT;   // weder ISV noch Datenschutz besetzt: sofort ans Präsidium (Q9)
            }
            $unstaffed = array_values(array_intersect($unstaffed, $recipients));
        }
        try {
            EmergencyGrantChanged::dispatch($organizationId, $grantId, $kind, $subject, $abilities, $startedAt, $endsAt, $endedAt, $recipients, $unstaffed, $result);
        } catch (Throwable) {
            // Zustellung gehört dem Modul; ein Fehler dort hält Ablauf und Meldung der übrigen Zugriffe nicht auf
            SecurityLog::step('access.emergency_notice_failed', ['type' => self::TARGET, 'id' => $grantId], 'failed', $organizationId, ['kind' => $kind], null, Actor::system());
        }
    }

    /**
     * Organisation und Akteur für Sichtung und Übersicht; ein abgewiesener Versuch steht im Protokoll.
     *
     * @return array{0: string, 1: Actor}
     *
     * @throws AssignmentRefused
     */
    private static function reviewer(string $organizationId, string $by, bool $authorized, string $action, ?string $grantId): array
    {
        if (! Str::isUuid($organizationId) || $by === '' || $by === 'system' || strlen($by) > 255 || preg_match('/[@\s]/', $by) === 1) {
            throw new AssignmentRefused(['Organisation oder handelndes Konto fehlt.']);
        }
        $organization = strtolower($organizationId);
        $actor = self::actor($by);
        if ($authorized && AccessState::local() && AccessSession::actingSource() !== AccessState::IDENT) {
            throw new LogicException('Notfallzugriff: Im lokalen Betrieb prüft der Core das Recht selbst; $authorized nur mit Ident.');
        }
        $allowed = $authorized || (AccessState::enabled() && AccessState::local() && AccessAdmin::allows($organization, $by, AccessAdministration::EMERGENCY_REVIEW));
        if (! $allowed) {
            $target = $grantId !== null && Str::isUuid($grantId) ? ['type' => self::TARGET, 'id' => strtolower($grantId)] : null;
            SecurityLog::step($action, $target, 'denied', $organization, PlatformAssignments::by($by), null, $actor);
            throw new AssignmentRefused(['Für die Sichtung fehlt das Recht access.emergency.review für die ganze Organisation (E42, E47).']);
        }

        return [$organization, $actor];
    }

    /** @return list<string> */
    private static function abilitiesOf(stdClass $row): array
    {
        $list = json_decode((string) $row->abilities, true);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /**
     * Manifest des Moduls; mit Organisation der für sie freigegebene Stand (R29).
     *
     * @return array<array-key, mixed>
     */
    private static function manifest(string $organizationId): array
    {
        if (RoleMappings::enabled()) {
            return ManifestReleases::effective($organizationId);
        }
        $manifest = config('eduksx.access');

        return is_array($manifest) ? $manifest : [];
    }

    private static function actor(string $subject): Actor
    {
        return new Actor('user', Str::isUuid($subject) ? strtolower($subject) : null);
    }

    private static function assertInstalled(): void
    {
        if (! self::installed()) {
            throw new LogicException('Notfallzugriff: Sicherheitsprotokoll oder Tabelle fehlen (php artisan vendor:publish --tag=eduksx-access-assignment-migrations).');
        }
        if (Module::key() === '') {
            throw new LogicException('Notfallzugriff: `eduksx.module` fehlt.');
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
