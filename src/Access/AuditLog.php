<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Module;
use EduKSX\Core\Security\AuditPurpose;
use EduKSX\Core\Security\ClosedAudits;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityLogReader;
use EduKSX\Core\Security\ServiceAuditReader;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Sicherheitsprotokoll der eigenen Organisation ansehen, Auskunft zu einem Konto geben und exportieren
 * (docs/KONZEPT-ROLLEN.md R43, «Sicherheitsprotokoll»; #188, K3, K6; Etappe 2c).
 *
 *     $zweck = new AuditPurpose(AuditPurpose::INCIDENT, 'ISV-2026-0014');
 *     $seite = AuditLog::entries($organizationId, $wer, $zweck, ['action' => 'access.assignment.'], 2);
 *     $auskunft = AuditLog::subject($organizationId, $konto, $wer, $zweck);
 *     $datensatz = AuditLog::record($organizationId, $referenz, $wer, $zweck);
 *     $dienste = AuditLog::services($organizationId, $wer, $zweck);
 *     $export = AuditLog::export($organizationId, $wer, $zweck, ['from' => $von, 'to' => $bis], 'Auftrag der Aufsicht');
 *     Download::table('xlsx', AuditLog::HEADER, $export['rows'], 'sicherheitsprotokoll');
 *
 * Regeln:
 *
 * - Ansehen und Auskunft verlangen `access.audit.read`, der Export das eigene Recht `access.audit.export`, jeweils für
 *   die ganze Organisation ({@see GrantAuthority}). Gezeigt wird nur die eigene Organisation (Mandantentrennung).
 * - Jede Abfrage steht selbst im Sicherheitsprotokoll, auch als abgewiesener Versuch: mit dem Filter, beim Export
 *   mit Begründung und Anzahl. Sucht die Abfrage nach einer Person oder einem Ziel, steht dieses als Ziel im Eintrag;
 *   bei der Auskunft ist es das Konto.
 * - Jede Abfrage nennt eine feste Zweckkategorie und eine Geschäftsnummer ({@see AuditPurpose}; AI3, #436); beides steht im Eintrag der
 *   Abfrage. An- und Abmeldungen stehen nur auf ausdrückliche Wahl im Export.
 * - Die Auskunft nennt nur Zeitpunkt, Aktion, Rolle des Kontos (handelnd oder Ziel) und Ergebnis: nichts über Dritte.
 * - Der Export ist ein privilegierter Schritt: Die aufrufende Seite verlangt davor den zweiten Faktor
 *   (`Auth\StepUp`).
 *
 * Nur im lokalen Betrieb; mit Ident prüft das Modul das Recht über {@see AccessCheck} und liest mit
 * {@see SecurityLogReader}.
 *
 * Einträge ohne Organisation (Plattformkontext, #329) lesen `platformEntries()`, `platformSubject()` und
 * `platformExport()`, mit und ohne Ident: mit dem Claim der Plattform ({@see PlatformClaim}, lokal aus
 * {@see LocalClaim::forPlatform()}) und den festen Rechten des Core aus {@see PlatformAudit} (RO16, #343): Rolle
 * «Informationssicherheit der Plattform», Zweckkategorie und Geschäftsnummer je Abfrage, Liste ohne Suche nach
 * Personen. Wer die Betriebsrolle hat oder in den letzten 12 Monaten hatte, liest nie (E47, PP5). Ab Werk aus (PP12).
 *
 *     $seite = AuditLog::platformEntries($claim, PlatformAudit::INCIDENT, 'ISV-2026-0042', ['action' => 'auth.']);
 *     $auskunft = AuditLog::platformSubject($claim, PlatformAudit::SUBJECT_ACCESS, 'ISV-2026-0043', $konto);
 *
 * @experimental
 */
final class AuditLog
{
    /**
     * Angaben, die Liste und Export der Plattform zeigen (PP3, Auflagen G1, H1): nur diese Schlüssel, und nur Werte in Form
     * von Codes, Zahlen oder UUID. Nie `by`, `session`, Geschäftsnummern oder freier Text.
     */
    private const PLATFORM_DETAILS = [
        'ability', 'action', 'assignment_id', 'attempts', 'category', 'complete', 'configuration_version', 'context', 'count',
        'entries', 'method', 'operators', 'organization_invalid', 'page', 'platform', 'provider', 'purpose', 'reason', 'request_id',
        'result', 'status', 'origin', 'confirmation', 'number', 'mode', 'event', 'repeated', 'window_from', 'last_at', 'unlinked', 'ambiguous',
    ];

    /** Spalten des Exports, passend zu {@see export()}. */
    public const HEADER = ['Zeitpunkt (UTC)', 'Aktion', 'Kategorie', 'Art der handelnden Stelle', 'Handelnde Person', 'Art des Ziels', 'Ziel', 'Ergebnis', 'Begründung', 'Angaben', 'Eintrag'];

    /** Spalten des Exports der Zugriffe von Diensten, passend zu {@see exportServices()}. */
    public const SERVICE_HEADER = ['Zeitpunkt (UTC)', 'Dienst', 'Aktion', 'Scopes', 'Ergebnis', 'Datensätze', 'Massenabruf', 'Eintrag'];

    /**
     * Einträge der Organisation, neueste zuerst.
     *
     * @param  array{action?: string, actor_type?: value-of<SecurityLogReader::ACTOR_TYPES>, actor_id?: string, target?: array{type: string, id: string}, result?: string, from?: DateTimeInterface, to?: DateTimeInterface}  $filter
     * @return array{entries: list<array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}>, page: int, more: bool}
     *
     * @throws AssignmentRefused ohne das Recht
     * @throws InvalidArgumentException bei unbekanntem Filter
     */
    public static function entries(string $organizationId, string $by, AuditPurpose $purpose, array $filter = [], int $page = 1): array
    {
        $searched = self::searched($filter);
        [$organizationId, $actor, $by] = self::authorize($organizationId, $by, AccessAdministration::AUDIT_READ, 'access.audit.viewed', $searched);
        $result = SecurityLogReader::page($organizationId, $purpose, $filter, $page);
        SecurityLog::step('access.audit.viewed', $searched, 'ok', $organizationId, [...self::by($by), ...$purpose->details(), 'filter' => self::describe($filter), 'page' => $result['page']], null, $actor);

        return $result;
    }

    /**
     * Auskunft: Einträge zu einem Konto, ohne Angaben zu Dritten.
     *
     * @return array{entries: list<array{occurred_at: string, action: string, role: string, result: string|null, repeated?: int, window_from?: string, last_at?: string}>, complete: bool, scope: 'organization', unlinked: bool, ambiguous: bool, proposals: list<array{role: string, previous_role: string|null, state: string, reference: string, created_at: string, expires_at: string, decided_at: string|null}>} `proposals`: Vorschläge dieser Organisation aus der Übernahme bisheriger Rollen (F129); `ambiguous`: Das Konto war oder ist mit mehreren Personen verknüpft, Handlungen aus dieser Zeit sind nicht eindeutig zuzuordnen (#453); `unlinked`: Mit Ident fehlt die Verknüpfung zwischen Konto und Kennung, Einträge unter der anderen Angabe können fehlen; `scope`: nur diese Organisation, der Rest kommt vom Plattformbetrieb bzw. von anderen Organisationen; `complete` false: mehr Einträge als {@see SecurityLogReader::MAX_ROWS}
     *
     * @throws AssignmentRefused ohne das Recht
     */
    public static function subject(string $organizationId, string $account, string $by, AuditPurpose $purpose): array
    {
        if ($account === '' || strlen($account) > 255 || preg_match('/[@\s]/', $account) === 1) {
            throw new AssignmentRefused(['Das Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».']);
        }
        $target = ['type' => 'account', 'id' => $account];
        [$organizationId, $actor, $by] = self::authorize($organizationId, $by, AccessAdministration::AUDIT_READ, 'access.audit.disclosed', $target);
        $who = IdentAccounts::of($account);   // Konto und Kennung aus Ident zusammen (#434)
        $result = [...SecurityLogReader::subject($organizationId, $purpose, $who['account'], $who['subjects']), 'unlinked' => $who['linked'] === false, 'ambiguous' => $who['ambiguous'],
            'proposals' => AccountDisclosure::proposals($organizationId, $who['account'], $who['subjects'])];
        SecurityLog::step('access.audit.disclosed', $target, 'ok', $organizationId,
            [...self::by($by), ...$purpose->details(), 'entries' => count($result['entries']), 'proposals' => count($result['proposals']), 'complete' => $result['complete'], ...($result['unlinked'] ? ['unlinked' => true] : []), ...($result['ambiguous'] ? ['ambiguous' => true] : [])], null, $actor);

        return $result;
    }

    /**
     * Export der Einträge, älteste zuerst, als Zeilen für `Spreadsheet\Download::table()`.
     *
     * @param  array{action?: string, actor_type?: value-of<SecurityLogReader::ACTOR_TYPES>, actor_id?: string, target?: array{type: string, id: string}, result?: string, from?: DateTimeInterface, to?: DateTimeInterface}  $filter
     * @param  string  $reason  Begründung oder Auftragsreferenz, Pflicht
     * @param  bool  $signIns  auch An- und Abmeldungen, nur auf ausdrückliche Wahl (AI3)
     * @return array{rows: list<list<string>>, complete: bool, generated_at: string} `complete` false: mehr Treffer als {@see SecurityLogReader::MAX_ROWS}, Zeitraum enger wählen
     *
     * @throws AssignmentRefused ohne das Recht oder ohne Begründung
     * @throws InvalidArgumentException bei unbekanntem Filter
     */
    public static function export(string $organizationId, string $by, AuditPurpose $purpose, array $filter, string $reason, bool $signIns = false): array
    {
        if (trim($reason) === '') {
            throw new AssignmentRefused(['Der Export braucht eine Begründung oder Auftragsreferenz.']);
        }
        $searched = self::searched($filter);
        [$organizationId, $actor, $by] = self::authorize($organizationId, $by, AccessAdministration::AUDIT_EXPORT, 'access.audit.exported', $searched);
        $result = SecurityLogReader::all($organizationId, $purpose, $filter, $signIns);
        $rows = self::rows($result['entries']);
        SecurityLog::step('access.audit.exported', $searched, 'ok', $organizationId,
            [...self::by($by), ...$purpose->details(), 'filter' => self::describe($filter), 'sign_ins' => $signIns, 'entries' => count($rows), 'complete' => $result['complete']], $reason, $actor);

        return ['rows' => $rows, 'complete' => $result['complete'], 'generated_at' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    /**
     * Auskunft zu einem Datensatz (#299): Zugriffe auf seine Felder mit erhöhtem Schutz, Notfallzugriffe, Bekanntgaben und Zugriffe von
     * Diensten auf besonders schützenswerte Daten, nie der Inhalt und nie die handelnde Person. Die Referenz steht als Ziel im Eintrag der
     * Auskunft.
     *
     * @param  string  $reference  interne Referenz des Datensatzes, UUID oder ULID
     * @return array{entries: list<array{occurred_at: string, action: string, by: string, ability: string|null, category: string|null, recipient: string|null, field: string|null, purpose: string|null, result: string|null, repeated?: int, window_from?: string, last_at?: string}>, services: list<array{event_id: string, occurred_at: string, action: string, service: string, scopes: list<string>, result: string, count: int|null, bulk: bool}>, bulk: int, complete: bool} `bulk`: Massenabrufe von Diensten, in denen der Datensatz enthalten sein kann
     *
     * @throws AssignmentRefused ohne das Recht oder ohne gültige Referenz
     */
    public static function record(string $organizationId, string $reference, string $by, AuditPurpose $purpose): array
    {
        if (! Str::isUuid($reference) && ! Str::isUlid($reference)) {
            throw new AssignmentRefused(['Ein Datensatz wird mit seiner internen Referenz genannt (UUID oder ULID), nie mit einem Namen.']);
        }
        $target = ['type' => SecurityLogReader::RECORD, 'id' => strtolower($reference)];
        [$organizationId, $actor, $by] = self::authorize($organizationId, $by, AccessAdministration::AUDIT_READ, 'access.audit.disclosed', $target);
        $result = SecurityLogReader::record($organizationId, $purpose, $reference);
        $services = ServiceAuditReader::installed() ? ServiceAuditReader::record($organizationId, $purpose, $reference) : ['entries' => [], 'complete' => true, 'bulk' => 0];
        $complete = $result['complete'] && $services['complete'];
        SecurityLog::step('access.audit.disclosed', $target, 'ok', $organizationId, [...self::by($by), ...$purpose->details(), 'entries' => count($result['entries']) + count($services['entries']), 'complete' => $complete], null, $actor);

        return ['entries' => $result['entries'], 'services' => $services['entries'], 'bulk' => $services['bulk'], 'complete' => $complete];
    }

    /**
     * Zugriffe von Diensten auf die Daten der Organisation, neueste zuerst (DT7, #558). Recht `access.audit.read`.
     *
     * @param  array{sensitive?: bool, from?: DateTimeInterface, to?: DateTimeInterface}  $filter
     * @return array{entries: list<array{event_id: string, occurred_at: string, action: string, service: string, scopes: list<string>, result: string, count: int|null, bulk: bool}>, page: int, more: bool}
     *
     * @throws AssignmentRefused ohne das Recht
     */
    public static function services(string $organizationId, string $by, AuditPurpose $purpose, array $filter = [], int $page = 1): array
    {
        [$organizationId, $actor, $by] = self::authorize($organizationId, $by, AccessAdministration::AUDIT_READ, 'access.audit.viewed', null);
        $result = ServiceAuditReader::page($organizationId, $purpose, $filter, $page);
        SecurityLog::step('access.audit.viewed', null, 'ok', $organizationId, [...self::by($by), ...$purpose->details(), 'source' => 'services', 'filter' => self::describe($filter), 'page' => $result['page']], null, $actor);

        return $result;
    }

    /**
     * Export dieser Zugriffe, älteste zuerst, mit Kopf {@see SERVICE_HEADER}. Recht `access.audit.export`.
     *
     * @param  array{sensitive?: bool, from?: DateTimeInterface, to?: DateTimeInterface}  $filter
     * @return array{rows: list<list<string>>, complete: bool, generated_at: string}
     *
     * @throws AssignmentRefused ohne das Recht oder ohne Begründung
     */
    public static function exportServices(string $organizationId, string $by, AuditPurpose $purpose, array $filter, string $reason): array
    {
        if (trim($reason) === '') {
            throw new AssignmentRefused(['Der Export braucht eine Begründung oder Auftragsreferenz.']);
        }
        [$organizationId, $actor, $by] = self::authorize($organizationId, $by, AccessAdministration::AUDIT_EXPORT, 'access.audit.exported', null);
        $result = ServiceAuditReader::all($organizationId, $purpose, $filter);
        $rows = self::serviceRows($result['entries']);
        SecurityLog::step('access.audit.exported', null, 'ok', $organizationId, [...self::by($by), ...$purpose->details(), 'source' => 'services', 'filter' => self::describe($filter), 'entries' => count($rows), 'complete' => $result['complete']], $reason, $actor);

        return ['rows' => $rows, 'complete' => $result['complete'], 'generated_at' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    /**
     * Abgewiesenen Versuch einer Person ohne das Recht festhalten, bevor ein Zweck bekannt ist; hat sie es, geschieht nichts.
     *
     * @internal für die Seite «Protokoll»
     *
     * @param  'access.audit.viewed'|'access.audit.disclosed'|'access.audit.exported'  $action
     * @param  array{type: string, id: string}|null  $target
     *
     * @throws AssignmentRefused
     */
    public static function assertAllowed(string $organizationId, string $by, string $right, string $action, ?array $target = null): void
    {
        self::authorize($organizationId, $by, $right, $action, $target);
    }

    /**
     * Einträge ohne Organisation, neueste zuerst (#329; RO16, #343). Recht {@see PlatformAudit::READ}; Filter nur
     * `action`, `result`, `from`, `to`: keine Suche nach Personen (PP3, dafür dient die Auskunft). Kennungen ohne
     * technische ID erscheinen nur als Art der handelnden Stelle.
     *
     * @param  string  $purpose  Zweckkategorie aus {@see PlatformAudit::PURPOSES} (PP2)
     * @param  string  $case  Geschäftsnummer des Vorgangs, nie Namen (PP2)
     * @param  array{action?: string, result?: string, from?: DateTimeInterface, to?: DateTimeInterface}  $filter
     * @return array{entries: list<array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}>, page: int, more: bool}
     *
     * @throws AssignmentRefused ohne das Recht, ohne Zweck oder Geschäftsnummer
     * @throws InvalidArgumentException bei unbekanntem Filter oder einer Suche nach Personen
     */
    public static function platformEntries(PlatformClaim $claim, string $purpose, string $case, array $filter = [], int $page = 1): array
    {
        self::platformFilter($filter);
        [$actor, $by] = self::authorizePlatform($claim, PlatformAudit::READ, 'access.audit.viewed', null, $purpose, $case);
        $result = SecurityLogReader::platformPage($filter, $page);
        SecurityLog::step('access.audit.viewed', null, 'ok', null,
            [...self::by($by), 'platform' => true, 'purpose' => $purpose, 'case' => $case, 'filter' => self::describe($filter), 'page' => $result['page']], null, $actor);

        return ['entries' => array_map(self::platformEntry(...), $result['entries']), 'page' => $result['page'], 'more' => $result['more']];
    }

    /**
     * Auskunft zu einem Konto aus den Einträgen ohne Organisation, ohne Angaben zu Dritten (#329; RO16, #343). Recht
     * {@see PlatformAudit::DISCLOSE}; enthält die Schritte zu den Plattformrollen des Kontos (PP9). Gemeldet (PP7).
     *
     * @return array{entries: list<array{occurred_at: string, action: string, role: string, result: string|null, repeated?: int, window_from?: string, last_at?: string}>, complete: bool, scope: 'platform', unlinked: bool, ambiguous: bool, platform_roles: list<array{role: string, state: string, valid_from: string, valid_until: string, reference: string|null, requested_at: string, decided_at: string|null, reviewed_at: string|null, ended_at: string|null, dormant_at: string|null}>, proposals: list<array{role: string, previous_role: string|null, state: string, reference: string, created_at: string, expires_at: string, decided_at: string|null}>} Plattformrollen und Vorschläge dazu ohne Kennungen Dritter (F129)
     *
     * @throws AssignmentRefused ohne das Recht, ohne Zweck oder Geschäftsnummer
     */
    public static function platformSubject(PlatformClaim $claim, string $purpose, string $case, string $account): array
    {
        if ($account === '' || strlen($account) > 255 || preg_match('/[@\s]/', $account) === 1) {
            throw new AssignmentRefused(['Das Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».']);
        }
        $target = ['type' => 'account', 'id' => strtolower($account)];
        [$actor, $by] = self::authorizePlatform($claim, PlatformAudit::DISCLOSE, 'access.audit.disclosed', $target, $purpose, $case);
        $who = IdentAccounts::of($account);   // vor dem Kleinschreiben: Kennungen aus Ident zeichengenau
        $result = [...SecurityLogReader::platformSubject($who['account'], $who['subjects']), 'unlinked' => $who['linked'] === false, 'ambiguous' => $who['ambiguous'],
            'platform_roles' => AccountDisclosure::platformRoles($who['account'], $who['subjects']), 'proposals' => AccountDisclosure::proposals(null, $who['account'], $who['subjects'])];
        SecurityLog::step('access.audit.disclosed', $target, 'ok', null,
            [...self::by($by), 'platform' => true, 'purpose' => $purpose, 'case' => $case, 'entries' => count($result['entries']), 'platform_roles' => count($result['platform_roles']), 'proposals' => count($result['proposals']), 'complete' => $result['complete'], ...($result['unlinked'] ? ['unlinked' => true] : []), ...($result['ambiguous'] ? ['ambiguous' => true] : [])], null, $actor);
        PlatformAudit::report('disclosure', $purpose, count($result['entries']));

        return $result;
    }

    /**
     * Export der Einträge ohne Organisation, älteste zuerst (#329; RO16, #343). Recht {@see PlatformAudit::EXPORT}, frischer
     * zweiter Faktor, Zweck, Geschäftsnummer und Begründung; Filter wie {@see platformEntries()}. Gemeldet (PP7).
     *
     * Der Core legt die Datei nirgends ab. Hält das Modul sie vor, löscht es sie spätestens zum Zeitpunkt `delete_by` (PP11, #683);
     * eine heruntergeladene Datei löscht die Plattform, sobald der Vorgang erledigt ist.
     *
     * @param  array{action?: string, result?: string, from?: DateTimeInterface, to?: DateTimeInterface}  $filter
     * @param  string  $reason  Begründung, Pflicht (PP2)
     * @return array{rows: list<list<string>>, complete: bool, generated_at: string, delete_by: string}
     *
     * @throws AssignmentRefused ohne das Recht, ohne frischen zweiten Faktor, Zweck, Geschäftsnummer oder Begründung
     * @throws InvalidArgumentException bei unbekanntem Filter oder einer Suche nach Personen
     */
    public static function platformExport(PlatformClaim $claim, string $purpose, string $case, array $filter, string $reason): array
    {
        if (trim($reason) === '') {
            throw new AssignmentRefused(['Der Export braucht eine Begründung.']);
        }
        self::platformFilter($filter);
        [$actor, $by] = self::authorizePlatform($claim, PlatformAudit::EXPORT, 'access.audit.exported', null, $purpose, $case);
        $result = SecurityLogReader::platformAll($filter);
        $rows = self::rows(array_map(self::platformEntry(...), $result['entries']));
        SecurityLog::step('access.audit.exported', null, 'ok', null,
            [...self::by($by), 'platform' => true, 'purpose' => $purpose, 'case' => $case, 'filter' => self::describe($filter), 'entries' => count($rows), 'complete' => $result['complete']], $reason, $actor);
        PlatformAudit::report('export', $purpose, count($rows));

        $now = CarbonImmutable::now('UTC');

        return ['rows' => $rows, 'complete' => $result['complete'], 'generated_at' => $now->format('Y-m-d\TH:i:s\Z'),
            'delete_by' => $now->addDays(PlatformAudit::EXPORT_DAYS)->format('Y-m-d\TH:i:s\Z')];
    }

    /**
     * @internal auch für {@see AuditSuccession}
     *
     * Feste Rechte des Core prüfen (RO16, PP1–PP5): Schalter (PP12), Zweck und Geschäftsnummer (PP2), Funktionstrennung
     * mit Karenz je Konto (PP5, E47), dann das Recht über {@see AccessCheck::decidePlatformAudit()} (Person, frischer
     * zweiter Faktor, Rolle {@see PlatformAudit::ROLE}). Jede Ablehnung steht ohne Organisation und ohne die
     * abgewiesenen Werte im Protokoll.
     *
     * @param  array{type: string, id: string}|null  $target
     * @return array{0: Actor, 1: string}
     */
    public static function authorizePlatform(PlatformClaim $claim, string $right, string $action, ?array $target, string $purpose, string $case): array
    {
        if (! SecurityLog::installed()) {
            throw new LogicException('Protokoll: Das Sicherheitsprotokoll ist nicht eingerichtet.');
        }
        $by = $claim->subject;
        if ($by === '' || $by === 'system' || strlen($by) > 255 || preg_match('/[@\s]/', $by) === 1 || (Str::isUuid($by) && $by !== strtolower($by))) {
            throw new AssignmentRefused(['Das handelnde Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».']);
        }
        $actor = new Actor('user', Str::isUuid($by) ? $by : null);
        $operator = PlatformAssignments::operatorRole();
        $held = array_map(fn (PlatformEntry $entry): string => $entry->role, $claim->entries);
        // Funktionstrennung je Konto: wer Plattformrollen vergibt oder bis vor 12 Monaten vergab, liest nie (E47, PP5)
        $operates = ($operator !== null && in_array($operator, $held, true)) || PlatformAudit::operatedRecently($by);
        $purposeProblems = PlatformAudit::purposeProblems($purpose, $case);
        $problem = match (true) {
            ! PlatformAudit::enabled() => PlatformAudit::DISABLED,
            $purposeProblems !== [] => implode(' ', $purposeProblems),
            $operates => 'Wer die Betriebsrolle hat oder in den letzten '.PlatformAudit::KARENZ_MONTHS.' Monaten hatte, liest das Protokoll der Plattform nie (E47, PP5).',
            ! AccessCheck::decidePlatformAudit($claim, $right)->allowed => 'Für diesen Schritt fehlt das Recht «'.$right.'» der Rolle «'.PlatformAudit::ROLE_LABEL.'» oder die frische Bestätigung mit dem zweiten Faktor (PP1).',
            default => null,
        };
        if ($problem !== null) {
            SecurityLog::step($action, $target, 'denied', null, [...self::by($by), 'platform' => true], null, $actor);
            throw new AssignmentRefused([$problem]);
        }

        return [$actor, $by];
    }

    /**
     * Liste und Export ohne Suche nach Personen (PP3).
     *
     * @param  array<string, mixed>  $filter
     */
    private static function platformFilter(array $filter): void
    {
        foreach (array_keys($filter) as $key) {
            if (! in_array($key, ['action', 'result', 'from', 'to'], true)) {
                throw new InvalidArgumentException("Protokoll der Plattform: Filter «{$key}» nicht zulässig; nach Personen sucht nur die Auskunft (PP3).");
            }
        }
    }

    /**
     * Eintrag für Liste und Export der Plattform (PP3, Auflage G1): nur technische IDs; Kennungen ohne UUID erscheinen nur
     * als Art. Angaben nur mit Schlüsseln und Werten in Form von Codes, nie `by`, `session` oder freier Text; die Begründung
     * nur bei Zugriffen auf das Protokoll selbst.
     *
     * @param  array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}  $entry
     * @return array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}
     */
    private static function platformEntry(array $entry): array
    {
        $details = [];
        foreach ($entry['details'] as $key => $value) {
            if (! is_string($key) || ! in_array($key, self::PLATFORM_DETAILS, true)) {
                continue;
            }
            if (is_bool($value) || is_int($value) || (is_string($value) && (Str::isUuid($value) || preg_match('/^[a-z][a-z0-9_.]{0,59}$/', $value) === 1
                || (in_array($key, ['window_from', 'last_at'], true) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $value) === 1)))) {
                $details[$key] = $value;
            }
        }

        return [
            ...$entry,
            'actor_id' => $entry['actor_id'] !== null && Str::isUuid($entry['actor_id']) ? $entry['actor_id'] : null,
            'target_id' => $entry['target_id'] !== null && Str::isUuid($entry['target_id']) ? $entry['target_id'] : null,
            'reason' => str_starts_with($entry['action'], 'access.audit.') ? $entry['reason'] : null,
            'details' => $details,
        ];
    }

    /**
     * @param  iterable<array{event_id: string, occurred_at: string, action: string, service: string, scopes: list<string>, result: string, count: int|null, bulk: bool}>  $entries
     * @return list<list<string>>
     *
     * @internal
     */
    public static function serviceRows(iterable $entries): array
    {
        $rows = [];
        foreach ($entries as $e) {
            $rows[] = [$e['occurred_at'], $e['service'], $e['action'], implode(' ', $e['scopes']), $e['result'], $e['count'] === null ? '' : (string) $e['count'], $e['bulk'] ? 'ja' : '', $e['event_id']];
        }

        return $rows;
    }

    /**
     * @param  iterable<array{event_id: string, occurred_at: string, action: string, category: string, actor_type: string, actor_id: string|null, target_type: string|null, target_id: string|null, result: string|null, reason: string|null, details: array<array-key, mixed>}>  $entries
     * @return list<list<string>>
     *
     * @internal
     */
    public static function rows(iterable $entries): array
    {
        $rows = [];
        foreach ($entries as $entry) {
            $rows[] = [
                $entry['occurred_at'], $entry['action'], $entry['category'], $entry['actor_type'], $entry['actor_id'] ?? '',
                $entry['target_type'] ?? '', $entry['target_id'] ?? '', $entry['result'] ?? '', $entry['reason'] ?? '',
                $entry['details'] === [] ? '' : (string) json_encode($entry['details'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $entry['event_id'],
            ];
        }

        return $rows;
    }

    /**
     * @param  array{type: string, id: string}|null  $target
     * @return array{0: string, 1: Actor, 2: string}
     */
    private static function authorize(string $organizationId, string $by, string $right, string $action, ?array $target): array
    {
        if (! AccessState::enabled() || ! AccessState::local()) {
            throw new LogicException('Protokoll: nur im lokalen Betrieb mit eingeschaltetem Sperrstand; mit Ident prüft das Modul das Recht selbst.');
        }
        if (! SecurityLog::installed()) {
            throw new LogicException('Protokoll: Das Sicherheitsprotokoll ist nicht eingerichtet.');
        }
        if (! Str::isUuid($organizationId) || $by === '' || $by === 'system' || strlen($by) > 255 || preg_match('/[@\s]/', $by) === 1
            || (Str::isUuid($by) && $by !== strtolower($by))) {
            throw new AssignmentRefused(['Organisation oder handelndes Konto fehlt.']);
        }
        $organizationId = strtolower($organizationId);
        if (ClosedAudits::isClosed($organizationId)) {
            throw new AssignmentRefused(['Das Protokoll dieser Organisation ist geschlossen: Sie ist gelöscht (AI8).']);
        }
        $actor = new Actor('user', Str::isUuid($by) ? $by : null);
        $whole = new Assignment(Assignment::PERSON, $by, $organizationId, null, [], ['organization' => $organizationId], new DateTimeImmutable('@0'));
        if (GrantAuthority::problems($right, Assignments::own($organizationId, $by), $whole, Module::key()) !== []) {
            SecurityLog::step($action, $target, 'denied', $organizationId, self::by($by), null, $actor);
            throw new AssignmentRefused(['Für diesen Schritt fehlt das Recht für die ganze Organisation (R26).']);
        }

        return [$organizationId, $actor, $by];
    }

    /**
     * Wonach gesucht wird, wenn der Filter eine Person oder ein Ziel nennt: Es steht als Ziel im Protokolleintrag der
     * Abfrage, damit eine Suche nach einer bestimmten Person nachvollziehbar ist (und mit dem Konto vergessen wird).
     *
     * @param  array<string, mixed>  $filter
     * @return array{type: string, id: string}|null
     */
    private static function searched(array $filter): ?array
    {
        $target = $filter['target'] ?? null;
        if (is_array($target) && is_string($target['type'] ?? null) && is_string($target['id'] ?? null)
            && preg_match('/^[a-z][a-z0-9_]{0,39}$/', $target['type']) === 1 && $target['id'] !== '' && strlen($target['id']) <= 255) {
            return ['type' => $target['type'], 'id' => $target['id']];
        }
        $actor = $filter['actor_id'] ?? null;

        return is_string($actor) && Str::isUuid($actor) ? ['type' => 'account', 'id' => $actor] : null;
    }

    /** @return array<string, string> */
    private static function by(string $by): array
    {
        return Str::isUuid($by) ? [] : ['by' => $by];
    }

    /**
     * Filter fürs Protokoll: was gesucht wurde, ohne die gesuchte Person zu wiederholen.
     *
     * @param  array<string, mixed>  $filter
     * @return array<string, bool|string>
     */
    private static function describe(array $filter): array
    {
        $described = [];
        foreach ($filter as $key => $value) {
            $described[$key] = match (true) {
                $value instanceof DateTimeInterface => $value->format('Y-m-d'),
                in_array($key, ['action', 'actor_type', 'result'], true) && is_string($value) => $value,
                default => true,
            };
        }

        return $described;
    }
}
