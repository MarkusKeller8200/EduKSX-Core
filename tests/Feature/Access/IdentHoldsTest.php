<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\AuditHolds;
use EduKSX\Core\Access\ClaimAuthority;
use EduKSX\Core\Access\ProcessingRestrictionRefused;
use EduKSX\Core\Access\ProcessingRestrictions;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Events\IdentAccountEvents;
use EduKSX\Core\Federation\FederationAudit;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Security\AuditPurpose;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityLogReader;
use EduKSX\Core\Testing\ReleasedState;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Halt und eingeschränkte Bearbeitung im Betrieb mit Ident (EduKSX-Architektur KONZEPT-ROLLEN §8a HI1–HI10, §8c
 * EA2–EA10; KONZEPT-IDENT IA8; Core #320, #339): Recht und Person aus dem geprüften Claim der Anfrage, zweiter Faktor
 * aus dem Token, Schulpräsidium nur mit der Besetzung «eine» von Ident. Jeder Test nennt die Regel, die er belegt
 * (R35). Nur erfundene Referenzen.
 */
final class IdentHoldsTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const IDENT = 'https://ident.example.test';

    /** Kennungen aus Ident: keine UUID, Gross- und Kleinschreibung zählt (HI3). */
    private const ISV = 'Sub-ISV-1';

    private const DSB = 'sub-dsb-2';

    private const PRESIDENT = 'sub-praesidium-3';

    private const TARGET = 'Sub-Betroffen-4';

    private const RECORD = '0193a1b2-0000-7000-8000-0000000000e1';

    private const SCOPES = ['class' => ['class-3a']];

    private static int $version = 0;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-assignments');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/processing-restrictions');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/federation');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.access_admin.enabled', true);
        $app['config']->set('eduksx.access_admin.middleware', ['web']);
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', false);
        $app['config']->set('eduksx.access_state.ident_url', self::IDENT);
        $app['config']->set('eduksx.access_state.token', 'dienst-token');
        $ability = [
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'level', 'class'],
            'label' => 'Lernende lesen',
        ];
        $app['config']->set('eduksx.access', [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'pupils.read' => $ability,
                'pupils.restrict_processing' => [...$ability, 'inheritable' => false, 'delegable' => false, 'protection' => 'privileged',
                    'step_up' => true, 'label' => 'Bearbeitung von Lernenden einschränken'],
            ],
            'roles' => ['reader' => ['pupils.read'], 'restrictor' => ['pupils.restrict_processing', 'pupils.read']],
            'function_roles' => [
                'governance.security_officer' => ['reader'], 'governance.data_protection_officer' => ['reader'],
                'board.president' => ['reader'], 'governance.subject_access' => ['restrictor'],
            ],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        self::$version = 0;
        self::state();
        $this->fakeIdent();
        Event::listen(MessageLogged::class, function (MessageLogged $m): void {
            $this->logged[] = $m->message.' '.json_encode($m->context);
        });
        // Einträge der betroffenen Person im Protokoll des Moduls (Kennung aus Ident nur in den Angaben)
        SecurityLog::step('login.failed', null, 'failed', self::ORG, ['by' => self::TARGET], null, new Actor('user', null));
        SecurityLog::step('login.failed', null, 'failed', self::ORG, ['by' => strtolower(self::TARGET)], null, new Actor('user', null));
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * Aktueller Sperrstand von Ident (R38, E56).
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $entries  [Art, Wirkung, ID]
     */
    private static function state(array $entries = [], string $configuration = '42'): void
    {
        self::$version++;
        AccessState::applyState([
            'organization_id' => self::ORG, 'module' => 'registry', 'security_version' => self::$version,
            'configuration_version' => $configuration, 'generated_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'), 'complete' => true, 'released' => ReleasedState::of(),
            'entries' => array_map(fn (array $e): array => ['kind' => $e[0], 'effect' => $e[1], 'id' => $e[2], 'security_version' => self::$version, 'effective_at' => '2026-12-18T07:00:00Z'], $entries),
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function entry(string $source, string $assignment, string $role = 'reader', array $extra = []): array
    {
        return [...['role' => $role, 'scopes' => ['organization' => self::ORG], 'inherited' => false, 'assignment' => $assignment, 'source_role' => $source], ...$extra];
    }

    /**
     * Geprüfter Claim der Anfrage (wie `ResolveIdentClaims`).
     *
     * @param  list<array<string, mixed>>  $entries
     */
    private static function claim(string $subject, array $entries, bool $fresh = true, bool $inRequest = true, string $version = '42'): RoleClaim
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $claims = [
            'iss' => self::IDENT, 'sub' => $subject, 'aud' => 'registry', 'iat' => $now - 10, 'exp' => $now + 290,
            'eduksx_orgs' => [['id' => self::ORG, 'name' => 'Schule Beispiel']],
            'eduksx_roles' => ['organization_id' => self::ORG, 'version' => $version, 'actor' => 'person', 'modules' => ['registry' => $entries]],
        ];
        if ($fresh) {
            $claims['auth_time'] = $now - 60;
            $claims['amr'] = ['mfa'];
        }
        $claim = RoleClaim::read($claims, 'registry', self::ORG, 'registry', CarbonImmutable::now());
        if ($inRequest) {
            request()->attributes->set(AccessGates::ROLE_CLAIM, $claim);
        }

        return $claim;
    }

    private static function isv(bool $fresh = true): RoleClaim
    {
        return self::claim(self::ISV, [self::entry('governance.security_officer', 'a-isv')], $fresh);
    }

    private static function dsb(bool $fresh = true): RoleClaim
    {
        return self::claim(self::DSB, [self::entry('governance.data_protection_officer', 'a-dsb')], $fresh);
    }

    private static function president(bool $fresh = true): RoleClaim
    {
        return self::claim(self::PRESIDENT, [self::entry('board.president', 'a-praes')], $fresh);
    }

    /** @return array<string, mixed> */
    private static function place(): array
    {
        return ['case_ref' => 'ISV-2026-014', 'kind' => SecurityHolds::INCIDENT, 'actor_id' => self::TARGET, 'review_on' => '2027-03-01'];
    }

    /** @return list<string> */
    private static function refused(callable $step): array
    {
        try {
            $step();
        } catch (AssignmentRefused|ProcessingRestrictionRefused $e) {
            return $e->problems;
        }

        return [];
    }

    /**
     * Antwort von Ident auf die Abfrage der Besetzung (IA8); prüft dabei die Anfrage.
     *
     * @param  array<string, mixed>  $override
     */
    private function staffing(string $level, bool $withdrawn = false, array $override = [], int $status = 200): void
    {
        $this->answer = [$level, $withdrawn, $override, $status];
    }

    /** @var list<string> Meldungen im Anwendungsprotokoll (zur Diagnose) */
    private array $logged = [];

    /** @var array{0: string, 1: bool, 2: array<string, mixed>, 3: int} */
    private array $answer = ['none', false, [], 200];

    /** Ident einmal vortäuschen; die Antwort wählt {@see staffing()}. */
    private function fakeIdent(): void
    {
        Http::fake([self::IDENT.'/api/v1/access/staffing' => function (HttpRequest $request) {
            [$level, $withdrawn, $override, $status] = $this->answer;
            $body = $request->data();

            return Http::response([...[
                'organization_id' => self::ORG, 'module' => 'registry', 'nonce' => $body['nonce'], 'level' => $level,
                'withdrawn_30d' => $withdrawn, 'generated_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'),
            ], ...$override], $status);
        }]);
    }

    /** EA8: An Ident gehen nur Organisation, Einmalwert und Rollen bzw. Recht, nie eine Kennung oder Geschäftsnummer (nachträglich geprüft, im Rückruf würde ein Fehler zur Antwort «nicht verfügbar»). */
    private function assertMinimalRequests(): void
    {
        $sent = Http::recorded();
        $this->assertNotSame([], $sent);
        foreach ($sent as [$request]) {
            $this->assertSame(['organization_id', 'nonce'], array_values(array_diff(array_keys($request->data()), ['roles', 'rights'])));
            foreach ([self::ISV, self::DSB, self::PRESIDENT, self::TARGET, 'ISV-2026-014', 'DS-2026-031', self::RECORD] as $never) {
                $this->assertStringNotContainsString($never, $request->body());
            }
        }
    }

    /** HI2, HI3, HI7: Antrag und Bestätigung mit Ident; die Kennung aus Ident gilt zeichengenau, auch in der Auswahl (P1). */
    public function test_hold_with_ident_needs_a_second_person(): void
    {
        $request = AuditHolds::request(self::ORG, self::isv(), AuditHolds::PLACE, self::place());
        $this->assertNotSame([], self::refused(fn () => AuditHolds::confirm(self::ORG, $request, self::isv())), 'eigener Antrag');

        $overview = AuditHolds::overview(self::ORG, self::dsb());
        $this->assertSame(['actor: '.self::TARGET, false], [$overview['requests'][0]['selection'], $overview['requests'][0]['own']]);
        $this->assertStringNotContainsString('a-isv', (string) json_encode($overview), 'der Merker erscheint nie');

        $hold = AuditHolds::confirm(self::ORG, $request, self::dsb());
        // nur der Eintrag mit genau dieser Kennung steht unter dem Halt
        $this->assertSame(1, DB::table('security_hold_entries')->where('security_hold_id', $hold)->count());
        $row = DB::table('security_hold_requests')->where('id', $request)->sole();
        $this->assertSame(['confirmed', null, self::ISV, self::DSB], [$row->state, $row->payload, $row->requested_by_id, $row->decided_by_id]);
        foreach (DB::table('security_events')->where('action', 'like', 'access.audit.hold%')->get() as $entry) {
            $this->assertStringNotContainsString('ISV-2026-014', (string) $entry->details);
        }
    }

    /** #428: Anmeldungen über Ident nennen das Konto im Modul. Der Halt auf die Kennung aus Ident erfasst sie, und die Person entscheidet auch dann nicht mit, wenn ihr Konto ausgewählt ist. */
    public function test_hold_covers_logins_through_ident(): void
    {
        config([
            'eduksx.federation.providers' => ['ident' => ['kind' => 'ident', 'issuer' => self::IDENT, 'client_id' => 'registry']],
        ]);
        $account = '0f1e2d3c-0000-4000-8000-000000000017';
        $dsb = '0f1e2d3c-0000-4000-8000-000000000018';
        IdentityLinks::link(new Identity('ident', self::IDENT, self::TARGET), $account);
        IdentityLinks::link(new Identity('ident', self::IDENT, self::DSB), $dsb);
        FederationAudit::record('login.succeeded', 'ident', $account, organizationId: self::ORG);
        FederationAudit::record('login.succeeded', 'ident', $account);
        FederationAudit::record('login.succeeded', 'ident', $dsb, organizationId: self::ORG);

        $hold = AuditHolds::confirm(self::ORG, AuditHolds::request(self::ORG, self::isv(), AuditHolds::PLACE, self::place()), self::dsb());
        $held = DB::table('security_hold_entries')->where('security_hold_id', $hold)->pluck('security_event_id')->all();
        $this->assertEqualsCanonicalizing(['login.failed', 'login.succeeded'], DB::table('security_events')->whereIn('id', $held)->pluck('action')->all());

        // die Auswahl nennt das Konto statt der Kennung: dieselben Einträge
        $byAccount = AuditHolds::confirm(self::ORG, AuditHolds::request(self::ORG, self::isv(), AuditHolds::PLACE, ['actor_id' => $account] + self::place()), self::dsb());
        $this->assertEqualsCanonicalizing($held, DB::table('security_hold_entries')->where('security_hold_id', $byAccount)->pluck('security_event_id')->all());

        $own = AuditHolds::request(self::ORG, self::isv(), AuditHolds::PLACE, ['actor_id' => $dsb, 'case_ref' => 'ISV-2026-015'] + self::place());
        $this->assertSame(['Wer in der Auswahl steht, entscheidet den Antrag nicht.'], self::refused(fn () => AuditHolds::confirm(self::ORG, $own, self::dsb())));
    }

    /** #434: Fehlt die Verknüpfung, warnt die Übersicht, dass der Halt nur eine Seite erfasst. */
    public function test_overview_marks_a_selection_without_link(): void
    {
        AuditHolds::request(self::ORG, self::isv(), AuditHolds::PLACE, self::place());
        $unlinked = fn (): array => array_column(AuditHolds::overview(self::ORG, self::dsb())['requests'], 'unlinked');
        $this->assertSame([false], $unlinked(), 'ohne Anmeldung über Ident keine Warnung');

        config(['eduksx.federation.providers' => ['ident' => ['kind' => 'ident', 'issuer' => self::IDENT, 'client_id' => 'registry']]]);
        $this->assertSame([true], $unlinked());

        IdentityLinks::link(new Identity('ident', self::IDENT, self::TARGET), '0f1e2d3c-0000-4000-8000-000000000017');
        $this->assertSame([false], $unlinked());
    }

    /** #434: Auskunft über Konto und Kennung zusammen, Kennung zeichengenau, Umfang genannt; nur diese Organisation. */
    public function test_disclosure_covers_account_and_ident_subject(): void
    {
        config(['eduksx.federation.providers' => ['ident' => ['kind' => 'ident', 'issuer' => self::IDENT, 'client_id' => 'registry']]]);
        $account = '0f1e2d3c-0000-4000-8000-000000000017';
        IdentityLinks::link(new Identity('ident', self::IDENT, self::TARGET), $account);
        FederationAudit::record('login.succeeded', 'ident', $account, organizationId: self::ORG);
        FederationAudit::record('login.succeeded', 'ident', $account);
        SecurityLog::step('access.x', null, 'ok', null, ['by' => self::TARGET], null, new Actor('user', null));

        foreach ([$account, strtoupper($account), self::TARGET] as $reference) {
            $who = IdentAccounts::of($reference);
            $own = SecurityLogReader::subject(self::ORG, new AuditPurpose(AuditPurpose::INCIDENT, 'ISV-2026-0014'), $who['account'], $who['subjects']);
            $this->assertSame(['login.succeeded', 'login.failed'], array_column($own['entries'], 'action'), $reference);   // die Kennung in anderer Schreibweise fehlt
            $this->assertSame(['actor', 'actor'], array_column($own['entries'], 'role'));
            $this->assertSame(['organization', true], [$own['scope'], $own['complete']]);
            $platform = SecurityLogReader::platformSubject($who['account'], $who['subjects']);
            $this->assertSame(['access.x', 'login.succeeded'], array_column($platform['entries'], 'action'));
            $this->assertSame('platform', $platform['scope']);
        }

        // ohne Verknüpfung nur die Angabe selbst, zeichengenau: die zweite Schreibweise ist eine andere Person
        IdentityLinks::forgetAccount($account);
        $who = IdentAccounts::of(self::TARGET);
        $this->assertFalse($who['linked']);
        $this->assertCount(1, SecurityLogReader::subject(self::ORG, new AuditPurpose(AuditPurpose::INCIDENT, 'ISV-2026-0014'), $who['account'], $who['subjects'])['entries']);
        config(['eduksx.federation.providers' => []]);
        $this->assertNull(IdentAccounts::of(self::TARGET)['linked']);
    }

    /** HI1, F18, F35: Das Recht gilt nur aus einem Eintrag der Vorlage für die ganze Organisation, nicht geerbt, nicht delegiert, nicht nur für das Modul. */
    public function test_hold_right_only_from_a_whole_organization_entry(): void
    {
        foreach ([
            'Organisations-Admin' => [self::entry('org_admin', 'a-1')],
            'geerbt' => [self::entry('governance.security_officer', 'a-2', 'reader', ['inherited' => true])],
            'delegiert' => [self::entry('governance.security_officer', 'a-3', 'reader', ['delegated' => true, 'delegated_from' => 'a-isv'])],
            'nur Modul' => [self::entry('governance.security_officer', 'a-4', 'reader', ['scopes' => ['organization' => self::ORG, 'module' => 'registry']])],
        ] as $case => $entries) {
            $this->assertNotSame([], self::refused(fn () => AuditHolds::request(self::ORG, self::claim('sub-x', $entries), AuditHolds::PLACE, self::place())), $case);
        }
        // ohne frischen zweiten Faktor, mit einem nicht übergebenen Claim, bei veraltetem Stand: kein Schritt (HI7, P7, R38)
        $this->assertNotSame([], self::refused(fn () => AuditHolds::request(self::ORG, self::isv(false), AuditHolds::PLACE, self::place())));
        $foreign = self::claim(self::ISV, [self::entry('governance.security_officer', 'a-isv')], inRequest: false);
        $this->assertNotSame([], self::refused(fn () => AuditHolds::request(self::ORG, $foreign, AuditHolds::PLACE, self::place())));
        $this->travel(5)->minutes();
        $this->assertNotSame([], self::refused(fn () => AuditHolds::request(self::ORG, self::isv(), AuditHolds::PLACE, self::place())), 'Stand veraltet');
        $this->assertSame(0, DB::table('security_hold_requests')->count());
        $this->assertSame(7, DB::table('security_events')->where('action', 'access.audit.hold_requested')->whereIn('result', ['denied', 'failed'])->count());
        // eine Konto-ID statt des Claims gibt es mit Ident nicht
        $this->expectException(Throwable::class);
        AuditHolds::request(self::ORG, self::ISV, AuditHolds::PLACE, self::place());
    }

    /** HI8, P3: Verliert die antragstellende Person das Recht (Sperre, Version), lässt sich der Antrag nur noch ablehnen. */
    public function test_request_of_a_person_without_the_right_can_only_be_rejected(): void
    {
        $request = AuditHolds::request(self::ORG, self::isv(), AuditHolds::PLACE, self::place());
        self::state([['assignment', 'revoked', 'a-isv']]);
        $this->assertNotSame([], self::refused(fn () => AuditHolds::confirm(self::ORG, $request, self::dsb())));
        self::state([], '43');
        $dsb = self::claim(self::DSB, [self::entry('governance.data_protection_officer', 'a-dsb')], version: '43');
        $this->assertNotSame([], self::refused(fn () => AuditHolds::confirm(self::ORG, $request, $dsb)), 'neue Version');
        $last = DB::table('security_events')->where('action', 'access.audit.hold_confirmed')->orderByDesc('id')->value('details');
        $this->assertFalse(json_decode((string) $last, true)['requester'] ?? null, 'abgewiesen, weil der Antrag zur alten Version gehört');
        self::state();
        AuditHolds::reject(self::ORG, $request, self::dsb());
        $this->assertSame('rejected', DB::table('security_hold_requests')->where('id', $request)->value('state'));
    }

    /** #422, F130: Die Seite «Schulpräsidium» in einer Sitzung über Ident: Rolle aus dem Claim, kein Formular zum Entsperren. */
    public function test_president_uses_the_page_with_ident(): void
    {
        $request = AuditHolds::request(self::ORG, self::isv(), AuditHolds::PLACE, self::place());
        app()->setLocale('de');
        $who = fn (): RoleClaim => self::president();
        Event::listen(RouteMatched::class, function (RouteMatched $event) use (&$who): void {
            $event->request->attributes->set(AccessGates::ROLE_CLAIM, $who());
        });
        $url = '/rechte/schulpraesidium';
        $this->get($url)->assertOk()->assertSee('Es ist kein Antrag offen.')->assertSee($request)->assertDontSee('ISV-2026-014')->assertDontSee(self::TARGET)->assertDontSee('entsperren');
        $this->post("{$url}/entsperren", ['konto' => 'konto-1'])->assertNotFound();

        $this->staffing('many');
        $this->post("{$url}/halt/{$request}")->assertRedirect($url)->assertSessionHasErrors('schritt');
        $this->staffing('one');
        $who = fn (): RoleClaim => self::president(false);
        $this->postJson("{$url}/halt/{$request}")->assertStatus(423)->assertHeader('Cache-Control', 'no-store, private');   // Bestätigung bei Ident nötig
        $who = fn (): RoleClaim => self::isv();
        $this->get($url)->assertForbidden();
        $this->post("{$url}/halt/{$request}")->assertForbidden();
        $this->assertSame('open', DB::table('security_hold_requests')->where('id', $request)->value('state'));

        $who = fn (): RoleClaim => self::president();
        $this->post("{$url}/halt/{$request}")->assertRedirect($url)->assertSessionHasNoErrors();
        $this->assertSame('confirmed', DB::table('security_hold_requests')->where('id', $request)->value('state'));
    }

    /** HI6, IA8, P4, P9: Das Schulpräsidium bestätigt nur, wenn Ident «eine» ohne Entzug meldet; sonst bleibt der Antrag offen, ohne Hinweis auf den Grund. */
    public function test_president_confirms_only_with_staffing_one(): void
    {
        $request = AuditHolds::request(self::ORG, self::isv(), AuditHolds::PLACE, self::place());
        $this->assertSame([['id' => $request, 'step' => 'place', 'kind' => 'incident', 'selection' => 'actor', 'review_on' => '2027-03-01', 'requested_at' => '2026-12-18T08:00:00Z']],
            AuditHolds::openForAuthority(self::ORG, self::president()), 'ohne Geschäftsnummer und ohne Auswahl');

        foreach ([['many', false, [], 200], ['none', false, [], 200], ['one', true, [], 200], ['one', false, ['nonce' => 'anderer-einmalwert-123'], 200],
            ['one', false, ['module' => 'glossary'], 200], ['one', false, ['count' => 1], 200], ['one', false, [], 503]] as [$level, $withdrawn, $override, $status]) {
            $this->staffing($level, $withdrawn, $override, $status);
            $problems = self::refused(fn () => AuditHolds::confirmAsApprovingAuthority(self::ORG, $request, self::president()));
            $this->assertNotSame([], $problems, "{$level}/{$status}");
            $this->assertStringNotContainsString('30 Tagen', implode(' ', $problems));
        }
        $this->assertNotSame([], self::refused(fn () => AuditHolds::confirmAsApprovingAuthority(self::ORG, $request, self::president(false))), 'zweiter Faktor');
        $both = self::claim(self::PRESIDENT, [self::entry('board.president', 'a-praes'), self::entry('governance.security_officer', 'a-p2')]);
        $this->assertNotSame([], self::refused(fn () => AuditHolds::confirmAsApprovingAuthority(self::ORG, $request, $both)), 'mit eigenem Recht als zweite Person');
        $this->assertSame('open', DB::table('security_hold_requests')->where('id', $request)->value('state'));

        $this->staffing('one');
        $this->assertSame(ClaimAuthority::ONE, ClaimAuthority::staffing(self::ORG, ['rights' => ['access.audit.hold']]), implode(' | ', $this->logged));
        AuditHolds::confirmAsApprovingAuthority(self::ORG, $request, self::president());
        $this->assertSame('confirmed', DB::table('security_hold_requests')->where('id', $request)->value('state'));
        $ok = DB::table('security_events')->where('action', 'access.audit.hold_confirmed')->where('result', 'ok')->sole();
        $this->assertSame(['authority' => true, 'staffing' => 'one'], array_intersect_key((array) json_decode((string) $ok->details, true), ['authority' => 1, 'staffing' => 1]));
        Http::assertSent(fn (HttpRequest $request): bool => ($request->data()['rights'] ?? null) === ['access.audit.hold']);
        $this->assertMinimalRequests();
    }

    /** P10, E102 f: Wer in der Auswahl eines Halts steht, entscheidet weder beim Setzen noch beim Verschieben oder Aufheben; eine UUID gilt nur in Kleinschrift. */
    public function test_selected_person_does_not_decide(): void
    {
        $selected = fn (): RoleClaim => self::claim(self::TARGET, [self::entry('governance.security_officer', 'a-target')]);
        $place = AuditHolds::request(self::ORG, self::isv(), AuditHolds::PLACE, self::place());
        $this->assertStringContainsString('Auswahl', implode(' ', self::refused(fn () => AuditHolds::confirm(self::ORG, $place, $selected()))));
        $this->assertStringContainsString('Auswahl', implode(' ', self::refused(fn () => AuditHolds::reject(self::ORG, $place, $selected()))));
        $hold = AuditHolds::confirm(self::ORG, $place, self::dsb());

        $release = AuditHolds::request(self::ORG, self::isv(), AuditHolds::RELEASE, ['hold_id' => $hold]);
        $this->assertStringContainsString('Auswahl', implode(' ', self::refused(fn () => AuditHolds::confirm(self::ORG, $release, $selected()))), 'Einträge unter dem Halt');
        $this->assertStringContainsString('Auswahl', implode(' ', self::refused(fn () => AuditHolds::reject(self::ORG, $release, $selected()))));
        AuditHolds::reject(self::ORG, $release, self::isv());   // zurückziehen geht immer
        $selectedDenied = DB::table('security_events')->where('result', 'denied')->pluck('details')
            ->filter(fn (mixed $d): bool => (json_decode((string) $d, true)['selected'] ?? false) === true)->count();
        $this->assertSame(4, $selectedDenied, 'jeder Versuch steht im Protokoll');

        $upper = [...self::place(), 'actor_id' => '0193A1B2-0000-7000-8000-00000000B017'];
        $this->assertStringContainsString('Kleinbuchstaben', implode(' ', self::refused(fn () => AuditHolds::request(self::ORG, self::isv(), AuditHolds::PLACE, $upper))));
    }

    /** E102 h, P5: Ordnet die Vorlage einer Funktionsrolle mit `access.audit.hold` keine Modulrolle zu, warnt die Prüfung der Anmeldung. */
    public function test_check_warns_when_the_template_gives_hold_roles_no_module_role(): void
    {
        $this->assertNull(ClaimAuthority::holdMappingWarning());
        config(['eduksx.access.function_roles' => ['governance.security_officer' => ['reader'], 'board.president' => ['reader']]]);
        $warning = (string) ClaimAuthority::holdMappingWarning();
        $this->assertStringContainsString('governance.data_protection_officer', $warning);
        $this->assertStringNotContainsString('governance.security_officer', $warning);
    }

    /** HI8, P2: Meldet Ident die Löschung eines Kontos, fallen seine offenen Anträge weg, auch ohne lokale Verknüpfung. */
    public function test_deletion_in_ident_forgets_requests(): void
    {
        $own = AuditHolds::request(self::ORG, self::isv(), AuditHolds::PLACE, self::place());
        $decided = AuditHolds::request(self::ORG, self::dsb(), AuditHolds::PLACE, [...self::place(), 'actor_id' => null, 'target' => ['type' => 'account', 'id' => 'konto-98']]);
        AuditHolds::reject(self::ORG, $decided, self::isv());
        IdentAccountEvents::forgetSubject(self::ISV);
        $this->assertFalse(DB::table('security_hold_requests')->where('id', $own)->exists());
        $this->assertNull(DB::table('security_hold_requests')->where('id', $decided)->value('decided_by_id'));

        // Sicherheitsprotokoll: nur die Kennung in genau dieser Schreibweise (E102 b)
        IdentAccountEvents::forgetSubject(self::TARGET);
        // die beiden ersten Einträge nach dem freigegebenen Stand (setUp); ein geleerter Eintrag hat keine Aktion mehr
        $logins = DB::table('security_events')->orderBy('id')->offset(1)->limit(2)->get(['erased_at', 'details']);
        $this->assertNotNull($logins[0]->erased_at);
        $this->assertNull($logins[1]->erased_at, 'andere Schreibweise ist eine andere Person');
        $this->assertStringContainsString(strtolower(self::TARGET), (string) $logins[1]->details);
    }

    /** EA2–EA7, EA10, #339: Mit Ident hebt das Schulpräsidium eine Einschränkung nur bei «eine» ohne Entzug auf; ohne Antwort bleibt sie. */
    public function test_restriction_lift_by_president_with_ident(): void
    {
        $restrictor = fn (string $subject = 'sub-ds-5', string $assignment = 'a-ds'): RoleClaim => self::claim($subject, [self::entry('governance.subject_access', $assignment, 'restrictor')]);
        $id = ProcessingRestrictions::restrict($restrictor(), 'pupils', self::RECORD, self::SCOPES, 'DS-2026-031', '2027-03-01');
        ProcessingRestrictions::requestLift($restrictor(), $id, self::SCOPES);
        $this->assertNotSame([], self::refused(fn () => ProcessingRestrictions::confirmLift($restrictor(), $id, self::SCOPES)), 'eigener Antrag (EA3)');
        $this->assertSame('sub-ds-5', DB::table('processing_restrictions')->value('lift_requested_by_id'), 'Kennung zeichengenau');

        $this->staffing('one', false, [], 503);
        $this->assertNotSame([], self::refused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, self::president())), 'ohne Antwort');
        $this->staffing('one', true);
        $this->assertNotSame([], self::refused(fn () => ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, self::president())), 'Entzug');
        $this->assertTrue(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));

        $this->staffing('one');
        ProcessingRestrictions::confirmLiftAsApprovingAuthority(self::ORG, $id, self::president());
        $this->assertFalse(ProcessingRestrictions::isRestricted(self::ORG, 'pupils', self::RECORD));
        Http::assertSent(fn (HttpRequest $request): bool => ($request->data()['roles'] ?? null) === ['restrictor']);
        $levels = DB::table('security_events')->where('action', 'access.processing.lift_confirmed')->orderBy('id')->pluck('details')
            ->map(fn (mixed $d): mixed => json_decode((string) $d, true)['staffing'] ?? null)->filter()->values()->all();
        $this->assertSame(['unavailable', 'withdrawn', 'one'], $levels);
        $this->assertMinimalRequests();
    }
}
