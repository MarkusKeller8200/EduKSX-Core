<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\AuditLog;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\PlatformAudit;
use EduKSX\Core\Access\PlatformAuditReported;
use EduKSX\Core\Access\PlatformClaim;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Security\AuditPurpose;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityLogReader;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\System\SystemChecks;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Sicherheitsprotokoll ohne Organisation lesen, Auskunft und Export (#329; K3, K6 von #188; R45, E47) mit den festen
 * Rechten des Core (Architektur RO16, PP1–PP12; #343). Nur erfundene Referenzen und Geschäftsnummern.
 */
final class AuditLogPlatformTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const PERSON = '0193a1b2-0000-7000-8000-0000000000b1';

    private const OTHER = '0193a1b2-0000-7000-8000-0000000000b2';

    private const CASE = 'ISV-2026-0042';

    /** @var list<array{0: string, 1: string, 2: int}> */
    private array $reported = [];

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-assignments');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'glossary');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $app['config']->set('eduksx.access', self::manifest());
        $app['config']->set('eduksx.access_platform.operator_role', 'platform_admin');
        $app['config']->set('eduksx.access_platform.audit_enabled', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        PlatformAssignments::installOperator('betrieb-1', 'GS-2026-17');
        PlatformAssignments::installOperator('betrieb-2', 'GS-2026-17');
        $id = PlatformAssignments::request(Assignment::PERSON, 'pruefer-1', PlatformAudit::ROLE, CarbonImmutable::now('UTC')->addMonths(6), 'betrieb-1', true);
        PlatformAssignments::approve($id, 'betrieb-2', true);
        Event::listen(PlatformAuditReported::class, function (PlatformAuditReported $event): void {
            $this->reported[] = [$event->kind, $event->purpose, $event->entries];
        });

        // Einträge ohne Organisation und einer Organisation, je mit derselben Person
        SecurityLog::step('auth.account_locked', ['type' => 'account', 'id' => self::PERSON], 'ok', null, ['attempts' => 5], null, new Actor('user', self::OTHER));
        SecurityLog::step('auth.second_factor_changed', null, 'ok', null, [], null, new Actor('user', self::PERSON));
        SecurityLog::step('access.assignment.granted', ['type' => 'account', 'id' => self::PERSON], 'ok', self::ORG, [], null, new Actor('user', self::OTHER));
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        $platform = ['inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'category' => 'technical',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => true, 'expiry_required' => true,
            'audit' => true, 'scope_types' => [], 'context' => 'platform'];

        return [
            'schema' => 2,
            'mode' => 'hybrid',
            'abilities' => [
                'terms.read' => ['inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
                    'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false, 'expiry_required' => false,
                    'audit' => true, 'scope_types' => ['organization'], 'label' => 'Begriffe lesen', 'context' => 'organization'],
                'platform.manage' => [...$platform, 'label' => 'Plattform verwalten'],
                'reports.read' => [...$platform, 'label' => 'Berichte der Plattform lesen'],
            ],
            'roles' => ['reader' => ['terms.read'], 'reporter' => ['reports.read'], 'platform_admin' => ['platform.manage']],
            'function_roles' => ['pedagogy.teacher' => ['reader']],
        ];
    }

    private static function claim(string $subject, bool $fresh = true): PlatformClaim
    {
        return LocalClaim::forPlatform($subject, $fresh ? CarbonImmutable::now()->getTimestamp() - 30 : null);
    }

    /** @return list<string> */
    private static function results(string $action): array
    {
        return array_map(strval(...), DB::table(SecurityLog::table())->where('action', $action)->orderBy('id')->pluck('result')->all());
    }

    /** #329, K3: Einträge ohne Organisation lassen sich filtern und blättern; Einträge einer Organisation nie. */
    public function test_platform_entries_never_show_an_organization(): void
    {
        $all = SecurityLogReader::platformPage(['action' => 'auth.']);
        $this->assertSame(['auth.second_factor_changed', 'auth.account_locked'], array_column($all['entries'], 'action'));

        $filtered = SecurityLogReader::platformPage(['action' => 'auth.account_'], 1, 1);
        $this->assertSame(['auth.account_locked'], array_column($filtered['entries'], 'action'));
        $this->assertFalse($filtered['more']);
        $this->assertTrue(SecurityLogReader::platformPage([], 1, 1)['more']);
        $this->assertSame(['auth.account_locked', 'auth.second_factor_changed'], array_column(SecurityLogReader::platformAll(['action' => 'auth.'])['entries'], 'action'));
        $this->assertNotContains('access.assignment.granted', array_column(SecurityLogReader::platformAll()['entries'], 'action'));
        // die Organisation sieht ihre eigenen, nie die der Plattform
        $this->assertSame(['access.assignment.granted'], array_column(SecurityLogReader::page(self::ORG, new AuditPurpose(AuditPurpose::INCIDENT, 'ISV-2026-0014'))['entries'], 'action'));

        $this->expectException(InvalidArgumentException::class);
        SecurityLogReader::platformPage(['organization_id' => self::ORG]);
    }

    /** #329, K6: Die Auskunft findet die Person als handelnde und als Ziel, ohne Angaben Dritter; die Organisation bleibt getrennt. */
    public function test_platform_subject_without_third_parties(): void
    {
        $result = SecurityLogReader::platformSubject(self::PERSON);

        $this->assertTrue($result['complete']);
        $this->assertSame([['auth.second_factor_changed', 'actor'], ['auth.account_locked', 'target']],
            array_map(fn (array $e): array => [$e['action'], $e['role']], $result['entries']));
        $this->assertSame(['occurred_at', 'action', 'role', 'result'], array_keys($result['entries'][0]));   // keine Angaben, keine Gegenseite
        $this->assertSame(['access.assignment.granted'], array_column(SecurityLogReader::subject(self::ORG, new AuditPurpose(AuditPurpose::INCIDENT, 'ISV-2026-0014'), self::PERSON)['entries'], 'action'));
    }

    /** RO16 PP1, PP2: Liste, Auskunft und Export mit festen Rechten, Zweck und Geschäftsnummer; ohne Organisation im Protokoll; gemeldet (PP7). */
    public function test_reading_with_fixed_rights_purpose_and_case_is_logged_and_reported(): void
    {
        $page = AuditLog::platformEntries(self::claim('pruefer-1'), PlatformAudit::INCIDENT, self::CASE, ['action' => 'auth.']);
        $this->assertCount(2, $page['entries']);
        $this->assertCount(2, AuditLog::platformSubject(self::claim('pruefer-1'), PlatformAudit::SUBJECT_ACCESS, self::CASE, self::PERSON)['entries']);
        $export = AuditLog::platformExport(self::claim('pruefer-1'), PlatformAudit::SUPERVISION, self::CASE, ['action' => 'auth.'], 'Nachweis für die Aufsicht');
        $this->assertCount(2, $export['rows']);
        $this->assertCount(count(AuditLog::HEADER), $export['rows'][0]);
        $this->assertTrue(CarbonImmutable::parse($export['generated_at'])->addDays(7)->equalTo(CarbonImmutable::parse($export['delete_by'])), 'Frist der Exportdatei (PP11)');

        foreach (['access.audit.viewed', 'access.audit.disclosed', 'access.audit.exported'] as $action) {
            $this->assertSame(['ok'], self::results($action), $action);
            $row = DB::table(SecurityLog::table())->where('action', $action)->sole();
            $this->assertNull($row->organization_id);
            $details = json_decode((string) $row->details, true);
            $this->assertSame(self::CASE, $details['case']);
            $this->assertArrayHasKey($details['purpose'], PlatformAudit::PURPOSES);
        }
        $this->assertSame(self::PERSON, DB::table(SecurityLog::table())->where('action', 'access.audit.disclosed')->value('target_id'));
        // nur Art, Zweck und Anzahl, nie Konto oder Geschäftsnummer (PP7)
        $this->assertSame([['disclosure', PlatformAudit::SUBJECT_ACCESS, 2], ['export', PlatformAudit::SUPERVISION, 2]], $this->reported);
        $this->assertSame(['viewed' => ['incident' => 1], 'disclosed' => ['subject_access' => 1], 'exported' => ['supervision' => 1]],
            PlatformAudit::accesses(CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay()));
    }

    /** PP11 (#683): Der Core legt keine Exportdatei ab; eine Frist braucht nur, was das Modul selbst speichert. */
    public function test_export_leaves_no_file_behind(): void
    {
        $files = fn (): array => array_map(fn ($f): string => $f->getPathname(), File::allFiles(storage_path(), true));
        $before = $files();
        $export = AuditLog::platformExport(self::claim('pruefer-1'), PlatformAudit::SUPERVISION, self::CASE, [], 'Nachweis für die Aufsicht');

        $this->assertNotSame([], $export['rows']);
        $this->assertSame([], array_values(array_diff($files(), $before)));
    }

    /** PP1, PP2, E65: ohne Rolle, ohne frischen zweiten Faktor, ohne Zweck oder Geschäftsnummer abgewiesen; jede Ablehnung im Protokoll. */
    public function test_refused_without_role_fresh_factor_purpose_or_case(): void
    {
        foreach ([fn () => AuditLog::platformEntries(self::claim('fremd-9'), PlatformAudit::INCIDENT, self::CASE),
            fn () => AuditLog::platformEntries(self::claim('pruefer-1', false), PlatformAudit::INCIDENT, self::CASE),
            fn () => AuditLog::platformEntries(self::claim('pruefer-1'), 'leistung', self::CASE),       // Leistungskontrolle ist kein Zweck
            fn () => AuditLog::platformEntries(self::claim('pruefer-1'), PlatformAudit::INCIDENT, 'Anna Muster'),
            fn () => AuditLog::platformExport(self::claim('pruefer-1', false), PlatformAudit::INCIDENT, self::CASE, [], 'Vorfall'),
        ] as $step) {
            try {
                $step();
                $this->fail('Erwartet: abgewiesen.');
            } catch (AssignmentRefused) {
            }
        }
        $this->assertSame(['denied', 'denied', 'denied', 'denied'], self::results('access.audit.viewed'));
        $this->assertSame(['denied'], self::results('access.audit.exported'));
        $this->assertStringNotContainsString('Anna Muster', (string) json_encode(DB::table(SecurityLog::table())->get()->all()));
        $this->assertSame([], $this->reported);
    }

    /** PP12: Ab Werk aus; ohne Schalter weder Liste noch Auskunft noch Auskunft zu zweit. */
    public function test_switch_off_refuses_everything(): void
    {
        config(['eduksx.access_platform.audit_enabled' => false]);
        foreach ([fn () => AuditLog::platformEntries(self::claim('pruefer-1'), PlatformAudit::INCIDENT, self::CASE),
            fn () => AuditLog::platformSubject(self::claim('pruefer-1'), PlatformAudit::SUBJECT_ACCESS, self::CASE, self::PERSON),
            fn () => PlatformAudit::requestDisclosure(self::claim('betrieb-1'), self::PERSON, self::CASE),
        ] as $step) {
            try {
                $step();
                $this->fail('Erwartet: abgewiesen.');
            } catch (AssignmentRefused $e) {
                $this->assertStringContainsString('PP12', implode(' ', $e->problems));
            }
        }
        config(['eduksx.system.checks' => ['platform_audit']]);
        $this->assertSame([['ok', 'Lesen nach RO16']], array_map(fn ($c): array => [$c->status, $c->name], SystemChecks::run()));
    }

    /** PP3, Auflage G1: keine Suche nach Personen; Kennungen ohne UUID, freier Text und Geschäftsnummern nie in Liste und Export. */
    public function test_list_and_export_never_search_persons_or_show_identifiers(): void
    {
        SecurityLog::step('auth.login_failed', ['type' => 'account', 'id' => 'anmeldename-7'], 'denied', null, ['by' => 'anmeldename-7', 'attempts' => 3, 'note' => 'Frei Text', 'holder' => 'amuster'], 'Freitext Grund', Actor::system());
        AuditLog::platformEntries(self::claim('pruefer-1'), PlatformAudit::INCIDENT, self::CASE);

        $page = AuditLog::platformEntries(self::claim('pruefer-1'), PlatformAudit::INCIDENT, self::CASE, ['action' => 'a']);
        $export = AuditLog::platformExport(self::claim('pruefer-1'), PlatformAudit::INCIDENT, self::CASE, [], 'Vorfall');
        $shown = (string) json_encode([$page, $export]);
        foreach (['anmeldename-7', 'amuster', 'Frei Text', 'Freitext Grund', self::CASE] as $hidden) {
            $this->assertStringNotContainsString($hidden, $shown, $hidden);
        }
        $failed = array_values(array_filter($page['entries'], fn (array $e): bool => $e['action'] === 'auth.login_failed'))[0];
        $this->assertSame(['account', null, ['attempts' => 3]], [$failed['target_type'], $failed['target_id'], $failed['details']]);

        foreach ([['actor_id' => self::PERSON], ['target' => ['type' => 'account', 'id' => self::PERSON]]] as $filter) {
            try {
                AuditLog::platformEntries(self::claim('pruefer-1'), PlatformAudit::INCIDENT, self::CASE, $filter);
                $this->fail('Erwartet: abgewiesen.');
            } catch (InvalidArgumentException) {
            }
        }
    }

    /** PP5 bei der Vergabe: Betriebsrolle und Informationssicherheit schliessen sich aus, auch 12 Monate nach dem Ende. */
    public function test_separation_at_grant_in_both_directions_with_karenz(): void
    {
        $until = CarbonImmutable::now('UTC')->addMonths(6);
        foreach ([fn () => PlatformAssignments::request(Assignment::PERSON, 'betrieb-1', PlatformAudit::ROLE, $until, 'betrieb-2', true),
            fn () => PlatformAssignments::request(Assignment::PERSON, 'pruefer-1', 'platform_admin', $until, 'betrieb-2', true),
            fn () => PlatformAssignments::request(Assignment::SERVICE, 'dienst-1', PlatformAudit::ROLE, $until, 'betrieb-2', true),
        ] as $step) {
            try {
                $step();
                $this->fail('Erwartet: abgewiesen.');
            } catch (AssignmentRefused) {
            }
        }

        // ehemalige Betriebsperson: entzogen vor 6 Monaten → noch gesperrt; vor 13 Monaten → frei
        self::assignment('ehemals-1', 'platform_admin', 'revoked', CarbonImmutable::now('UTC')->subMonths(6));
        $this->assertNotNull(PlatformAudit::separationProblem('ehemals-1', PlatformAudit::ROLE));
        self::assignment('ehemals-2', 'platform_admin', 'revoked', CarbonImmutable::now('UTC')->subMonths(13));
        $this->assertNull(PlatformAudit::separationProblem('ehemals-2', PlatformAudit::ROLE));
        $this->assertNull(PlatformAudit::separationProblem('ehemals-1', 'reporter'));
        $this->assertNotContains('error', array_column(PlatformAudit::health(), 0));
    }

    /** E47, PP5 beim Zugriff: Wer die Betriebsrolle hat oder bis vor 12 Monaten hatte, liest nie, auch mit der Rolle. */
    public function test_operator_never_reads_also_within_karenz(): void
    {
        self::assignment('ehemals-1', 'platform_admin', 'revoked', CarbonImmutable::now('UTC')->subMonths(3));
        self::assignment('ehemals-1', PlatformAudit::ROLE, 'active', null);   // an der Vergabe vorbei (z. B. aus Ident)
        self::assignment('betrieb-1', PlatformAudit::ROLE, 'active', null);

        foreach (['betrieb-1', 'ehemals-1'] as $subject) {
            try {
                AuditLog::platformEntries(self::claim($subject), PlatformAudit::INCIDENT, self::CASE);
                $this->fail('Erwartet: abgewiesen.');
            } catch (AssignmentRefused $e) {
                $this->assertStringContainsString('PP5', implode(' ', $e->problems));
            }
        }
        $this->assertSame(['denied', 'denied'], self::results('access.audit.viewed'));
    }

    /** Datenminimierung: Eine handelnde Kennung mit «@» oder Leerzeichen kommt nie ins Protokoll. */
    public function test_invalid_actor_is_refused_without_log(): void
    {
        // Ein gelesener Claim trägt nie eine solche Kennung (Schema); die Prüfung im Protokoll ist die zweite Sperre.
        $valid = self::claim('pruefer-1');
        $claim = (new \ReflectionClass(PlatformClaim::class))->newInstanceWithoutConstructor();
        (new \ReflectionMethod(PlatformClaim::class, '__construct'))->invoke($claim, 'anna@example.org', $valid->version, $valid->expiresAt, $valid->entries, null, $valid->authenticatedAt, $valid->secondFactor, $valid->actor);
        try {
            AuditLog::platformEntries($claim, PlatformAudit::INCIDENT, self::CASE);
            $this->fail('Erwartet: abgewiesen.');
        } catch (AssignmentRefused) {
        }
        $this->assertSame([], self::results('access.audit.viewed'));
        $this->assertStringNotContainsString('example.org', (string) json_encode(DB::table(SecurityLog::table())->pluck('details')->all()));
    }

    /** PP9: Die Auskunft nimmt die Schritte zu den eigenen Plattformrollen dazu, ohne Kennungen Dritter; nur die Auskunft (Auflage G8). */
    public function test_disclosure_includes_own_platform_roles_without_third_parties(): void
    {
        $result = AuditLog::platformSubject(self::claim('pruefer-1'), PlatformAudit::SUBJECT_ACCESS, self::CASE, 'pruefer-1');

        $this->assertTrue($result['complete']);
        $this->assertSame([['access.platform.approved', 'subject'], ['access.platform.requested', 'subject']],
            array_map(fn (array $e): array => [$e['action'], $e['role']], array_values(array_filter($result['entries'], fn (array $e): bool => str_starts_with($e['action'], 'access.platform.')))));
        $this->assertStringNotContainsString('betrieb-', (string) json_encode($result));
        $this->assertSame([[PlatformAudit::ROLE, 'active']], array_map(fn (array $r): array => [$r['role'], $r['state']], $result['platform_roles']));
        $this->assertSame([], $result['proposals']);
        // die Auskunft einer Organisation bleibt ohne Plattformrollen
        $this->assertSame([], SecurityLogReader::subject(self::ORG, new AuditPurpose(AuditPurpose::INCIDENT, 'ISV-2026-0014'), 'pruefer-1')['entries']);

        config(['eduksx.access_assignments.retention_years' => 2]);
        $this->assertFalse(SecurityLogReader::platformSubject('pruefer-1')['complete'], 'Zuweisungen vor den Einträgen gelöscht');
    }

    /** PP6, Auflage G3: Ohne dritte Person gibt der Betrieb Auskunft nur zu zweit; der Vorgang wird gelöscht. */
    public function test_two_person_disclosure_without_third_person(): void
    {
        // solange jemand die Rolle hat, gibt diese Person Auskunft
        try {
            PlatformAudit::requestDisclosure(self::claim('betrieb-1'), self::PERSON, self::CASE);
            $this->fail('Erwartet: abgewiesen.');
        } catch (AssignmentRefused) {
        }
        DB::table(PlatformAssignments::TABLE)->where('subject', 'pruefer-1')->update(['state' => 'revoked', 'ended_at' => CarbonImmutable::now('UTC'), 'ended_by_id' => 'betrieb-1']);

        $id = PlatformAudit::requestDisclosure(self::claim('betrieb-1'), self::PERSON, self::CASE);
        $this->assertSame(1, PlatformAudit::openRequests());
        foreach ([fn () => PlatformAudit::confirmDisclosure(self::claim('betrieb-1'), $id),    // nie die antragstellende Person
            fn () => PlatformAudit::confirmDisclosure(self::claim('betrieb-2', false), $id),    // frischer zweiter Faktor
            fn () => PlatformAudit::confirmDisclosure(self::claim('pruefer-1'), $id),           // nur der Betrieb
        ] as $step) {
            try {
                $step();
                $this->fail('Erwartet: abgewiesen.');
            } catch (AssignmentRefused) {
            }
        }
        $result = PlatformAudit::confirmDisclosure(self::claim('betrieb-2'), $id);
        $this->assertSame([[], []], [$result['platform_roles'], $result['proposals']]);   // F129
        // die Auskunft nennt auch die Zugriffe auf das Protokoll zu diesem Konto
        $this->assertContains('auth.account_locked', array_column($result['entries'], 'action'));
        $this->assertContains('access.audit.disclosure_requested', array_column($result['entries'], 'action'));
        $this->assertSame(0, DB::table(PlatformAudit::REQUESTS)->count());
        $this->assertSame([['disclosure', PlatformAudit::SUBJECT_ACCESS, count($result['entries'])]], $this->reported);
        $this->assertSame('sensitive', SecurityRetention::category('access.audit.disclosure_requested'));

        // abgelehnt und verfallen: gelöscht
        $other = PlatformAudit::requestDisclosure(self::claim('betrieb-2'), self::OTHER, 'ISV-2026-0050');
        PlatformAudit::rejectDisclosure(self::claim('betrieb-1'), $other);
        PlatformAudit::requestDisclosure(self::claim('betrieb-2'), self::OTHER, 'ISV-2026-0051');
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addHours(25));
        $this->assertSame(1, PlatformAudit::prune());
        $this->assertSame(0, DB::table(PlatformAudit::REQUESTS)->count());
        $this->assertSame(['denied', 'ok', 'ok', 'ok'], self::results('access.audit.disclosure_requested'));
        $this->assertSame(['ok'], self::results('access.audit.disclosure_rejected'));
    }

    /** PP1, PP4: Name von Rolle und Rechten gehören dem Core; Meldung ohne Empfänger ist ein Fehler (Auflage G5). */
    public function test_reserved_names_and_missing_receiver_are_reported(): void
    {
        $manifest = self::manifest();
        $manifest['roles'][PlatformAudit::ROLE] = ['reports.read'];
        $this->assertNotSame([], PlatformAudit::reservedProblems($manifest));
        $this->assertNotSame([], AccessManifest::problems($manifest));
        $this->assertSame([], AccessManifest::problems(self::manifest()));
        $this->assertContains(PlatformAudit::ROLE, PlatformAssignments::roles());
        config(['eduksx.access_platform.operator_role' => PlatformAudit::ROLE]);
        $this->assertNull(PlatformAssignments::operatorRole());

        // FP3: wer die Rolle des Core hat, vergibt keine fachlichen Plattformrollen
        $granting = self::manifest();
        $granting['abilities']['platform.grant'] = [...$granting['abilities']['platform.manage'], 'category' => 'access', 'label' => 'Fachliche Plattformrollen vergeben'];
        $granting['abilities']['reports.read']['category'] = 'functional';
        $granting['roles']['granter'] = ['platform.grant'];
        $granting['functional_platform_roles'] = ['reporter'];
        config(['eduksx.access' => $granting, 'eduksx.access_platform.grant_ability' => 'platform.grant', 'eduksx.access_platform.operator_role' => 'platform_admin']);
        $this->assertSame([], AccessManifest::problems($granting));
        self::assignment('pruefer-1', 'granter', 'active', null);
        self::assignment('vergabe-1', 'granter', 'active', null);
        $this->assertNotNull(PlatformAssignments::grantAbility());
        $this->assertTrue(PlatformAssignments::isGranter('vergabe-1'));
        $this->assertFalse(PlatformAssignments::isGranter('pruefer-1'));

        Event::forget(PlatformAuditReported::class);
        $this->assertContains('error', array_column(PlatformAudit::health(), 0));
    }

    /** PP8, Auflage G9: Abgewiesen ohne gültige Organisation: mit Merkmal, der Wert selbst nie. */
    public function test_denied_without_valid_organization_is_marked(): void
    {
        AccessAudit::toSecurityLog();
        $this->assertTrue(AccessAudit::write(['ability' => 'terms.read', 'allowed' => false, 'reason' => 'no_path', 'assignments' => [], 'actor' => 'person',
            'subject' => self::PERSON, 'organization_id' => 'schule-nord-ungueltig', 'configuration_version' => null, 'context' => 'organization']));
        $this->assertTrue(AccessAudit::write(['ability' => 'reports.read', 'allowed' => false, 'reason' => 'no_path', 'assignments' => [], 'actor' => 'person',
            'subject' => self::OTHER, 'organization_id' => null, 'configuration_version' => null, 'context' => 'platform']));

        $rows = DB::table(SecurityLog::table())->where('action', 'access.decision.denied')->orderBy('id')->get();
        $this->assertNull($rows[0]->organization_id);
        $this->assertTrue(json_decode((string) $rows[0]->details, true)['organization_invalid']);
        $this->assertArrayNotHasKey('organization_invalid', json_decode((string) $rows[1]->details, true));
        // ohne angegebene Organisation (z. B. ohne verwertbaren Claim) kein Merkmal (Auflage H2)
        $this->assertTrue(AccessAudit::write(['ability' => 'terms.read', 'allowed' => false, 'reason' => 'no_path', 'assignments' => [], 'actor' => 'person',
            'subject' => self::PERSON, 'organization_id' => null, 'configuration_version' => null, 'context' => 'organization']));
        $last = DB::table(SecurityLog::table())->where('action', 'access.decision.denied')->orderByDesc('id')->first();
        $this->assertArrayNotHasKey('organization_invalid', json_decode((string) $last->details, true));
        $this->assertStringNotContainsString('schule-nord', (string) json_encode(DB::table(SecurityLog::table())->get()->all()));
    }

    private static function assignment(string $subject, string $role, string $state, ?CarbonImmutable $ended): void
    {
        $now = CarbonImmutable::now('UTC');
        $from = ($ended ?? $now)->subMonths(6);
        DB::table(PlatformAssignments::TABLE)->insert([
            'id' => (string) Str::uuid7(), 'actor' => 'person', 'subject' => $subject, 'role' => $role,
            'valid_from' => $from->format('Y-m-d H:i:s'), 'valid_until' => ($ended === null ? $now->addMonths(6) : $ended->addMonths(6))->format('Y-m-d H:i:s'),
            'state' => $state, 'requested_by_id' => 'system', 'reference' => 'GS-2026-1', 'decided_by_id' => null, 'decided_at' => null,
            'ended_by_id' => $ended === null ? null : 'betrieb-2', 'ended_at' => $ended?->format('Y-m-d H:i:s'), 'reviewed_at' => $now->format('Y-m-d H:i:s'),
            'tier' => 'standard', 'created_at' => $now->format('Y-m-d H:i:s'), 'updated_at' => $now->format('Y-m-d H:i:s'),
        ]);
    }
}
