<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\RoleProposals;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Seiten «Plattformbetrieb» und «Vorschläge» der gemeinsamen Rechteverwaltung (#321; docs/KONZEPT-ROLLEN.md E82, E83,
 * F84, F85). Jeder Test nennt die Regel, die er belegt (R35). Nur erfundene Referenzen.
 */
final class AccessPlatformPagesTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000a002';

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/security');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-state');
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/access-assignments');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eduksx.module', 'glossary');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $app['config']->set('eduksx.access_mappings.enabled', true);
        $app['config']->set('eduksx.access_admin.enabled', true);
        $app['config']->set('eduksx.access_admin.middleware', ['web']);
        $app['config']->set('eduksx.access_platform.operator_role', 'platform_admin');
        $app['config']->set('eduksx.access_takeover.map', ['lehrperson' => 'pedagogy.teacher', 'redaktion' => ['platform' => 'global_editor']]);
        $base = ['inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional', 'actors' => ['person'],
            'sensitive' => false, 'approval' => false, 'step_up' => false, 'expiry_required' => false, 'audit' => true,
            'scope_types' => ['organization', 'class'], 'context' => 'organization'];
        $platform = [...$base, 'inheritable' => false, 'delegable' => false, 'expiry_required' => true, 'protection' => 'privileged',
            'step_up' => true, 'scope_types' => [], 'context' => 'platform'];
        $app['config']->set('eduksx.access', [
            'schema' => 2,
            'mode' => 'hybrid',
            'abilities' => [
                'terms.read' => [...$base, 'label' => 'Begriffe lesen'],
                'terms.publish_global' => [...$platform, 'label' => 'Begriffe für alle veröffentlichen'],
                'platform.manage' => [...$platform, 'label' => 'Plattform verwalten', 'category' => 'technical'],
            ],
            'roles' => ['reader' => ['terms.read'], 'global_editor' => ['terms.publish_global'], 'platform_admin' => ['platform.manage']],
            'function_roles' => ['pedagogy.teacher' => ['reader']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        // das «Modul»: sagt nur, wer handelt; mit der Kopfzeile X-Ohne ist keine Organisation gewählt
        AccessAdmin::using(fn (Request $request): array => ['organization' => $request->hasHeader('X-Ohne') ? null : self::ORG, 'account' => (string) $request->header('X-Konto')]);
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        PlatformAssignments::installOperator('betrieb-1', 'GS-2026-17');
        PlatformAssignments::installOperator('betrieb-2', 'GS-2026-17');
    }

    protected function tearDown(): void
    {
        AccessAdmin::using(null);
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, string> */
    private static function as(string $account): array
    {
        return ['X-Konto' => $account];
    }

    /** @return array<string, int> */
    private static function fresh(): array
    {
        return [StepUp::SESSION => now()->getTimestamp()];
    }

    private static function logged(string $action, string $result): int
    {
        return DB::table('security_events')->where('action', $action)->where('result', $result)->count();
    }

    /** E82, F84 a: Die Seite prüft Betriebsrolle und frischen zweiten Faktor selbst; ohne Faktor zeigt sie keine Daten. */
    public function test_platform_page_needs_operator_and_fresh_factor(): void
    {
        $this->get('/rechte/plattform', self::as('konto-1'))->assertForbidden();
        $this->withSession([StepUp::SESSION => 0])->get('/rechte/plattform', self::as('betrieb-1'))->assertOk()
            ->assertSee('frischen Bestätigung')->assertDontSee('betrieb-2')->assertHeader('Cache-Control', 'no-store, private');
        $this->withSession(self::fresh())->get('/rechte/plattform', self::as('betrieb-1'))->assertOk()->assertSee('betrieb-2')->assertSee('Wirksam');
        $form = ['konto' => 'redaktion-3', 'rolle' => 'global_editor', 'gueltig_bis' => '2027-06-30'];
        $this->withSession([StepUp::SESSION => 0])->post('/rechte/plattform', $form, self::as('betrieb-1'))->assertRedirect('/rechte/plattform')->assertSessionHasErrors('schritt');
        $this->withSession(self::fresh())->post('/rechte/plattform', $form, self::as('konto-1'))->assertForbidden();
        $this->assertSame(0, DB::table(PlatformAssignments::TABLE)->where('subject', 'redaktion-3')->count());
        $this->assertSame([1, 1, 1], [self::logged('access.platform.viewed', 'denied'), self::logged('access.platform.requested', 'denied') - 1,
            self::logged('access.platform.viewed', 'ok')]);
    }

    /** E82 (P3–P5): Antrag, Bestätigung nur durch eine zweite Person, Überprüfung, Entzug mit ausdrücklicher Bestätigung. */
    public function test_platform_role_is_requested_approved_reviewed_and_revoked(): void
    {
        $fresh = self::fresh();
        $this->withSession($fresh)->post('/rechte/plattform', ['konto' => 'redaktion-3', 'rolle' => 'global_editor', 'gueltig_bis' => '2027-06-30'], self::as('betrieb-1'))
            ->assertRedirect('/rechte/plattform')->assertSessionHasNoErrors();
        $id = (string) DB::table(PlatformAssignments::TABLE)->where('subject', 'redaktion-3')->value('id');
        $this->assertSame('2027-06-30 22:00:00', substr((string) DB::table(PlatformAssignments::TABLE)->where('id', $id)->value('valid_until'), 0, 19), 'Mitternacht in Zürich (#654)');
        $this->withSession($fresh)->get('/rechte/plattform', self::as('betrieb-1'))->assertSee('2027-06-30');
        $this->withSession($fresh)->post('/rechte/plattform', ['konto' => 'redaktion-4', 'rolle' => 'reader', 'gueltig_bis' => '2027-06-30'], self::as('betrieb-1'))
            ->assertSessionHasErrors('rolle');
        $this->withSession($fresh)->get('/rechte/plattform', self::as('betrieb-1'))->assertSee('Eine andere Person entscheidet.');

        $this->withSession($fresh)->post("/rechte/plattform/{$id}/bestaetigen", [], self::as('betrieb-1'))->assertSessionHasErrors('schritt');
        $this->withSession([StepUp::SESSION => 0])->post("/rechte/plattform/{$id}/bestaetigen", [], self::as('betrieb-2'))->assertSessionHasErrors('schritt');
        $this->withSession($fresh)->post("/rechte/plattform/{$id}/bestaetigen", [], self::as('betrieb-2'))->assertSessionHasNoErrors();
        $this->assertSame(PlatformAssignments::ACTIVE, PlatformAssignments::state($id));

        $this->withSession($fresh)->post("/rechte/plattform/{$id}/ueberpruefen", [], self::as('betrieb-2'))->assertSessionHasNoErrors();
        $this->withSession($fresh)->post("/rechte/plattform/{$id}/entziehen", [], self::as('betrieb-1'))->assertSessionHasErrors('bestaetigt');
        $this->withSession($fresh)->post("/rechte/plattform/{$id}/entziehen", ['bestaetigt' => '1'], self::as('betrieb-1'))->assertSessionHasNoErrors();
        $this->assertSame(PlatformAssignments::REVOKED, PlatformAssignments::state($id));
        $this->withSession($fresh)->post("/rechte/plattform/{$id}/loeschen", [], self::as('betrieb-1'))->assertNotFound();
        $this->withSession($fresh)->post('/rechte/plattform/0193a1b2-0000-7000-8000-00000000ffff/bestaetigen', [], self::as('betrieb-1'))->assertSessionHasErrors('schritt');
        $this->withSession($fresh)->post('/rechte/plattform/keine-id/bestaetigen', [], self::as('betrieb-1'))->assertNotFound();
    }

    /** F84 a: Auch das Ablehnen verlangt den frischen zweiten Faktor; Eingaben stehen nach einem Fehler nie in der Sitzung. */
    public function test_reject_needs_fresh_factor_and_input_is_not_kept(): void
    {
        $fresh = self::fresh();
        $this->withSession($fresh)->post('/rechte/plattform', ['konto' => 'vorname.name@schule.example', 'rolle' => 'global_editor', 'gueltig_bis' => '2027-06-30'], self::as('betrieb-1'))
            ->assertRedirect('/rechte/plattform')->assertSessionHasErrors('konto')->assertSessionMissing('_old_input')->assertHeader('Cache-Control', 'no-store, private');
        $this->withSession($fresh)->post('/rechte/plattform', ['konto' => 'redaktion-3', 'rolle' => 'global_editor', 'gueltig_bis' => '2027-06-30'], self::as('betrieb-1'))->assertSessionHasNoErrors();
        $id = (string) DB::table(PlatformAssignments::TABLE)->where('subject', 'redaktion-3')->value('id');

        $this->withSession([StepUp::SESSION => 0])->post("/rechte/plattform/{$id}/ablehnen", ['bestaetigt' => '1'], self::as('betrieb-2'))->assertSessionHasErrors('schritt');
        $this->assertSame(PlatformAssignments::REQUESTED, PlatformAssignments::state($id));
        $this->assertSame(1, self::logged('access.platform.rejected', 'denied'));
        $this->withSession($fresh)->post("/rechte/plattform/{$id}/ablehnen", ['bestaetigt' => '1'], self::as('betrieb-2'))->assertSessionHasNoErrors();
        $this->assertSame(PlatformAssignments::REJECTED, PlatformAssignments::state($id));
        // im Protokoll stehen Ziel-IDs und Zählwerte, nie das Konto der betroffenen Person oder eine Eingabe
        $details = DB::table('security_events')->where('action', 'like', 'access.platform.%')->pluck('details')->implode(' ');
        $this->assertStringNotContainsString('redaktion-3', $details);
        $this->assertStringNotContainsString('schule.example', $details);
    }

    /** E82 (P5): Eine gesperrte Plattformrolle nimmt eine andere Person des Plattformbetriebs wieder auf. */
    public function test_suspended_role_is_resumed(): void
    {
        $ids = DB::table(PlatformAssignments::TABLE)->pluck('id', 'subject');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-07-01T08:00:00Z'));
        PlatformAssignments::review((string) $ids['betrieb-2'], 'betrieb-1', true);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-07-20T08:00:00Z'));
        PlatformAssignments::lockOverdue();
        $this->assertSame(PlatformAssignments::SUSPENDED, PlatformAssignments::state((string) $ids['betrieb-1']));

        $this->withSession(self::fresh())->get('/rechte/plattform', self::as('betrieb-1'))->assertForbidden();
        $this->withSession(self::fresh())->get('/rechte/plattform', self::as('betrieb-2'))->assertOk()->assertSee('Gesperrt')->assertSee('Wieder aufnehmen');
        $this->withSession(self::fresh())->post('/rechte/plattform/'.$ids['betrieb-1'].'/fortsetzen', [], self::as('betrieb-2'))->assertSessionHasNoErrors();
        $this->assertTrue(PlatformAssignments::isOperator('betrieb-1'));
    }

    /** E55: Ohne eingeschaltete Rechteverwaltung oder ohne lokalen Plattformbetrieb gibt es die Seiten nicht. */
    public function test_pages_do_not_exist_without_the_building_block(): void
    {
        config()->set('eduksx.access_platform.operator_role', null);
        $this->withSession(self::fresh())->get('/rechte/plattform', self::as('betrieb-1'))->assertNotFound();
        AccessAdmin::using(null);
        $this->get('/rechte/vorschlaege', self::as('konto-1'))->assertNotFound();
    }

    /** E83 (U2, U3): Der Organisations-Admin bestätigt mit Geltungsbereich oder lehnt ab; fremde Vorschläge gibt es für ihn nicht. */
    public function test_org_admin_confirms_and_rejects_proposals(): void
    {
        RoleProposals::propose([
            ['organization_id' => self::ORG, 'subject' => 'konto-21', 'role' => 'lehrperson'],
            ['organization_id' => self::ORG, 'subject' => 'konto-22', 'role' => 'lehrperson'],
            ['organization_id' => self::OTHER, 'subject' => 'konto-31', 'role' => 'lehrperson'],
            ['organization_id' => null, 'subject' => 'redaktion-3', 'role' => 'redaktion'],
        ], 'GS-2026-18');
        $id = fn (string $subject): string => (string) DB::table(RoleProposals::TABLE)->where('subject', $subject)->value('id');

        $this->get('/rechte/vorschlaege', self::as('konto-21'))->assertForbidden();
        $this->get('/rechte/vorschlaege', self::as('konto-1'))->assertOk()->assertSee('konto-21')->assertSee('konto-22')
            ->assertDontSee('konto-31')->assertDontSee('redaktion-3')->assertHeader('Cache-Control', 'no-store, private');
        $this->post('/rechte/vorschlaege/'.$id('konto-21').'/bestaetigen', ['bereich_typ' => 'organization'], self::as('konto-1'))
            ->assertRedirect('/rechte/vorschlaege')->assertSessionHasNoErrors();
        $this->assertSame(RoleProposals::CONFIRMED, DB::table(RoleProposals::TABLE)->where('subject', 'konto-21')->value('state'));
        $this->assertNotSame([], Assignments::effective(self::ORG, 'konto-21'));
        $this->post('/rechte/vorschlaege/'.$id('konto-22').'/ablehnen', [], self::as('konto-1'))->assertSessionHasNoErrors();
        $this->assertSame(RoleProposals::REJECTED, DB::table(RoleProposals::TABLE)->where('subject', 'konto-22')->value('state'));
        $this->post('/rechte/vorschlaege/'.$id('konto-31').'/bestaetigen', ['bereich_typ' => 'organization'], self::as('konto-1'))->assertNotFound();
        $this->post('/rechte/vorschlaege/'.$id('redaktion-3').'/ablehnen', [], self::as('konto-1'))->assertNotFound();
        $this->post('/rechte/vorschlaege/0193a1b2-0000-7000-8000-00000000ffff/ablehnen', [], self::as('konto-1'))->assertNotFound();
        $this->post('/rechte/vorschlaege/'.$id('konto-22').'/ablehnen', [], self::as('konto-21'))->assertForbidden();
        $this->get('/rechte/vorschlaege', self::as('konto-1'))->assertOk()->assertSee('Es ist kein Vorschlag offen.')
            ->assertSee('/rechte/vorschlaege"', false)->assertDontSee('/rechte/plattform"', false);
        // abgewiesene Versuche stehen unter der eigenen Organisation im Protokoll, ohne Ziel
        $this->assertSame([1, 1, 3], [self::logged('access.proposal.viewed', 'denied'), self::logged('access.proposal.confirmed', 'denied'),
            self::logged('access.proposal.rejected', 'denied')]);
        $this->assertSame(0, DB::table('security_events')->where('result', 'denied')->where('action', 'like', 'access.proposal.%')->where('organization_id', self::OTHER)->count());
    }

    /** E83 (U3), R19: Niemand bestätigt einen Vorschlag für sich selbst; ein Fehler in der Eingabe bleibt nicht in der Sitzung. */
    public function test_own_proposal_is_refused_and_input_is_not_kept(): void
    {
        RoleProposals::propose([['organization_id' => self::ORG, 'subject' => 'konto-1', 'role' => 'lehrperson'],
            ['organization_id' => self::ORG, 'subject' => 'konto-21', 'role' => 'lehrperson']], 'GS-2026-18');
        $id = fn (string $subject): string => (string) DB::table(RoleProposals::TABLE)->where('subject', $subject)->value('id');

        $this->post('/rechte/vorschlaege/'.$id('konto-1').'/bestaetigen', ['bereich_typ' => 'organization'], self::as('konto-1'))->assertSessionHasErrors('schritt');
        $this->assertSame(RoleProposals::OPEN, DB::table(RoleProposals::TABLE)->where('subject', 'konto-1')->value('state'));
        $this->post('/rechte/vorschlaege/'.$id('konto-21').'/bestaetigen', ['bereich_typ' => 'class', 'grundlage' => 'Beschluss vom Montag'], self::as('konto-1'))
            ->assertRedirect('/rechte/vorschlaege')->assertSessionHasErrors('bereich_wert')->assertSessionMissing('_old_input');
    }

    /** E83 (U3): Ein Vorschlag für eine Plattformrolle erscheint nur beim Plattformbetrieb und wird dort zum Antrag. */
    public function test_platform_proposal_becomes_a_request(): void
    {
        RoleProposals::propose([
            ['organization_id' => null, 'subject' => 'redaktion-3', 'role' => 'redaktion'],
            ['organization_id' => self::ORG, 'subject' => 'konto-21', 'role' => 'lehrperson'],
        ], 'GS-2026-18');
        $id = fn (string $subject): string => (string) DB::table(RoleProposals::TABLE)->where('subject', $subject)->value('id');
        $fresh = self::fresh();

        $this->withSession($fresh)->get('/rechte/plattform', self::as('betrieb-1'))->assertOk()->assertSee('redaktion-3')->assertDontSee('konto-21');
        $this->withSession($fresh)->post('/rechte/plattform/vorschlag/'.$id('konto-21').'/bestaetigen', ['gueltig_bis' => '2027-06-30'], self::as('betrieb-1'))->assertNotFound();
        $this->withSession([StepUp::SESSION => 0])->post('/rechte/plattform/vorschlag/'.$id('redaktion-3').'/ablehnen', [], self::as('betrieb-1'))->assertSessionHasErrors('schritt');
        $this->assertSame(RoleProposals::OPEN, DB::table(RoleProposals::TABLE)->where('subject', 'redaktion-3')->value('state'));
        $this->withSession([StepUp::SESSION => 0])->post('/rechte/plattform/vorschlag/'.$id('redaktion-3').'/bestaetigen', ['gueltig_bis' => '2027-06-30'], self::as('betrieb-1'))
            ->assertSessionHasErrors('schritt');
        $this->withSession($fresh)->post('/rechte/plattform/vorschlag/'.$id('redaktion-3').'/bestaetigen', ['gueltig_bis' => '2027-06-30'], self::as('betrieb-1'))
            ->assertRedirect('/rechte/plattform')->assertSessionHasNoErrors();
        $this->assertSame(PlatformAssignments::REQUESTED, DB::table(PlatformAssignments::TABLE)->where('subject', 'redaktion-3')->value('state'));
    }

    /** E91 (F86 b), R45: Die Seite «Plattformbetrieb» verlangt das Konto, keine Organisation; alle anderen Seiten bleiben gebunden. */
    public function test_platform_page_works_without_an_organization(): void
    {
        $operator = ['X-Konto' => 'betrieb-1', 'X-Ohne' => '1'];
        $fresh = self::fresh();

        $this->withSession($fresh)->get('/rechte/plattform', $operator)->assertOk()->assertSee('betrieb-2')
            ->assertSee('/rechte/plattform"', false)->assertDontSee('/rechte/zuweisungen"', false);
        $this->withSession($fresh)->post('/rechte/plattform', ['konto' => 'redaktion-3', 'rolle' => 'global_editor', 'gueltig_bis' => '2027-06-30'], $operator)
            ->assertRedirect('/rechte/plattform')->assertSessionHasNoErrors();
        $this->assertSame(PlatformAssignments::REQUESTED, DB::table(PlatformAssignments::TABLE)->where('subject', 'redaktion-3')->value('state'));
        $this->withSession([StepUp::SESSION => 0])->get('/rechte/plattform', $operator)->assertOk()->assertDontSee('redaktion-3');
        $this->withSession([StepUp::SESSION => 0])->post('/rechte/plattform', ['konto' => 'redaktion-4', 'rolle' => 'global_editor', 'gueltig_bis' => '2027-06-30'], $operator)->assertSessionHasErrors('schritt');
        $this->withSession($fresh)->get('/rechte/plattform', ['X-Konto' => 'konto-1', 'X-Ohne' => '1'])->assertForbidden();
        $this->get('/rechte/vorschlaege', ['X-Konto' => 'konto-1', 'X-Ohne' => '1'])->assertForbidden();
        $this->get('/rechte/zuweisungen', $operator)->assertForbidden();
    }

    /** E91 (F86 e), F81 d: Gleiche Ablehnungen desselben Kontos stehen je Zeitfenster einmal im Protokoll, danach mit Anzahl. */
    public function test_repeated_denials_are_summarised(): void
    {
        foreach ([1, 2, 3] as $try) {
            $this->get('/rechte/plattform', self::as('konto-1'))->assertForbidden();
        }
        $this->get('/rechte/plattform', self::as('konto-21'))->assertForbidden();
        $this->withSession([StepUp::SESSION => 0])->post('/rechte/plattform', [], self::as('betrieb-1'))->assertSessionHasErrors('schritt');
        $this->withSession([StepUp::SESSION => 0])->post('/rechte/plattform', [], self::as('betrieb-1'))->assertSessionHasErrors('schritt');
        $this->assertSame([2, 1], [self::logged('access.platform.viewed', 'denied'), self::logged('access.platform.requested', 'denied')]);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T09:01:00Z'));
        $this->assertSame(2, AccessAudit::flushDenied());   // konto-1 und betrieb-1 hatten Wiederholungen
        $repeated = [];
        foreach (DB::table('security_events')->where('result', 'denied')->orderBy('action')->get(['action', 'details']) as $row) {
            $details = json_decode((string) $row->details, true);
            if (is_array($details) && isset($details['repeated'])) {
                $repeated[(string) $row->action] = $details['repeated'];
            }
        }
        $this->assertSame(['access.platform.requested' => 1, 'access.platform.viewed' => 2], $repeated);
        $this->get('/rechte/plattform', self::as('konto-1'))->assertForbidden();
        $this->assertSame(4, self::logged('access.platform.viewed', 'denied'));   // neues Fenster: wieder ein Eintrag
    }

    /** E91, F81 d: Ein vergessenes Konto hinterlässt keinen Sammeleintrag; ohne Zeitfenster steht jede Ablehnung einzeln. */
    public function test_forgotten_account_leaves_no_summary_and_window_zero_logs_each(): void
    {
        $person = '0193a1b2-0000-7000-8000-00000000b021';
        foreach ([1, 2, 3] as $try) {
            $this->get('/rechte/plattform', self::as($person))->assertForbidden();
        }
        $this->assertSame(1, self::logged('access.platform.viewed', 'denied'));
        $this->assertSame(1, AccessAudit::dropDenied($person));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T09:01:00Z'));
        $this->assertSame(0, AccessAudit::flushDenied());

        config()->set('eduksx.security_log.denied_window_minutes', 0);
        $this->get('/rechte/plattform', self::as('konto-1'))->assertForbidden();
        $this->get('/rechte/plattform', self::as('konto-1'))->assertForbidden();
        $this->assertSame(3, self::logged('access.platform.viewed', 'denied'));
    }

    /** E55: Die Navigation zeigt die beiden Seiten nur, wem sie offenstehen. */
    public function test_navigation_shows_pages_by_right(): void
    {
        $request = fn (string $account): Request => tap(Request::create('/rechte'), fn (Request $r) => $r->headers->set('X-Konto', $account));

        $this->assertSame([false, true], [AccessAdmin::navigation($request('konto-1'))['platform'], AccessAdmin::navigation($request('konto-1'))['proposals']]);
        $this->assertSame([true, false], [AccessAdmin::navigation($request('betrieb-1'))['platform'], AccessAdmin::navigation($request('betrieb-1'))['proposals']]);
    }
}
