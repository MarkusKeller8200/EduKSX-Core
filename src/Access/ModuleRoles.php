<?php

namespace EduKSX\Core\Access;

use DateTimeImmutable;
use DateTimeZone;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Database\KnownTables;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Security\PseudonymousKey;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use LogicException;

/**
 * Rollen im Modul vergeben, entziehen und aussetzen; gespeichert wird in Ident (Architektur KONZEPT-ROLLEN §8m VM1 bis VM22;
 * docs/KONZEPT-ROLLEN.md E121; #509). Für Organisationen, die Ident führt, in einer Sitzung über Ident:
 *
 *     ModuleRoles::using(new SchoolPeople);                              // im Provider des Moduls, {@see ListsModulePeople}
 *     RightsOverview::using(new AccessTexts);                            // Bezeichnungen der Rollen, {@see DescribesRights}
 *
 *     $seite = ModuleRoles::people($request, $suche, $nummer);           // Daten der Seite oder ein Problem
 *     $schritt = ModuleRoles::start($request, $eingabe, '/personen/rollen');   // Adresse bei Ident oder ein Problem
 *     $ausgang = ModuleRoles::outcome($request);                         // nach der Rückkehr
 *
 * Der Core bringt die Seite `eduksx.access.module-roles` mit; ein Modul mit eigener Oberfläche ruft diese Klasse selbst auf.
 *
 * - **Ident entscheidet (VM7).** Ob die Person vergeben darf, welche Rollen und welche Schritte möglich sind, sagt nur die Antwort
 *   von Ident. Das Modul leitet daraus nie ein Recht ab. Jeden Schritt bestätigt die Person auf der Seite von Ident.
 * - **Kein Auszug (VM8).** Gefragt wird nur nach Konten, die das Modul nennt, im Durchlauf der Anfrage. Nichts davon speichern,
 *   puffern, protokollieren oder exportieren. Kennungen aus Ident verlassen den Server nie.
 * - **Protokoll (VM14):** handelndes Konto, Art des Schritts, Ergebnis und die Referenz in Ident; nie die betroffene Person, die
 *   Rolle oder der Grund.
 * - Nie aus einer lokalen Sitzung und nie mit einem Notfallkonto (VM1). Nie an der eigenen Person (VM4).
 * - Für Module, die die Schule beim Konto nicht führen (heute das Glossary), ist die Vergabe im Modul nicht zugelassen (VM8, VM22 e).
 *
 * @experimental
 */
final class ModuleRoles
{
    public const ASSIGN = 'assign';

    public const REVOKE = 'revoke';

    public const SUSPEND = 'suspend';

    public const RESUME = 'resume';

    /** Abschliessende Liste der Gründe einer Aussetzung (VM10); freien Text gibt es nicht. */
    public const REASONS = ['task_paused', 'long_absence', 'responsibility_unclear', 'requested_by_person'];

    /** Ausgänge, die etwas geändert oder beantragt haben. */
    public const DONE = ['assigned', 'requested', 'revoked', 'suspended', 'resumed'];

    /** Schritt oder Abfrage hier nicht möglich; auch, wenn die Person nicht vergeben darf. */
    public const NOT_POSSIBLE = 'not_possible';

    /** Ident nicht erreichbar, ausgeschaltet oder mit unerwarteter Antwort. */
    public const UNAVAILABLE = 'unavailable';

    /** Personen je Abfrage. */
    public const MAX_PEOPLE = 100;

    /** Abfragen je Konto und Minute. */
    public const PER_MINUTE = 30;

    /** Name der Angabe, mit der Ident zurückführt. */
    public const RETURN_PARAMETER = 'ident_step';

    private const SESSION = 'eduksx.access.module_role_steps';

    private const CANCELLED = 'cancelled';

    private const PROBLEMS = [self::NOT_POSSIBLE, 'limit_reached', 'review_pending', 'changed', self::UNAVAILABLE];

    private const LIMITS = ['earliest_end', 'assign_until', 'suspend_alone_until', 'suspend_until'];

    private static ?ListsModulePeople $people = null;

    /** Personen des Moduls; null hebt die Anmeldung auf (Tests). */
    public static function using(?ListsModulePeople $people): void
    {
        self::$people = $people;
    }

    /** Hat das Modul die Vergabe eingerichtet: Schlüssel im Manifest, Personen, Bezeichnungen der Rollen, Verbindung zu Ident und Sicherheitsprotokoll? */
    public static function available(): bool
    {
        return self::$people !== null && RightsOverview::configured() && AccessState::enabled() && AccessState::connected() && IdentAccessClient::configured()
            && array_key_exists(AccessManifest::ASSIGNABLE_ROLES, ReleasedRights::manifest()) && SecurityLog::installed();
    }

    /**
     * Den Einstieg zeigen? Nur in einer Sitzung über Ident und wenn die Schule Rollen freigegeben hat (VM19). Ob die Person
     * vergeben darf, weiss erst Ident: Darum sieht die Seite auch, wer es nicht darf, und erfährt es dort.
     */
    public static function offered(Request $request): bool
    {
        $who = self::available() ? self::who($request) : null;

        return $who !== null && AssignableRoles::released($who['organization']) !== [];
    }

    /**
     * Daten der Seite, in der Form `RoleAssignmentsData` von EduKSX-UI. Entweder `data` oder `problem` ist gesetzt. Tage als
     * `JJJJ-MM-TT` in der Zeitzone der Anwendung, ein Ende ist der letzte Tag. Personen ohne Verknüpfung mit Ident fehlen.
     *
     * @return array{data: array{organization: array{name: string}, people: list<array{id: string, name: string, self: bool, roles: list<array{role: string, name: string, description: string|null, sources: list<array{origin: string, valid_from: string|null, valid_until: string|null}>, state: string, pending: string|null, suspension: array{since: string, until: string}|null, actions: list<string>}>, assignable: list<string>}>, assignable_roles: list<array{role: string, name: string, description: string|null, second_person: bool}>, review_pending: bool, limits: array{earliest_end: string, assign_until: string, suspend_alone_until: string, suspend_until: string}, contact: array{type: string, value: string}|null}|null, problem: string|null, more: bool}
     *
     * @throws ThrottleRequestsException bei zu vielen Abfragen
     */
    public static function people(Request $request, ?string $search = null, int $page = 1): array
    {
        $who = self::available() ? self::who($request) : null;
        if ($who === null || AssignableRoles::released($who['organization']) === []) {
            return self::problem(self::NOT_POSSIBLE);
        }
        self::limit($who['account']);
        $search = $search === null || trim($search) === '' ? null : mb_substr(trim($search), 0, 100);
        $listed = self::source()->people($who['organization'], $search, max(1, $page));
        if (count($listed['people']) > self::MAX_PEOPLE) {
            throw new LogicException('Rollen vergeben: Das Modul nennt mehr als '.self::MAX_PEOPLE.' Personen je Seite.');
        }
        $names = array_column($listed['people'], 'name', 'account');
        $subjects = self::subjects(array_map(strval(...), array_keys($names)));
        // auch ohne Personen fragen: Ob diese Person vergeben darf, sagt nur Ident
        $asked = $subjects === [] ? [$who['subject']] : array_values($subjects);
        try {
            try {
                $answer = IdentAccessClient::moduleRolePeople($who['organization'], $who['subject'], $asked);
            } catch (IdentAccessFailed $e) {
                // Ident antwortet nur kurz nach einer eigenen Lieferung für diese Person (VM22 k): einmal erneuern, einmal nochmals fragen
                if ($e->status !== 403 || ! IdentClaims::refresh($request) || self::who($request) !== $who) {
                    throw $e;
                }
                $answer = IdentAccessClient::moduleRolePeople($who['organization'], $who['subject'], $asked);
            }

            return ['data' => self::data($answer, $who, $names, $subjects), 'problem' => null, 'more' => $listed['more']];
        } catch (IdentAccessFailed $e) {
            return self::problem(self::refusal($e));
        }
    }

    /**
     * Schritt anstossen (VM7). Ändert nichts: Die Antwort nennt die Seite von Ident, auf der die Person bestätigt; dorthin
     * weiterleiten (`form-action` in der Content-Security-Policy für Ident öffnen). Danach führt Ident zu `$returnPath` zurück.
     *
     * @param  array<array-key, mixed>  $step  `action`, `person` (ID des Kontos), `role`; bei `assign` und `suspend` `until` (letzter Tag), bei `suspend` `reason`
     * @param  string  $returnPath  Pfad im Modul, ohne Personendaten: Er steht in Adressen und bis 24 Stunden in Ident
     * @return array{url: string|null, problem: string|null} genau eines ist gesetzt
     */
    public static function start(Request $request, array $step, string $returnPath): array
    {
        if (strlen($returnPath) > 500 || preg_match('#^/(?!/)[A-Za-z0-9/_.~%?=&:,;+-]*$#D', $returnPath) !== 1) {
            throw new LogicException('Rollen vergeben: Die Rückkehr verlangt einen Pfad im Modul.');
        }
        $who = self::available() && $request->hasSession() ? self::who($request) : null;
        $data = $who === null ? null : self::step($step, $who);
        if ($who === null || $data === null) {
            if ($who !== null) {
                self::log('access.module_role.started', $who, null, ['reason' => self::NOT_POSSIBLE], 'denied');
            }

            return ['url' => null, 'problem' => self::NOT_POSSIBLE];
        }
        try {
            $started = IdentAccessClient::startModuleRoleStep($who['organization'], [...$data, 'actor' => $who['subject'], 'return_path' => $returnPath]);
        } catch (IdentAccessFailed $e) {
            $problem = self::refusal($e);
            self::log('access.module_role.started', $who, null, ['step' => $data['action'], 'reason' => $problem], $problem === self::UNAVAILABLE ? 'failed' : 'denied');

            return ['url' => null, 'problem' => $problem];
        }
        self::log('access.module_role.started', $who, $started['id'], ['step' => $data['action']], 'ok');
        $open = (array) $request->session()->get(self::SESSION, []);
        // nur Referenz und Art, damit der Ausgang zu dieser Sitzung gehört
        $request->session()->put(self::SESSION, array_slice([...$open, $started['id'] => $data['action']], -5, null, true));

        return ['url' => $started['url'], 'problem' => null];
    }

    /**
     * Ausgang nach der Rückkehr von Ident: `assigned`, `requested`, `revoked`, `suspended`, `resumed`, `cancelled` oder ein Problem;
     * null, wenn diese Anfrage nicht von einem Schritt dieser Sitzung zurückkommt oder er noch offen ist. Jeder Ausgang erscheint einmal.
     */
    public static function outcome(Request $request): ?string
    {
        $id = $request->query(self::RETURN_PARAMETER);
        $who = is_string($id) && Str::isUuid($id) && self::available() && $request->hasSession() ? self::who($request) : null;
        $open = $who === null ? [] : (array) $request->session()->get(self::SESSION, []);
        $id = is_string($id) ? strtolower($id) : '';
        $action = $open[$id] ?? null;
        if ($who === null || ! is_string($action)) {
            return null;
        }
        try {
            $outcome = IdentAccessClient::moduleRoleOutcome($id);
        } catch (IdentAccessFailed $e) {
            self::report($e);

            return self::UNAVAILABLE;
        }
        if ($outcome === null) {
            return null;
        }
        $outcome = in_array($outcome, [...self::DONE, self::CANCELLED, ...self::PROBLEMS], true) ? $outcome : self::NOT_POSSIBLE;
        unset($open[$id]);
        $request->session()->put(self::SESSION, $open);
        self::log('access.module_role.finished', $who, $id, ['step' => $action, 'outcome' => $outcome],
            match (true) {
                in_array($outcome, self::DONE, true) => 'ok',
                $outcome === self::CANCELLED => null,
                $outcome === self::UNAVAILABLE => 'failed',
                default => 'denied',
            });

        return $outcome;
    }

    /**
     * Handelnde Person mit ihrer Kennung und Organisation aus dem geprüften Token dieser Sitzung; sonst null (VM1).
     *
     * @internal auch für {@see RoleHandover}
     *
     * @return array{account: string, subject: string, organization: string}|null
     */
    public static function who(Request $request): ?array
    {
        $claim = $request->attributes->get(AccessGates::ROLE_CLAIM);
        $account = Federation::currentAccount();
        if (! $claim instanceof RoleClaim || $account === null || $claim->actor !== RoleClaim::PERSON || AccessState::sourceOf($claim) !== AccessState::IDENT
            || AccessSession::source($request) !== AccessState::IDENT || ! AccessSession::accepts($claim)
            || ! in_array($claim->subject, IdentAccounts::of($account)['subjects'], true) || LocalStanding::isEmergencyAccount($account)) {
            return null;
        }

        return ['account' => $account, 'subject' => $claim->subject, 'organization' => $claim->organizationId];
    }

    /**
     * Angaben zum Schritt prüfen und die Kennung der Person ergänzen; null, wenn etwas nicht passt. Ob er möglich ist, prüft Ident.
     *
     * @param  array<array-key, mixed>  $step
     * @param  array{account: string, subject: string, organization: string}  $who
     * @return array{subject: string, role: string, action: string, until?: string, reason?: string}|null
     */
    private static function step(array $step, array $who): ?array
    {
        [$action, $person, $role, $until, $reason] = [$step['action'] ?? null, $step['person'] ?? null, $step['role'] ?? null, $step['until'] ?? null, $step['reason'] ?? null];
        $known = ReleasedRights::manifest()['roles'] ?? [];
        if (! in_array($action, [self::ASSIGN, self::REVOKE, self::SUSPEND, self::RESUME], true) || ! is_string($person) || $person === '' || strlen($person) > 255
            || ! is_string($role) || ! is_array($known) || ! array_key_exists($role, $known)
            || ($action === self::ASSIGN && ! in_array($role, AssignableRoles::released($who['organization']), true))
            || $person === $who['account'] || ! self::source()->includes($who['organization'], $person)) {
            return null;
        }
        $subject = self::subjects([$person])[$person] ?? null;
        if ($subject === null || $subject === $who['subject']) {
            return null;
        }
        $data = ['subject' => $subject, 'role' => $role, 'action' => $action];
        if ($action === self::ASSIGN || $action === self::SUSPEND) {
            if (! self::isDay($until)) {
                return null;
            }
            $data['until'] = $until;
        }
        if ($action === self::SUSPEND) {
            if (! in_array($reason, self::REASONS, true)) {
                return null;
            }
            $data['reason'] = $reason;
        }

        return $data;
    }

    /**
     * Kennungen aus Ident zu Konten des Moduls. Konten ohne oder mit unklarer Verknüpfung fehlen.
     *
     * @internal auch für {@see RoleHandover}
     *
     * @param  list<string>  $accounts
     * @return array<string, string> Konto → Kennung
     */
    public static function subjects(array $accounts): array
    {
        $issuer = IdentAccounts::issuer();
        if ($issuer === null || $accounts === [] || ! KnownTables::has(Federation::TABLE)) {
            return [];
        }
        $stored = [];   // so, wie es in der Verknüpfung steht → wie es das Modul nennt
        foreach ($accounts as $account) {
            $stored[strtolower($account)] ??= $account;
            $stored[$account] = $account;
        }
        $ids = array_map(strval(...), array_keys($stored));
        $unclear = IdentityLinks::ambiguousAmong($issuer, $ids);
        $subjects = [];
        foreach (DB::table(Federation::TABLE)->where('issuer', $issuer)->whereIn('account_id', $ids)->orderBy('linked_at')->get(['account_id', 'subject']) as $row) {
            if (! in_array((string) $row->account_id, $unclear, true)) {
                $subjects[$stored[(string) $row->account_id]] = (string) $row->subject;
            }
        }

        return $subjects;
    }

    /**
     * Antwort von Ident prüfen und in die Form der Seite bringen. Unerwartetes weist die ganze Antwort ab: Eine halbe Liste
     * könnte eine Rolle verschweigen.
     *
     * @param  array<string, mixed>  $answer
     * @param  array{account: string, subject: string, organization: string}  $who
     * @param  array<array-key, string>  $names  Konto → Name, in der Reihenfolge des Moduls
     * @param  array<string, string>  $subjects  Konto → Kennung
     * @return array{organization: array{name: string}, people: list<array{id: string, name: string, self: bool, roles: list<array{role: string, name: string, description: string|null, sources: list<array{origin: string, valid_from: string|null, valid_until: string|null}>, state: string, pending: string|null, suspension: array{since: string, until: string}|null, actions: list<string>}>, assignable: list<string>}>, assignable_roles: list<array{role: string, name: string, description: string|null, second_person: bool}>, review_pending: bool, limits: array{earliest_end: string, assign_until: string, suspend_alone_until: string, suspend_until: string}, contact: array{type: string, value: string}|null}
     *
     * @throws IdentAccessFailed
     */
    private static function data(#[\SensitiveParameter] array $answer, #[\SensitiveParameter] array $who, #[\SensitiveParameter] array $names, #[\SensitiveParameter] array $subjects): array
    {
        self::expect(is_string($answer['organization'] ?? null) && strtolower($answer['organization']) === $who['organization'] && is_bool($answer['review_pending'] ?? null));
        $released = AssignableRoles::released($who['organization']);
        $roles = [];
        foreach (self::list($answer['assignable_roles'] ?? null) as $each) {
            self::expect(is_array($each) && is_string($each['role'] ?? null) && is_bool($each['second_person'] ?? null));
            // nennt Ident eine Rolle, die dieses Modul (noch) nicht kennt oder kennzeichnet, bietet die Seite sie nicht an (VM19)
            if (in_array($each['role'], $released, true)) {
                $roles[$each['role']] = [...['role' => $each['role']], ...RightsOverview::describe($each['role']), 'second_person' => $each['second_person']];
            }
        }
        $found = [];
        foreach (self::list($answer['people'] ?? null) as $each) {
            self::expect(is_array($each) && is_string($each['id'] ?? null) && is_bool($each['self'] ?? null));
            $found[$each['id']] = $each;
        }
        $people = [];
        foreach ($names as $account => $name) {
            $account = (string) $account;
            $subject = $subjects[$account] ?? null;
            if ($subject === null) {
                continue;
            }
            self::expect(isset($found[$subject]));   // Ident antwortet zu jeder gefragten Person, auch zu einer unbekannten
            $self = $found[$subject]['self'] || $subject === $who['subject'] || $account === $who['account'];
            $people[] = self::person($found[$subject], $account, $name, $self, array_keys($roles));
        }
        $limits = $answer['limits'] ?? null;
        self::expect(is_array($limits));
        foreach (self::LIMITS as $limit) {
            self::expect(self::isDay($limits[$limit] ?? null));
        }

        return [
            'organization' => ['name' => RightsOverview::organizationName($who['organization']) ?? (string) __('eduksx::access.module_roles_school')],
            'people' => $people,
            'assignable_roles' => array_values($roles),
            'review_pending' => $answer['review_pending'],
            'limits' => ['earliest_end' => $limits['earliest_end'], 'assign_until' => $limits['assign_until'], 'suspend_alone_until' => $limits['suspend_alone_until'], 'suspend_until' => $limits['suspend_until']],
            'contact' => RightsOverview::assigningContact($who['organization']),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $person
     * @param  list<string>  $offered
     * @return array{id: string, name: string, self: bool, roles: list<array{role: string, name: string, description: string|null, sources: list<array{origin: string, valid_from: string|null, valid_until: string|null}>, state: string, pending: string|null, suspension: array{since: string, until: string}|null, actions: list<string>}>, assignable: list<string>}
     *
     * @throws IdentAccessFailed
     */
    private static function person(#[\SensitiveParameter] array $person, string $account, string $name, bool $self, array $offered): array
    {
        $assignable = array_filter(self::list($person['assignable'] ?? null), is_string(...));
        $roles = [];
        foreach (self::list($person['roles'] ?? null) as $role) {
            self::expect(is_array($role) && is_string($role['role'] ?? null) && in_array($role['state'] ?? null, ['active', 'suspended', 'resting', 'inactive'], true)
                && in_array($role['pending'] ?? null, [null, self::ASSIGN, self::SUSPEND], true));
            $sources = [];
            foreach (self::list($role['sources'] ?? null) as $source) {
                self::expect(is_array($source) && in_array($source['origin'] ?? null, [ClaimEntry::FUNCTION, ClaimEntry::MODULE], true));
                $sources[] = ['origin' => $source['origin'], 'valid_from' => self::day($source['valid_from'] ?? null), 'valid_until' => self::day($source['valid_until'] ?? null, true)];
            }
            $suspension = $role['suspension'] ?? null;
            self::expect($suspension === null || (is_array($suspension) && self::isDay($suspension['since'] ?? null) && self::isDay($suspension['until'] ?? null)));
            $actions = self::list($role['actions'] ?? null);
            if (in_array(self::ASSIGN, $actions, true)) {
                $assignable[] = $role['role'];   // verlängern heisst neu vergeben (VM6)
            }
            $roles[] = [...['role' => $role['role']], ...RightsOverview::describe($role['role']), 'sources' => $sources, 'state' => $role['state'], 'pending' => $role['pending'] ?? null,
                'suspension' => $suspension === null ? null : ['since' => $suspension['since'], 'until' => $suspension['until']],
                'actions' => $self ? [] : array_values(array_intersect([self::REVOKE, self::SUSPEND, self::RESUME], $actions))];
        }

        return ['id' => $account, 'name' => $name, 'self' => $self, 'roles' => $roles, 'assignable' => $self ? [] : array_values(array_intersect($offered, $assignable))];
    }

    /** @return ($value is null ? never : list<mixed>) */
    private static function list(mixed $value): array
    {
        self::expect(is_array($value) && array_is_list($value));

        return $value;
    }

    /**
     * @phpstan-assert true $ok
     *
     * @throws IdentAccessFailed
     */
    private static function expect(bool $ok): void
    {
        if (! $ok) {
            throw new IdentAccessFailed('Ident: Die Antwort zu den Rollen im Modul hat nicht die erwartete Form.');
        }
    }

    /**
     * Zeitpunkt aus der Antwort als Tag in der Zeitzone der Anwendung; ein Ende ist exklusiv und wird zum letzten Tag.
     *
     * @throws IdentAccessFailed
     */
    private static function day(mixed $time, bool $end = false): ?string
    {
        if ($time === null) {
            return null;
        }
        self::expect(is_string($time) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/D', $time) === 1 && strtotime($time) !== false);
        $moment = new DateTimeImmutable($time);

        return ($end ? $moment->modify('-1 second') : $moment)->setTimezone(new DateTimeZone((string) config('app.timezone', 'UTC')))->format('Y-m-d');
    }

    /** @phpstan-assert-if-true string $day */
    private static function isDay(mixed $day): bool
    {
        $date = is_string($day) ? DateTimeImmutable::createFromFormat('!Y-m-d', $day) : false;

        return $date !== false && $date->format('Y-m-d') === $day;
    }

    /** Fester Code für die Person; die Art des Fehlers steht ohne Personenbezug im Betriebsprotokoll. */
    private static function refusal(IdentAccessFailed $e): string
    {
        if (in_array($e->status, [403, 404, 422], true)) {
            return self::NOT_POSSIBLE;
        }
        self::report($e);

        return self::UNAVAILABLE;
    }

    private static function report(IdentAccessFailed $e): void
    {
        Log::warning('eduksx.access.module_roles_failed', ['reason' => $e->getMessage()]);
    }

    /** @return array{data: null, problem: string, more: false} */
    private static function problem(string $problem): array
    {
        return ['data' => null, 'problem' => $problem, 'more' => false];
    }

    private static function source(): ListsModulePeople
    {
        return self::$people ?? throw new LogicException('Rollen vergeben: Das Modul nennt keine Personen (ModuleRoles::using()).');
    }

    /**
     * @param  array{account: string, subject: string, organization: string}  $who
     * @param  array<string, string>  $details  nie die betroffene Person, die Rolle oder der Grund (VM14)
     */
    private static function log(string $action, #[\SensitiveParameter] array $who, ?string $step, array $details, ?string $result): void
    {
        $uuid = Str::isUuid($who['account']);
        $actor = new Actor('user', $uuid ? $who['account'] : null);
        $details = ['source' => AccessState::IDENT, ...$details, ...PlatformAssignments::by($who['account'])];
        $write = fn () => SecurityLog::step($action, $step === null ? null : ['type' => 'ident_step', 'id' => $step], $result, $who['organization'], $details, null, $actor);
        // Versuche ohne Referenz fasst das Protokoll je Zeitfenster zusammen; mit Referenz steht jeder einzeln
        $result === 'denied' && $step === null ? AccessAudit::deniedOnce($action, $who['organization'], ['user', $uuid ? $who['account'] : null], $details, $write) : $write();
    }

    /** @throws ThrottleRequestsException */
    private static function limit(string $account): void
    {
        $key = 'eduksx-module-roles:'.PseudonymousKey::of('eduksx-module-roles', $account);
        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            throw new ThrottleRequestsException(headers: ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);
    }
}
