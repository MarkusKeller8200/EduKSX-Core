<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Security\AuditPurpose;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityLogReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;

/**
 * Sicherheitsprotokoll der Plattform lesen (Architektur KONZEPT-ROLLEN §8d, RO16, PP1–PP12; #343): feste Rechte und
 * Rolle des Core, Zweck und Geschäftsnummer je Abfrage, Funktionstrennung mit Karenz, Auskunft zu zweit ohne dritte
 * Person, Meldung jedes Exports und jeder Auskunft.
 *
 * - Rechte (PP1): {@see READ} (Liste), {@see DISCLOSE} (Auskunft zu einem Konto), {@see EXPORT}. Sie stehen nicht im
 *   Manifest des Moduls; der Core prüft sie selbst ({@see AccessCheck::decidePlatformAudit()}): nur Personen, frischer
 *   zweiter Faktor, nicht vererbt, nicht delegiert, immer im Protokoll.
 * - Rolle (PP4): {@see ROLE} «Informationssicherheit der Plattform» trägt genau diese drei Rechte. Sie ist in jedem Modul
 *   mit Plattformkontext eine Plattformrolle und wird immer mit Antrag und zweiter Person vergeben (E41).
 * - Funktionstrennung (PP5): Wer die Betriebsrolle hat oder in den letzten {@see KARENZ_MONTHS} Monaten hatte, erhält
 *   die Rolle nicht und liest nicht, und umgekehrt. Geprüft je Konto (Grenze: zwei Konten derselben Person, O-Punkt
 *   der Folgenabschätzung).
 * - Bis zur Klärung (PP12) ist alles ab Werk aus: `eduksx.access_platform.audit_enabled`.
 *
 *     $seite = AuditLog::platformEntries($claim, PlatformAudit::INCIDENT, 'ISV-2026-0042', ['action' => 'auth.']);
 *
 * @experimental
 */
final class PlatformAudit
{
    /** Liste der Einträge ohne Organisation. */
    public const READ = 'access.platform_audit.read';

    /** Auskunft zu einem Konto aus den Einträgen ohne Organisation. */
    public const DISCLOSE = 'access.platform_audit.disclose';

    /** Export der Einträge ohne Organisation. */
    public const EXPORT = 'access.platform_audit.export';

    public const RIGHTS = [self::READ, self::DISCLOSE, self::EXPORT];

    /** Plattformrolle «Informationssicherheit der Plattform» (PP4). */
    public const ROLE = 'platform_information_security';

    public const ROLE_LABEL = 'Informationssicherheit der Plattform';

    /** Zweck: Vorfälle und Missbrauch erkennen und aufklären (PP2). */
    public const INCIDENT = AuditPurpose::INCIDENT;

    /** Zweck: Auskunft an eine betroffene Person (PP2). */
    public const SUBJECT_ACCESS = AuditPurpose::SUBJECT_ACCESS;

    /** Zweck: Nachweis gegenüber der Aufsicht (PP2). */
    public const SUPERVISION = AuditPurpose::SUPERVISION;

    /** Zulässige Zweckkategorien mit Bezeichnung; Leistungs- und Verhaltenskontrolle ist nie ein Zweck (PP2). */
    public const PURPOSES = [
        self::INCIDENT => 'Vorfall oder Missbrauch erkennen und aufklären',
        self::SUBJECT_ACCESS => 'Auskunft an eine betroffene Person',
        self::SUPERVISION => 'Nachweis gegenüber der Aufsicht',
    ];

    public const CASE_HINT = 'Bitte die Geschäftsnummer des Vorgangs angeben, nie Namen (z. B. ISV-2026-0042: Buchstaben, Ziffern, Punkt, Schrägstrich, Bindestrich, ohne Leerzeichen, mit mindestens einer Ziffer; höchstens 50 Zeichen).';

    /** Karenz nach dem Ende der Betriebsrolle bzw. der Rolle {@see ROLE} (PP5; Dauer ZU PRÜFEN, #22 Frage 21). */
    public const KARENZ_MONTHS = 12;

    /** So viele Tage darf das Modul eine Exportdatei höchstens vorhalten (PP11, #683; wie jeder Datenexport, API-Standard C9). */
    public const EXPORT_DAYS = 7;

    /** Vorgänge der Auskunft zu zweit (PP6): Konto und Geschäftsnummer bis zur Bestätigung, höchstens 24 Stunden. */
    public const REQUESTS = 'access_platform_audit_requests';

    public const REQUEST_HOURS = 24;

    public const DISABLED = 'Das Protokoll der Plattform wird erst gelesen, wenn Aufgabe und Grundlage geklärt sind (PP12): eduksx.access_platform.audit_enabled.';

    /** Liest der Core das Protokoll der Plattform überhaupt (PP12)? Ab Werk nein. */
    public static function enabled(): bool
    {
        return config('eduksx.access_platform.audit_enabled', false) === true;
    }

    /** Kennt das Modul den Plattformkontext (Modus platform oder hybrid)? Nur dann gibt es Rolle und Rechte (R45). */
    public static function available(): bool
    {
        return in_array(config('eduksx.access.mode'), ['platform', 'hybrid'], true);
    }

    /**
     * Name der Rolle und der Rechte gehören dem Core (PP1): Definiert das Manifest sie selbst, ist es ungültig.
     *
     * @param  array<array-key, mixed>  $manifest
     * @return list<string>
     */
    public static function reservedProblems(array $manifest): array
    {
        $problems = [];
        if (array_key_exists(self::ROLE, (array) ($manifest['roles'] ?? []))) {
            $problems[] = 'access.roles: «'.self::ROLE.'» ist die Plattformrolle des Core für das Protokoll der Plattform (RO16, PP4); das Modul definiert sie nicht selbst.';
        }
        foreach ((array) ($manifest['roles'] ?? []) as $role => $abilities) {
            if (is_array($abilities) && array_intersect(self::RIGHTS, $abilities) !== []) {
                $problems[] = "access.roles «{$role}»: Die Rechte access.platform_audit.* vergibt nur der Core über «".self::ROLE.'» (PP1).';
            }
        }

        return $problems;
    }

    /**
     * Zweckkategorie und Geschäftsnummer prüfen (PP2); leer, wenn beides gilt.
     *
     * @return list<string>
     */
    public static function purposeProblems(string $purpose, string $case): array
    {
        $problems = [];
        if (! array_key_exists($purpose, self::PURPOSES)) {
            $problems[] = 'Jede Abfrage nennt eine Zweckkategorie: '.implode(', ', array_keys(self::PURPOSES)).' (PP2).';
        }
        if (preg_match(PlatformAssignments::REFERENCE_PATTERN, $case) !== 1) {
            $problems[] = self::CASE_HINT;
        }

        return $problems;
    }

    /**
     * Funktionstrennung bei der Vergabe (PP5): Wer die Betriebsrolle wirksam, beantragt oder bis vor
     * {@see KARENZ_MONTHS} Monaten hatte, erhält {@see ROLE} nicht, und umgekehrt. Null, wenn nichts entgegensteht.
     */
    public static function separationProblem(string $subject, string $role): ?string
    {
        $operator = PlatformAssignments::operatorRole();
        $other = match ($role) {
            self::ROLE => $operator,
            $operator => self::ROLE,
            default => null,
        };
        if ($other === null || ! self::heldWithin($subject, $other)) {
            return null;
        }

        return $role === self::ROLE
            ? 'Wer die Betriebsrolle hat oder in den letzten '.self::KARENZ_MONTHS.' Monaten hatte, erhält die Rolle «'.self::ROLE_LABEL.'» nicht (PP5).'
            : 'Wer die Rolle «'.self::ROLE_LABEL.'» hat oder in den letzten '.self::KARENZ_MONTHS.' Monaten hatte, erhält die Betriebsrolle nicht (PP5).';
    }

    /** Hat das Konto die Betriebsrolle jetzt oder bis vor {@see KARENZ_MONTHS} Monaten (Karenz beim Zugriff, PP5)? */
    public static function operatedRecently(string $subject): bool
    {
        $operator = PlatformAssignments::operatorRole();

        return $operator !== null && self::heldWithin($subject, $operator);
    }

    /** Hat das Konto {@see ROLE} lokal jetzt oder bis vor {@see KARENZ_MONTHS} Monaten? Dann wirkt eine Betriebsrolle aus Ident nicht (PP5, PE8). */
    public static function auditedRecently(string $subject): bool
    {
        return self::heldWithin($subject, self::ROLE);
    }

    /** Wie viele Personen haben {@see ROLE} jetzt wirksam? Ohne: nur Auskunft zu zweit (PP6). */
    public static function holders(): int
    {
        if (! Schema::hasTable(PlatformAssignments::TABLE)) {
            return 0;
        }
        $now = self::store(self::now());

        return DB::table(PlatformAssignments::TABLE)->whereNull('dormant_at')->where('role', self::ROLE)->where('actor', Assignment::PERSON)
            ->where('state', PlatformAssignments::ACTIVE)->where('valid_from', '<=', $now)->where('valid_until', '>', $now)->count();
    }

    /**
     * Auskunft zu zweit ohne dritte Person (PP6), erster Schritt: Eine Person des Plattformbetriebs stellt den Vorgang
     * an. Nur wenn niemand die Rolle {@see ROLE} hat; Zweck immer «Auskunft an eine betroffene Person».
     *
     * @return string ID des Vorgangs; die zweite Person bestätigt ihn mit {@see confirmDisclosure()}
     *
     * @throws AssignmentRefused
     */
    public static function requestDisclosure(PlatformClaim $claim, string $account, string $case): string
    {
        self::assertReady();
        self::prune();
        $account = trim($account);   // nicht klein geschrieben: Kennungen aus Ident gelten zeichengenau (#434)
        $target = self::accountTarget($account);
        [$actor, $by] = self::authorizeOperator($claim, 'access.audit.disclosure_requested', $target, $case);

        $id = (string) Str::uuid7();
        $now = self::now();
        DB::table(self::REQUESTS)->insert([
            'id' => $id, 'account' => $account, 'case_number' => $case, 'requested_by' => $by,
            'created_at' => self::store($now), 'expires_at' => self::store($now->addHours(self::REQUEST_HOURS)),
        ]);
        SecurityLog::step('access.audit.disclosure_requested', $target, 'ok', null,
            [...PlatformAssignments::by($by), 'platform' => true, 'request_id' => $id, 'purpose' => self::SUBJECT_ACCESS, 'case' => $case], null, $actor);

        return $id;
    }

    /**
     * Zweiter Schritt (PP6): Eine zweite Person des Plattformbetriebs bestätigt, erst dann liefert der Core die Auskunft.
     * Der Vorgang wird danach gelöscht; das Konto bleibt nur im Eintrag der Auskunft (wie bei {@see AuditLog::platformSubject()}).
     *
     * @return array{entries: list<array{occurred_at: string, action: string, role: string, result: string|null, repeated?: int, window_from?: string, last_at?: string}>, complete: bool, scope: 'platform', unlinked: bool, ambiguous: bool, platform_roles: list<array{role: string, state: string, valid_from: string, valid_until: string, reference: string|null, requested_at: string, decided_at: string|null, reviewed_at: string|null, ended_at: string|null, dormant_at: string|null}>, proposals: list<array{role: string, previous_role: string|null, state: string, reference: string, created_at: string, expires_at: string, decided_at: string|null}>}
     *
     * @throws AssignmentRefused
     */
    public static function confirmDisclosure(PlatformClaim $claim, string $id): array
    {
        self::assertReady();
        self::prune();
        $row = Str::isUuid($id) ? DB::table(self::REQUESTS)->where('id', strtolower($id))->first() : null;
        if ($row === null) {
            throw new AssignmentRefused(['Der Vorgang ist abgelaufen oder erledigt. Bitte neu stellen.']);
        }
        $account = (string) $row->account;
        $case = (string) $row->case_number;
        $target = self::accountTarget($account);
        [$actor, $by] = self::authorizeOperator($claim, 'access.audit.disclosed', $target, $case, (string) $row->requested_by);

        /** @var array{entries: list<array{occurred_at: string, action: string, role: string, result: string|null, repeated?: int, window_from?: string, last_at?: string}>, complete: bool, scope: 'platform', unlinked: bool, ambiguous: bool, platform_roles: list<array{role: string, state: string, valid_from: string, valid_until: string, reference: string|null, requested_at: string, decided_at: string|null, reviewed_at: string|null, ended_at: string|null, dormant_at: string|null}>, proposals: list<array{role: string, previous_role: string|null, state: string, reference: string, created_at: string, expires_at: string, decided_at: string|null}>} $result */
        $result = DB::transaction(function () use ($row, $account): array {
            if (DB::table(self::REQUESTS)->where('id', $row->id)->delete() !== 1) {
                throw new AssignmentRefused(['Der Vorgang ist bereits erledigt.']);
            }

            $who = IdentAccounts::of($account);

            return [...SecurityLogReader::platformSubject($who['account'], $who['subjects']), 'unlinked' => $who['linked'] === false, 'ambiguous' => $who['ambiguous'],
                'platform_roles' => AccountDisclosure::platformRoles($who['account'], $who['subjects']), 'proposals' => AccountDisclosure::proposals(null, $who['account'], $who['subjects'])];
        });
        SecurityLog::step('access.audit.disclosed', $target, 'ok', null,
            [...PlatformAssignments::by($by), 'platform' => true, 'operators' => true, 'request_id' => (string) $row->id,
                'purpose' => self::SUBJECT_ACCESS, 'case' => $case, 'entries' => count($result['entries']), 'platform_roles' => count($result['platform_roles']), 'proposals' => count($result['proposals']), 'complete' => $result['complete'], ...($result['unlinked'] ? ['unlinked' => true] : []), ...($result['ambiguous'] ? ['ambiguous' => true] : [])], null, $actor);
        self::report('disclosure', self::SUBJECT_ACCESS, count($result['entries']));

        return $result;
    }

    /**
     * Vorgang ablehnen oder zurückziehen (PP6): eine Person des Plattformbetriebs; der Vorgang wird gelöscht.
     *
     * @throws AssignmentRefused
     */
    public static function rejectDisclosure(PlatformClaim $claim, string $id): void
    {
        self::assertReady();
        $row = Str::isUuid($id) ? DB::table(self::REQUESTS)->where('id', strtolower($id))->first() : null;
        if ($row === null) {
            throw new AssignmentRefused(['Der Vorgang ist abgelaufen oder erledigt.']);
        }
        $target = self::accountTarget((string) $row->account);
        [$actor, $by] = self::authorizeOperator($claim, 'access.audit.disclosure_rejected', $target, (string) $row->case_number, null, false);
        DB::table(self::REQUESTS)->where('id', $row->id)->delete();
        SecurityLog::step('access.audit.disclosure_rejected', $target, 'ok', null,
            [...PlatformAssignments::by($by), 'platform' => true, 'request_id' => (string) $row->id], null, $actor);
    }

    /**
     * Abgelaufene Vorgänge löschen (Auflage G3): nicht markieren, sondern entfernen; danach steht das Konto nur noch im
     * Eintrag des Antrags.
     *
     * @return int Anzahl gelöschter Vorgänge
     */
    public static function prune(): int
    {
        if (! Schema::hasTable(self::REQUESTS)) {
            return 0;
        }

        return DB::table(self::REQUESTS)->where('expires_at', '<=', self::store(self::now()))->delete();
    }

    /** Offene Vorgänge (ohne Konten), für die Übersicht des Betriebs. */
    public static function openRequests(): int
    {
        return Schema::hasTable(self::REQUESTS) ? DB::table(self::REQUESTS)->where('expires_at', '>', self::store(self::now()))->count() : 0;
    }

    /**
     * Meldung an den Plattformbetrieb und die auftraggebende Stelle (PP7): nur Art, Zweckkategorie und Anzahl. Das Modul
     * stellt das Ereignis zu; ohne Empfänger meldet die Systemprüfung einen Fehler (Auflage G5).
     *
     * @internal
     */
    public static function report(string $kind, string $purpose, int $entries): void
    {
        event(new PlatformAuditReported($kind, $purpose, $entries));
    }

    /** Hört jemand auf die Meldung (Auflage G5)? */
    public static function reported(): bool
    {
        return Event::hasListeners(PlatformAuditReported::class);
    }

    /**
     * Zugriffe auf das Protokoll der Plattform im Zeitraum, nur Anzahl je Art und Zweck (PP7: halbjährliche Überprüfung
     * der Rolle sichtet die Zugriffe). Ohne Konten, Personen und Geschäftsnummern.
     *
     * @return array<string, array<string, int>> Art (`viewed`, `disclosed`, `exported`) → Zweck → Anzahl
     */
    public static function accesses(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if (! SecurityLog::installed()) {
            return [];
        }
        $out = [];
        $rows = DB::table(SecurityLog::table())->whereNull('organization_id')->where('result', 'ok')
            ->whereIn('action', ['access.audit.viewed', 'access.audit.disclosed', 'access.audit.exported'])
            ->where('occurred_at', '>=', self::store($from))->where('occurred_at', '<', self::store($to))->get(['action', 'details']);
        foreach ($rows as $row) {
            $details = json_decode((string) $row->details, true);
            if (! is_array($details) || ($details['platform'] ?? null) !== true) {
                continue;
            }
            $purpose = is_string($details['purpose'] ?? null) && array_key_exists($details['purpose'], self::PURPOSES) ? $details['purpose'] : 'ohne';
            $kind = substr((string) $row->action, strlen('access.audit.'));
            $out[$kind][$purpose] = ($out[$kind][$purpose] ?? 0) + 1;
        }

        return $out;
    }

    /**
     * Hinweise für die Systemprüfung: [Stufe, Text]. Leer ohne Plattformkontext.
     *
     * @return list<array{0: string, 1: string, 2?: string}>
     */
    public static function health(): array
    {
        if (! self::available()) {
            return [];
        }
        $out = [];
        foreach (self::reservedProblems((array) config('eduksx.access', [])) as $problem) {
            $out[] = ['error', $problem, 'Das Berechtigungsmanifest nutzt eine Rolle oder ein Recht, das dem Core vorbehalten ist (eduksx.access).'];
        }
        if ((int) config('eduksx.access_assignments.retention_years', 5) < 1) {
            $out[] = ['error', 'Die Karenz von '.self::KARENZ_MONTHS.' Monaten braucht beendete Plattformrollen mindestens ein Jahr (eduksx.access_assignments.retention_years, PP5).'];
        }
        if (! self::enabled()) {
            return $out;
        }
        $out[] = ['warning', 'Protokoll der Plattform eingeschaltet: nur nach Klärung von Aufgabe und Grundlage und nachgeführter Folgenabschätzung (PP12).'];
        if (! self::reported()) {
            $out[] = ['error', 'Export und Auskunft werden nicht gemeldet: Das Modul braucht einen Empfänger für PlatformAuditReported (PP7).'];
        }

        return $out;
    }

    /**
     * Person des Plattformbetriebs prüfen (PP6): wirksame Betriebsrolle im Claim, frischer zweiter Faktor, Schalter,
     * Geschäftsnummer, niemand mit der Rolle {@see ROLE}, beim Bestätigen nie die antragstellende Person.
     *
     * @param  array{type: string, id: string}  $target
     * @return array{0: Actor, 1: string}
     */
    private static function authorizeOperator(PlatformClaim $claim, string $action, array $target, string $case, ?string $requestedBy = null, bool $needsFactor = true): array
    {
        $by = $claim->subject;
        $actor = new Actor('user', Str::isUuid($by) ? $by : null);
        $operator = PlatformAssignments::operatorRole();
        $isOperator = $operator !== null && $claim->actor === Assignment::PERSON
            && array_filter(AccessState::allowedPlatform($claim), fn (PlatformEntry $entry): bool => $entry->role === $operator) !== [];
        $problem = match (true) {
            ! self::enabled() => self::DISABLED,
            $by === '' || strlen($by) > 255 || preg_match('/[@\s]/', $by) === 1 => 'Das handelnde Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».',
            ! $isOperator => 'Die Auskunft zu zweit stellt nur der Plattformbetrieb zusammen (PP6).',
            $needsFactor && ! $claim->hasFreshSecondFactor(self::now()) => 'Die Auskunft verlangt eine frische Bestätigung mit dem zweiten Faktor.',
            self::purposeProblems(self::SUBJECT_ACCESS, $case) !== [] => self::CASE_HINT,
            self::holders() > 0 => 'Die Rolle «'.self::ROLE_LABEL.'» ist besetzt: Die Auskunft gibt diese Person (PP6).',
            $requestedBy !== null && $requestedBy === $by => 'Bestätigen muss eine zweite Person des Plattformbetriebs, nicht die antragstellende (PP6).',
            default => null,
        };
        if ($problem !== null) {
            SecurityLog::step($action, $target, 'denied', null, [...PlatformAssignments::by($by), 'platform' => true, 'operators' => true], null, $actor);
            throw new AssignmentRefused([$problem]);
        }

        return [$actor, $by];
    }

    /** @return array{type: string, id: string} */
    private static function accountTarget(string $account): array
    {
        if ($account === '' || strlen($account) > 255 || preg_match('/[@\s]/', $account) === 1) {
            throw new AssignmentRefused(['Das Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».']);
        }

        return ['type' => 'account', 'id' => strtolower($account)];
    }

    private static function heldWithin(string $subject, string $role): bool
    {
        if ($subject === '' || ! Schema::hasTable(PlatformAssignments::TABLE)) {
            return false;
        }
        $now = self::now();
        $cutoff = self::store($now->subMonths(self::KARENZ_MONTHS));
        $start = self::store($now);

        // auch unter der Kennung aus Ident: Die frühere lokale Rolle zählt weiter. Ruht sie, beginnt die Karenz mit dem Ruhen (PE8)
        return DB::table(PlatformAssignments::TABLE)->whereIn('subject', LocalStanding::references($subject))->where('role', $role)
            ->where(fn ($q) => $q->whereNull(PlatformAssignments::TABLE.'.dormant_at')->orWhere('dormant_at', '>', $cutoff))
            ->where(fn ($q) => $q->where(fn ($r) => $r->where('state', PlatformAssignments::REVOKED)->where('ended_at', '>', $cutoff))
                // wirksam oder gesperrt: bis 12 Monate nach dem Ende; beantragt: nur solange der Antrag offen ist
                ->orWhere(fn ($r) => $r->whereIn('state', [PlatformAssignments::ACTIVE, PlatformAssignments::SUSPENDED])->where('valid_until', '>', $cutoff)->where('valid_from', '<=', $start))
                ->orWhere(fn ($r) => $r->where('state', PlatformAssignments::REQUESTED)->where('valid_until', '>', $start)))
            ->exists();
    }

    private static function assertReady(): void
    {
        if (! SecurityLog::installed() || ! Schema::hasTable(self::REQUESTS)) {
            throw new LogicException('Protokoll der Plattform: Tabelle '.self::REQUESTS.' oder Sicherheitsprotokoll fehlen (php artisan vendor:publish --tag=eduksx-access-assignment-migrations, dann php artisan migrate).');
        }
    }

    private static function store(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }
}
