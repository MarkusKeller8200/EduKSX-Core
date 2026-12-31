<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\AuditLog;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Security\AuditPurpose;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityLogReader;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Sicherheitsprotokoll ansehen, Auskunft und Export (docs/KONZEPT-ROLLEN.md R43, «Sicherheitsprotokoll»; Core #188,
 * K3, K6; Etappe 2c, #157). Jeder Test nennt die Regel, die er belegt (R35). Nur erfundene Referenzen.
 */
final class AuditLogTest extends TestCase
{
    use ApprovesSecondPerson;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000a002';

    private const PERSON = '0193a1b2-0000-7000-8000-00000000b017';

    private const THIRD = '0193a1b2-0000-7000-8000-00000000b018';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-assignments');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $app['config']->set('eduksx.access', [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => ['pupils.read' => [
                'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
                'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
                'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'level', 'class'],
                'label' => 'Lernende lesen',
            ]],
            'roles' => ['reader' => ['pupils.read']],
            'function_roles' => ['pedagogy.teacher' => ['reader']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        // Ausgangslage: Organisations-Admin (konto-1), Informationssicherheit (konto-9), Revision (konto-7)
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        self::role('konto-2', 'org_admin');
        self::role('konto-9', 'governance.security_officer');
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        SecurityLog::forgetting(null, 'denied');
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private static function role(string $subject, string $role): string
    {
        return self::approved(Assignments::request(new Assignment('person', $subject, self::ORG, $role, [], ['organization' => self::ORG],
            new DateTimeImmutable('2026-08-17T00:00:00Z')), 'konto-1'), $role, 'konto-2');
    }

    private static function purpose(): AuditPurpose
    {
        return new AuditPurpose(AuditPurpose::INCIDENT, 'ISV-2026-0014');
    }

    /** @return list<string> */
    private static function refused(callable $step): array
    {
        try {
            // ohne Teiltransaktion: Der abgewiesene Versuch muss im Protokoll stehen bleiben
            $step();
        } catch (AssignmentRefused $e) {
            return $e->problems;
        }

        return [];
    }

    /** R43: Auditdaten haben eigene Zugriffsrechte; ansehen darf nur, wer `access.audit.read` für die ganze Organisation hat, und jede Abfrage steht selbst im Protokoll. */
    public function test_reading_requires_the_right_and_is_logged(): void
    {
        SecurityLog::step('access.account.suspended', ['type' => 'account', 'id' => self::PERSON], 'ok', self::ORG, [], null, new Actor('user', self::THIRD));

        $page = AuditLog::entries(self::ORG, 'konto-9', self::purpose(), ['action' => 'access.account.']);

        $this->assertCount(1, $page['entries']);
        $this->assertSame(['access.account.suspended', 'roles', self::THIRD, self::PERSON, 'ok'],
            [$page['entries'][0]['action'], $page['entries'][0]['category'], $page['entries'][0]['actor_id'], $page['entries'][0]['target_id'], $page['entries'][0]['result']]);
        $this->assertFalse($page['more']);
        $viewed = DB::table('security_events')->where('action', 'access.audit.viewed')->sole();
        $this->assertSame('ok', $viewed->result);
        $this->assertSame(['by' => 'konto-9', 'purpose' => 'incident', 'case' => 'ISV-2026-0014', 'filter' => ['action' => 'access.account.'], 'page' => 1], json_decode((string) $viewed->details, true));

        // der Organisations-Admin vergibt Rechte und sieht das Protokoll darum nicht (E47)
        $this->assertNotSame([], self::refused(fn () => AuditLog::entries(self::ORG, 'konto-1', self::purpose())));
        $this->assertNotSame([], self::refused(fn () => AuditLog::entries(self::ORG, 'konto-99', self::purpose())));
        $this->assertSame(2, DB::table('security_events')->where('action', 'access.audit.viewed')->where('result', 'denied')->count());
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** R43, R9: Mandantentrennung; gezeigt werden nur Einträge der eigenen Organisation, ohne Organisation gibt es keine Abfrage. */
    public function test_reading_is_bound_to_the_organization(): void
    {
        SecurityLog::record('debug.enabled', self::OTHER, ['minutes' => 5]);
        SecurityLog::record('debug.enabled', null, ['minutes' => 5]);
        SecurityLog::record('debug.enabled', self::ORG, ['minutes' => 30]);

        $page = AuditLog::entries(self::ORG, 'konto-9', self::purpose(), ['action' => 'debug.']);
        $this->assertSame([['minutes' => 30]], array_column($page['entries'], 'details'));
        $this->assertNotSame([], self::refused(fn () => AuditLog::entries(self::OTHER, 'konto-9', self::purpose())), 'in der anderen Organisation ohne Recht');

        $this->expectException(InvalidArgumentException::class);
        SecurityLogReader::page('', self::purpose(), []);
    }

    /** R43: Datenminimierung beim Lesen; Filter, Blättern und leere Hüllen. */
    public function test_reading_filters_pages_and_skips_hulls(): void
    {
        $this->travel(-400)->days();
        SecurityLog::record('debug.enabled', self::ORG);
        $this->travelBack();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        for ($n = 1; $n <= 3; $n++) {
            SecurityLog::step('reports.read', ['type' => 'report', 'id' => 'r-'.$n], $n === 3 ? 'denied' : 'ok', self::ORG, ['n' => $n], null, new Actor('user', self::PERSON));
        }
        SecurityLog::record('debug.disabled', self::ORG);
        SecurityLog::prune();

        $first = SecurityLogReader::page(self::ORG, self::purpose(), ['action' => 'reports.'], 1, 2);
        $second = SecurityLogReader::page(self::ORG, self::purpose(), ['action' => 'reports.'], 2, 2);
        $this->assertSame([[3, 2], true, [1], false],
            [array_column(array_column($first['entries'], 'details'), 'n'), $first['more'], array_column(array_column($second['entries'], 'details'), 'n'), $second['more']]);
        $this->assertCount(1, SecurityLogReader::page(self::ORG, self::purpose(), ['result' => 'denied', 'actor_id' => self::PERSON])['entries']);

        // eine Suche nach einer Person steht mit dieser Person als Ziel im Protokoll
        AuditLog::entries(self::ORG, 'konto-9', self::purpose(), ['actor_id' => self::PERSON]);
        $searched = DB::table('security_events')->where('action', 'access.audit.viewed')->sole();
        $this->assertSame(['account', self::PERSON], [$searched->target_type, $searched->target_id]);
        $this->assertStringNotContainsString(self::PERSON, (string) $searched->details);
        $this->assertCount(1, SecurityLogReader::page(self::ORG, self::purpose(), ['target' => ['type' => 'report', 'id' => 'r-2']])['entries']);
        $this->assertCount(0, SecurityLogReader::page(self::ORG, self::purpose(), ['from' => new DateTimeImmutable('2027-01-01T00:00:00Z')])['entries']);
        $this->assertSame(0, count(array_filter(SecurityLogReader::all(self::ORG, self::purpose())['entries'], fn (array $e): bool => $e['event_id'] === '')), 'keine Hüllen');
        $this->assertNotContains('debug.enabled', array_column(SecurityLogReader::all(self::ORG, self::purpose())['entries'], 'action'));

        foreach ([['action' => 'Debug%'], ['result' => 'vielleicht'], ['actor_id' => 'konto-1'], ['unbekannt' => 1], ['target' => ['id' => 'r-2']], ['from' => '2027-01-01'], ['action' => '']] as $filter) {
            try {
                SecurityLogReader::page(self::ORG, self::purpose(), $filter);
                $this->fail('Filter angenommen: '.json_encode($filter));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** #515: Handlungen des Betriebs, nur der eigenen Organisation; der Filter steht im Protokoll, Unbekanntes wird abgewiesen. */
    public function test_reading_filters_by_type_of_actor(): void
    {
        $other = '018f0000-0000-7000-8000-0000000000ff';
        SecurityLog::step('reports.read', null, 'ok', self::ORG, ['n' => 1], null, new Actor('operator'));
        SecurityLog::step('reports.read', null, 'ok', self::ORG, ['n' => 2], null, new Actor('user', self::PERSON));
        SecurityLog::step('reports.read', null, 'ok', $other, ['n' => 3], null, new Actor('operator'));
        SecurityLog::step('reports.read', null, 'ok', null, ['n' => 4], null, new Actor('operator'));

        $numbers = fn (array $entries): array => array_column(array_column($entries, 'details'), 'n');
        $this->assertSame([1], $numbers(SecurityLogReader::page(self::ORG, self::purpose(), ['actor_type' => 'operator'])['entries']));
        $this->assertSame([1], $numbers(SecurityLogReader::all(self::ORG, self::purpose(), ['actor_type' => 'operator'])['entries']));
        $this->assertSame([4], $numbers(SecurityLogReader::platformPage(['actor_type' => 'operator'])['entries']));
        $this->assertSame([], SecurityLogReader::page(self::ORG, self::purpose(), ['actor_type' => 'operator', 'actor_id' => self::PERSON])['entries']);

        $this->assertSame([1], $numbers(AuditLog::entries(self::ORG, 'konto-9', self::purpose(), ['actor_type' => 'operator'])['entries']));
        $viewed = DB::table('security_events')->where('action', 'access.audit.viewed')->sole();
        $this->assertSame(['actor_type' => 'operator'], json_decode((string) $viewed->details, true)['filter'] ?? null);

        foreach (['betrieb', 'Operator', '', null, ['operator'], 0] as $type) {
            try {
                SecurityLogReader::page(self::ORG, self::purpose(), ['actor_type' => $type]);
                $this->fail('Filter angenommen: '.json_encode($type));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** R43, K6: Die Auskunft zu einem Konto nennt nichts über Dritte und steht mit dem Konto als Ziel im Protokoll. */
    public function test_disclosure_shows_nothing_about_others(): void
    {
        SecurityLog::step('access.account.suspended', ['type' => 'account', 'id' => self::PERSON], 'ok', self::ORG, ['note' => 'intern'], 'Vorfall 7', new Actor('user', self::THIRD));
        SecurityLog::record('login.succeeded', self::ORG, [], null, new Actor('user', self::PERSON));
        SecurityLog::record('login.succeeded', self::ORG, [], null, new Actor('user', self::THIRD));
        SecurityLog::record('login.succeeded', self::OTHER, [], null, new Actor('user', self::PERSON));

        SecurityLog::step('reports.read', ['type' => 'report', 'id' => self::PERSON], 'ok', self::ORG);   // gleiche ID, aber kein Konto
        $result = AuditLog::subject(self::ORG, self::PERSON, 'konto-9', self::purpose());
        $entries = $result['entries'];
        $this->assertTrue($result['complete']);
        $this->assertSame('organization', $result['scope'], '#434: der Umfang steht in der Auskunft');

        $this->assertSame([
            ['occurred_at' => '2026-12-18T08:00:00Z', 'action' => 'login.succeeded', 'role' => 'actor', 'result' => null],
            ['occurred_at' => '2026-12-18T08:00:00Z', 'action' => 'access.account.suspended', 'role' => 'target', 'result' => 'ok'],
        ], $entries);
        $this->assertStringNotContainsString(self::THIRD, (string) json_encode($entries));
        $disclosed = DB::table('security_events')->where('action', 'access.audit.disclosed')->sole();
        $this->assertSame([self::PERSON, 'ok', '{"by":"konto-9","purpose":"incident","case":"ISV-2026-0014","entries":2,"proposals":0,"complete":true}'], [$disclosed->target_id, $disclosed->result, $disclosed->details]);
        $this->assertNotSame([], self::refused(fn () => AuditLog::subject(self::ORG, self::PERSON, 'konto-1', self::purpose())));

        // Konto ohne UUID: Die eigenen Handlungen stehen unter `by` in den Angaben und gehören zur Auskunft
        $own = AuditLog::subject(self::ORG, 'konto-9', 'konto-9', self::purpose())['entries'];
        $this->assertContains('access.audit.disclosed', array_column($own, 'action'));
        $this->assertSame(['actor'], array_values(array_unique(array_column($own, 'role'))));
        $this->assertSame([], AuditLog::subject(self::ORG, 'konto-', 'konto-9', self::purpose())['entries'], 'nur ganze Werte');
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.audit.disclosed')->where('result', 'denied')->where('target_id', self::PERSON)->count());
    }

    /** #434: Fehlt die Verknüpfung zwischen Konto und Kennung aus Ident, sagt es die Auskunft und der Eintrag dazu. */
    public function test_disclosure_says_when_the_link_is_missing(): void
    {
        $this->assertFalse(AuditLog::subject(self::ORG, self::PERSON, 'konto-9', self::purpose())['unlinked'], 'ohne Anmeldung über Ident');
        config(['eduksx.federation.providers' => ['ident' => ['kind' => 'ident', 'issuer' => 'https://ident.example.test', 'client_id' => 'registry']]]);
        $this->assertTrue(AuditLog::subject(self::ORG, self::PERSON, 'konto-9', self::purpose())['unlinked']);
        $details = json_decode((string) DB::table('security_events')->where('action', 'access.audit.disclosed')->orderByDesc('id')->value('details'), true);
        $this->assertTrue($details['unlinked']);

        IdentityLinks::link(new Identity('ident', 'https://ident.example.test', '290000000000000017'), self::PERSON);
        $this->assertFalse(AuditLog::subject(self::ORG, self::PERSON, 'konto-9', self::purpose())['unlinked']);
    }

    /** R43, Entscheid 5 (18.12.2026): Der Export verlangt das eigene Recht `access.audit.export` und eine Begründung; ab Werk haben es nur Informationssicherheit und Datenschutz. */
    public function test_export_requires_its_own_right(): void
    {
        self::role('konto-7', 'pedagogy.teacher');
        SecurityLog::record('debug.enabled', self::ORG, ['minutes' => 30], 'Fehlersuche', new Actor('user', self::THIRD));
        SecurityLog::record('debug.enabled', self::OTHER);

        $export = AuditLog::export(self::ORG, 'konto-9', self::purpose(), ['action' => 'debug.'], 'Auftrag ISV-2026-014');

        $this->assertCount(1, $export['rows']);
        $this->assertCount(count(AuditLog::HEADER), $export['rows'][0]);
        $this->assertSame(['debug.enabled', 'security', 'user', self::THIRD, 'Fehlersuche', '{"minutes":30}'],
            [$export['rows'][0][1], $export['rows'][0][2], $export['rows'][0][3], $export['rows'][0][4], $export['rows'][0][8], $export['rows'][0][9]]);
        $this->assertTrue($export['complete']);
        $logged = DB::table('security_events')->where('action', 'access.audit.exported')->sole();
        $this->assertSame('Auftrag ISV-2026-014', $logged->reason);
        $this->assertSame(['by' => 'konto-9', 'purpose' => 'incident', 'case' => 'ISV-2026-0014', 'filter' => ['action' => 'debug.'], 'sign_ins' => false, 'entries' => 1, 'complete' => true], json_decode((string) $logged->details, true));

        $this->assertNotSame([], self::refused(fn () => AuditLog::export(self::ORG, 'konto-9', self::purpose(), [], ' ')), 'ohne Begründung');
        $this->assertNotSame([], self::refused(fn () => AuditLog::export(self::ORG, 'konto-1', self::purpose(), [], 'Auftrag 1')), 'Organisations-Admin');
        $this->assertNotSame([], self::refused(fn () => AuditLog::export(self::ORG, 'konto-7', self::purpose(), [], 'Auftrag 1')), 'Fachrolle');
        $this->assertSame(2, DB::table('security_events')->where('action', 'access.audit.exported')->where('result', 'denied')->count());

        $holders = array_values(array_filter(AccessAdministration::roles(), fn (string $role): bool => AccessAdministration::grants($role, AccessAdministration::AUDIT_EXPORT)));
        sort($holders);
        $this->assertSame(['governance.data_protection_officer', 'governance.security_officer'], $holders);
        $this->assertFalse(AccessAdministration::grants('governance.auditor', AccessAdministration::AUDIT_EXPORT));
    }

    /** R43, R10, E33: Protokollpflichtige Zugriffsentscheide stehen im Sicherheitsprotokoll, mit Recht und Grund, ohne Namen und Rollen. */
    public function test_access_decisions_reach_the_security_log(): void
    {
        AccessAudit::toSecurityLog();

        $this->assertTrue(AccessAudit::write(['ability' => 'pupils.read', 'allowed' => true, 'reason' => 'granted', 'assignments' => ['a-1'], 'actor' => 'person',
            'subject' => self::PERSON, 'organization_id' => self::ORG, 'configuration_version' => 3, 'context' => 'organization']));
        $this->assertTrue(AccessAudit::write(['ability' => 'pupils.read', 'allowed' => false, 'reason' => 'no_path', 'assignments' => [], 'actor' => 'guest',
            'subject' => 'sitzung-1', 'organization_id' => self::ORG, 'configuration_version' => null, 'context' => 'organization']));

        $allowed = DB::table('security_events')->where('action', 'access.decision.allowed')->sole();
        $this->assertSame([self::PERSON, 'user', 'ok', self::ORG], [$allowed->actor_id, $allowed->actor_type, $allowed->result, $allowed->organization_id]);
        $this->assertSame(['ability' => 'pupils.read', 'reason' => 'granted', 'assignments' => ['a-1'], 'configuration_version' => 3, 'context' => 'organization'],
            json_decode((string) $allowed->details, true));
        $denied = DB::table('security_events')->where('action', 'access.decision.denied')->sole();
        $this->assertSame([null, 'guest', 'denied'], [$denied->actor_id, $denied->actor_type, $denied->result]);
        $this->assertSame(['ability' => 'pupils.read', 'reason' => 'no_path', 'context' => 'organization', 'session' => 'sitzung-1'], json_decode((string) $denied->details, true));
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** E77 k, E77 l, R43: Erhöhter Schutz steht mit Merkmal, Zweckkategorie und Referenzen im Protokoll; ein Export als Bekanntgabe. */
    public function test_elevated_decisions_name_records_and_exports(): void
    {
        AccessAudit::toSecurityLog();
        $record = '0193a1b2-0000-7000-8000-0000000c0193';
        $entry = ['ability' => 'pupils.read_protected', 'allowed' => true, 'reason' => 'allowed', 'assignments' => ['a-1'], 'actor' => 'person',
            'subject' => self::PERSON, 'organization_id' => self::ORG, 'configuration_version' => 3, 'context' => 'organization',
            'elevated' => true, 'category' => 'functional', 'records' => [$record], 'export' => false];

        $this->assertTrue(AccessAudit::write($entry));
        $this->assertTrue(AccessAudit::write(['ability' => 'pupils.export_protected', 'export' => true] + $entry));

        $read = DB::table('security_events')->where('action', 'access.decision.allowed')->sole();
        $this->assertSame(['ability' => 'pupils.read_protected', 'reason' => 'allowed', 'assignments' => ['a-1'], 'configuration_version' => 3, 'context' => 'organization',
            'elevated' => true, 'category' => 'functional', 'records' => [$record]], json_decode((string) $read->details, true));
        $export = DB::table('security_events')->where('action', 'access.decision.exported')->sole();
        $this->assertSame('ok', $export->result);
        $this->assertSame('sensitive', SecurityRetention::category($export->action));
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** E81, R43: Ein erlaubter Zugriff mit einem `sensitive`-Recht steht als eigene Aktion in der Kategorie mit 5 Jahren; eine Ablehnung bleibt `denied`. */
    public function test_sensitive_decisions_have_their_own_action(): void
    {
        AccessAudit::toSecurityLog();
        $entry = ['ability' => 'pupils.support', 'allowed' => true, 'reason' => 'allowed', 'assignments' => ['a-1'], 'actor' => 'person',
            'subject' => self::PERSON, 'organization_id' => self::ORG, 'configuration_version' => 3, 'context' => 'organization', 'sensitive' => true];

        $this->assertTrue(AccessAudit::write($entry));
        $this->assertTrue(AccessAudit::write(['allowed' => false, 'reason' => 'no_path', 'assignments' => []] + $entry));

        $sensitive = DB::table('security_events')->where('action', 'access.decision.sensitive')->sole();
        $this->assertSame('ok', $sensitive->result);
        $this->assertSame(['ability' => 'pupils.support', 'reason' => 'allowed', 'assignments' => ['a-1'], 'configuration_version' => 3, 'context' => 'organization'],
            json_decode((string) $sensitive->details, true));
        $this->assertSame('sensitive', SecurityRetention::category($sensitive->action));
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.decision.denied')->count());
        $this->assertSame(0, DB::table('security_events')->where('action', 'access.decision.allowed')->count());
        $this->assertTrue(SecurityLog::verify()['valid']);
    }

    /** F81 d, R43: Gleiche Ablehnungen desselben Kontos sind je Zeitfenster ein Eintrag; die Anzahl der Wiederholungen folgt beim Abschluss. */
    public function test_repeated_denials_are_summarised(): void
    {
        AccessAudit::toSecurityLog();
        $denied = fn (string $subject, string $ability = 'pupils.read'): array => ['ability' => $ability, 'allowed' => false, 'reason' => 'no_path', 'assignments' => [],
            'actor' => 'person', 'subject' => $subject, 'organization_id' => self::ORG, 'configuration_version' => 3, 'context' => 'organization'];
        $count = fn (): int => DB::table('security_events')->where('action', 'access.decision.denied')->count();

        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue(AccessAudit::write($denied(self::PERSON)));
        }
        $this->assertSame(1, $count(), 'die erste Ablehnung steht sofort im Protokoll');
        AccessAudit::write($denied(self::PERSON, 'pupils.contact'));
        AccessAudit::write($denied('konto-17'));
        $this->assertSame(3, $count(), 'anderes Recht und anderes Konto zählen für sich');
        AccessAudit::write(['allowed' => true, 'reason' => 'granted'] + $denied(self::PERSON));
        AccessAudit::write(['allowed' => true, 'reason' => 'granted'] + $denied(self::PERSON));
        $this->assertSame(2, DB::table('security_events')->where('action', 'access.decision.allowed')->count(), 'erlaubte Zugriffe stehen einzeln');
        $this->assertSame(0, AccessAudit::flushDenied(), 'das Fenster läuft noch');

        $this->travel(61)->minutes();
        AccessAudit::write($denied(self::PERSON));   // neues Fenster schliesst das alte ab
        $summary = DB::table('security_events')->where('action', 'access.decision.denied')->get()
            ->filter(fn (object $row): bool => str_contains((string) $row->details, 'repeated'))->sole();
        $details = json_decode((string) $summary->details, true);
        $this->assertSame([4, 'pupils.read', self::PERSON], [$details['repeated'], $details['ability'], $summary->actor_id]);
        $this->assertSame(5, $count());
        AccessAudit::write($denied(self::PERSON));
        $this->travel(61)->minutes();
        $this->assertSame(1, AccessAudit::flushDenied(), 'der tägliche Befehl schliesst offene Fenster ab');
        $this->assertSame(0, AccessAudit::flushDenied());
        $this->assertSame(6, $count());

        // Kontolöschung: offene Zähler des Kontos verfallen, ohne einen neuen Eintrag mit dem Konto zu erzeugen
        AccessAudit::write($denied(self::PERSON));
        AccessAudit::write($denied(self::PERSON));
        SecurityLog::forget(self::PERSON);
        $this->travel(61)->minutes();
        $this->assertSame(0, AccessAudit::flushDenied());
        $this->assertSame(7, $count());
        $this->assertSame(0, DB::table('security_events')->where('actor_id', self::PERSON)->count());

        config(['eduksx.security_log.denied_window_minutes' => 0]);
        AccessAudit::write($denied(self::PERSON));
        AccessAudit::write($denied(self::PERSON));
        $this->assertSame(9, $count(), 'ohne Zeitfenster steht jede Ablehnung einzeln');
        $this->assertTrue(SecurityLog::verify()['valid']);
    }
}
