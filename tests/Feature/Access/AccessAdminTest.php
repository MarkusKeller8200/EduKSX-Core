<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\CustomRoles;
use EduKSX\Core\Access\RoleMappings;
use EduKSX\Core\Access\RoleProposals;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Data\Days;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Gemeinsame Rechteverwaltung (docs/KONZEPT-ROLLEN.md «Anpassung durch die Schule», E55; Etappe 10, #154): Die Seiten
 * kommen aus dem Core, das Modul schaltet sie nur ein. Jeder Test nennt die Regel, die er belegt (R35).
 */
final class AccessAdminTest extends TestCase
{
    use ApprovesSecondPerson;
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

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
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $app['config']->set('eduksx.access_mappings.enabled', true);
        $app['config']->set('eduksx.access_admin.enabled', true);
        $app['config']->set('eduksx.access_admin.middleware', ['web']);
        $app['config']->set('eduksx.access', [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'pupils.read' => self::ability('Lernende lesen'),
                'pupils.contact' => self::ability('Erziehungsberechtigte kontaktieren', ['inheritable' => false]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'contact' => ['pupils.contact']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'pedagogy.class_teacher' => ['contact']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        // das «Modul»: sagt nur, wer handelt; hier steht das Konto der Einfachheit halber in einer Kopfzeile
        AccessAdmin::using(fn (Request $request): array => ['organization' => self::ORG, 'account' => (string) $request->header('X-Konto')]);
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        self::role('konto-5', 'governance.data_owner');
        self::role('konto-8', 'ict.application_manager');
        self::role('konto-9', 'governance.security_officer');
        self::role('konto-17', 'pedagogy.class_teacher');
    }

    protected function tearDown(): void
    {
        AccessAdmin::using(null);
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function ability(string $label, array $override = []): array
    {
        return [...[
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'level', 'class'],
            'label' => $label,
        ], ...$override];
    }

    private static function role(string $subject, string $role): string
    {
        return self::approved(Assignments::request(new Assignment('person', $subject, self::ORG, $role, [], ['organization' => self::ORG],
            new DateTimeImmutable('2026-08-17T00:00:00Z')), 'konto-1'), $role, 'konto-5');
    }

    /**
     * Felder eines Schritts, wie sie die Seite mitschickt: der gesehene Stand und das Konto (GV7).
     *
     * @param  array<string, string>  $more
     * @return array<string, string>
     */
    private static function seen(string $id, array $more = []): array
    {
        $row = DB::table('access_assignments')->where('id', $id)->first();

        return ['stand' => (string) $row->lock_version, 'konto' => (string) $row->subject, ...$more];
    }

    /** @return array<string, string> */
    private static function as(string $account): array
    {
        return ['X-Konto' => $account];
    }

    /**
     * Formularzeilen der Zuordnung.
     *
     * @param  array<string, list<string>|null>  $custom  Rolle → Modulrollen; null = Vorlage
     * @return array{lines: list<array<string, mixed>>}
     */
    private static function form(array $custom): array
    {
        $lines = [];
        foreach ($custom as $role => $roles) {
            $lines[] = ['role' => $role, 'mode' => $roles === null ? 'standard' : ($roles === [] ? 'none' : 'individual'), 'roles' => $roles ?? []];
        }

        return ['lines' => $lines];
    }

    /** E55: Ein Modul zeigt Matrix und Zuordnung ohne eigenen Code dafür; die Seiten nennen Rollen und Rechte, keine Konten. */
    public function test_module_shows_the_pages_without_own_code(): void
    {
        $matrix = $this->get('/rechte', self::as('konto-8'));
        $matrix->assertHeader('X-Frame-Options', 'SAMEORIGIN');   // kein Einbetten in fremde Seiten
        $this->assertStringContainsString('no-store', (string) $matrix->headers->get('Cache-Control'));
        $matrix->assertOk()->assertSee('pedagogy.teacher')->assertSee('Lernende lesen')->assertSee('Es gilt die Vorlage des Moduls.')->assertDontSee('konto-17');

        $mapping = $this->get('/rechte/zuordnung', self::as('konto-8'));
        $mapping->assertOk()->assertSee('pedagogy.class_teacher')->assertSee('Vorschau anzeigen')->assertDontSee('konto-17');
    }

    /** R31, R39, R15: Eine Zuordnung lässt sich ändern, mit Vorschau freigeben, veröffentlichen und auf die Vorlage zurücksetzen. */
    public function test_mapping_is_changed_previewed_approved_published_and_reset(): void
    {
        $response = $this->post('/rechte/zuordnung', self::form(['pedagogy.teacher' => ['reader', 'contact'], 'pedagogy.class_teacher' => null]), self::as('konto-8'));
        $id = (string) DB::table('access_mappings')->value('id');
        $response->assertRedirect('/rechte/zuordnung/'.$id);

        $this->get('/rechte/zuordnung/'.$id, self::as('konto-8'))->assertOk()->assertSee('pupils.contact')->assertSee('Erziehungsberechtigte kontaktieren')->assertSee('Veröffentlichen');
        $this->post('/rechte/zuordnung/'.$id.'/veroeffentlichen', [], self::as('konto-8'))->assertRedirect('/rechte/zuordnung/'.$id);
        $this->assertSame(['pedagogy.teacher' => ['reader', 'contact']], RoleMappings::current(self::ORG));
        $this->get('/rechte', self::as('konto-8'))->assertOk()->assertSee('Es gilt die veröffentlichte Zuordnung Nummer 1.');

        $this->post('/rechte/zuordnung/zuruecksetzen', [], self::as('konto-8'))->assertRedirect();
        $reset = (string) DB::table('access_mappings')->where('version', 2)->value('id');
        $this->get('/rechte/zuordnung/'.$reset, self::as('konto-8'))->assertOk()->assertSee('Verliert');
        $this->post('/rechte/zuordnung/'.$reset.'/veroeffentlichen', [], self::as('konto-8'))->assertRedirect();
        $this->assertSame([], RoleMappings::current(self::ORG));
    }

    /** R15, R25: Was eine zweite Person braucht, veröffentlicht die Oberfläche nicht ohne sie; die Meldung des Bausteins erscheint. */
    public function test_step_refused_by_the_rules_is_reported(): void
    {
        $this->post('/rechte/zuordnung', self::form(['pedagogy.teacher' => ['reader', 'contact']]), self::as('konto-8'));
        $id = (string) DB::table('access_mappings')->value('id');

        $this->post('/rechte/zuordnung/'.$id.'/freigeben', [], self::as('konto-8'))
            ->assertRedirect('/rechte/zuordnung/'.$id)->assertSessionHasErrors('schritt');
        $this->post('/rechte/zuordnung/'.$id.'/unbekannt', [], self::as('konto-8'))->assertNotFound();
        $this->assertSame(RoleMappings::VALIDATED, RoleMappings::state(self::ORG, $id));
    }

    /** R26: Ohne passendes `access.*`-Recht sind die Seiten und Schritte nicht erreichbar; ausgeschaltet gibt es sie nicht. */
    public function test_pages_need_the_right(): void
    {
        $this->get('/rechte', self::as('konto-17'))->assertForbidden();
        $this->get('/rechte/zuordnung', self::as('konto-17'))->assertForbidden();
        $this->post('/rechte/zuordnung', self::form(['pedagogy.teacher' => []]), self::as('konto-17'))->assertForbidden();
        $this->post('/rechte/zuordnung/zuruecksetzen', [], self::as('konto-17'))->assertForbidden();
        $this->get('/rechte')->assertForbidden();   // niemand angemeldet
        $this->get('/rechte/zuordnung', self::as('konto-9'))->assertOk()->assertDontSee('Vorschau anzeigen');   // die Kontrolle liest, ändert nicht
        $this->assertSame(0, DB::table('access_mappings')->count());

        AccessAdmin::using(null);
        $this->get('/rechte', self::as('konto-8'))->assertNotFound();
    }

    /** R23, R24, R37: Eigene Rollen lassen sich über die Seiten entwerfen, freigeben, sperren, ablösen, migrieren und archivieren. */
    public function test_own_roles_follow_their_lifecycle(): void
    {
        $key = 'org.pedagogy.cycle3_head';
        self::role('konto-2', 'org_admin');
        $this->get('/rechte/rollen', self::as('konto-1'))->assertOk()->assertSee('Die Schule führt noch keine eigenen Rollen.');

        $this->post('/rechte/rollen', ['key' => $key, 'parent' => 'pedagogy.teacher', 'name' => 'Stufenleitung Zyklus 3', 'draft' => '1'], self::as('konto-1'))
            ->assertRedirect('/rechte/rollen/'.$key);
        $this->get('/rechte/rollen/'.$key, self::as('konto-1'))->assertOk()->assertSee('Entwurf freigeben');
        $this->post('/rechte/rollen/'.$key.'/freigeben', [], self::as('konto-1'))->assertSessionHasErrors('schritt');   // nie der eigene Entwurf
        $this->post('/rechte/rollen/'.$key.'/freigeben', [], self::as('konto-2'))->assertSessionHasNoErrors();
        $this->assertSame('active', CustomRoles::all(self::ORG)[0]['state']);
        self::role('konto-20', $key);

        $this->post('/rechte/rollen/'.$key.'/sperren', [], self::as('konto-1'))->assertSessionHasNoErrors();
        $this->assertTrue(AccessLocks::roleBlocked(self::ORG, $key));
        $this->get('/rechte/rollen/'.$key, self::as('konto-1'))->assertOk()->assertSee('Wirkung, wenn die Sperre aufgehoben wird')->assertDontSee('konto-20');
        $this->post('/rechte/rollen/'.$key.'/entsperren', [], self::as('konto-1'))->assertSessionHasNoErrors();

        $this->post('/rechte/rollen/'.$key.'/archivieren', [], self::as('konto-1'))->assertSessionHasErrors('bestaetigt');   // endgültig: nur mit Bestätigung
        $this->post('/rechte/rollen/'.$key.'/archivieren', ['bestaetigt' => '1'], self::as('konto-1'))->assertSessionHasErrors('schritt');   // an der Rolle hängt noch eine Zuweisung (R24)
        $this->post('/rechte/rollen/'.$key.'/abloesen', ['successor' => 'pedagogy.teacher'], self::as('konto-1'))->assertSessionHasNoErrors();
        $this->get('/rechte/rollen/'.$key, self::as('konto-1'))->assertOk()->assertSee('Abgelöst')->assertSee('Zuweisungen an die Nachfolgerolle übertragen');
        $this->post('/rechte/rollen/'.$key.'/migrieren', [], self::as('konto-1'))->assertSessionHasNoErrors();
        $this->post('/rechte/rollen/'.$key.'/archivieren', ['bestaetigt' => '1'], self::as('konto-1'))->assertSessionHasNoErrors();
        $this->assertSame('archived', CustomRoles::all(self::ORG)[0]['state']);
        $this->assertSame(1, DB::table('access_assignments')->where('subject', 'konto-20')->where('function_role', 'pedagogy.teacher')->where('state', 'active')->count());
    }

    /** R26: Die Seiten der eigenen Rollen verlangen `access.roles.*`; fremde oder unbekannte Schlüssel gibt es nicht. */
    public function test_role_pages_need_the_right(): void
    {
        $this->get('/rechte/rollen', self::as('konto-17'))->assertForbidden();
        $this->get('/rechte/rollen', self::as('konto-8'))->assertForbidden();   // Zuordnung ja, Rollen nein
        $this->post('/rechte/rollen', ['key' => 'org.pedagogy.neu', 'parent' => 'pedagogy.teacher', 'name' => 'Neu'], self::as('konto-8'))->assertForbidden();
        $this->get('/rechte/rollen/org.pedagogy.unbekannt', self::as('konto-1'))->assertNotFound();
        $this->post('/rechte/rollen/org.pedagogy.unbekannt/sperren', [], self::as('konto-1'))->assertNotFound();
        $this->assertSame([], CustomRoles::all(self::ORG));
    }

    /** R6, R9, R37: Zuweisungen lassen sich über die Seiten vergeben, ansehen, sperren und entziehen; die Einsicht steht im Protokoll, das Konto nie in der Adresse. */
    public function test_assignments_are_granted_viewed_locked_and_revoked(): void
    {
        self::role('konto-2', 'org_admin');
        $form = ['konto' => 'konto-30', 'rolle' => 'pedagogy.teacher', 'bereich_typ' => 'site', 'bereich_wert' => 'site-nord', 'gueltig_ab' => '2026-12-18', 'gueltig_bis' => '2027-07-31'];

        $this->post('/rechte/zuweisungen', $form, self::as('konto-1'))->assertRedirect('/rechte/zuweisungen')->assertSessionHasNoErrors();
        $id = (string) DB::table('access_assignments')->where('subject', 'konto-30')->value('id');
        $this->assertSame(Assignments::ACTIVE, Assignments::state($id));

        $page = $this->post('/rechte/zuweisungen/konto', ['konto' => 'konto-30'], self::as('konto-1'));
        $page->assertOk()->assertSee('pedagogy.teacher')->assertSee('site-nord')->assertSee('Wirksam')->assertSee('Entziehen');
        $viewed = DB::table('security_events')->where('action', 'access.assignments.viewed')->first();
        $this->assertNotNull($viewed);
        $this->assertSame('konto-30', $viewed->target_id);

        $this->post('/rechte/zuweisungen/'.$id.'/sperren', self::seen($id), self::as('konto-1'))->assertRedirect('/rechte/zuweisungen')->assertSessionHasNoErrors();
        $this->assertSame(Assignments::SUSPENDED, Assignments::state($id));
        $this->get('/rechte/zuweisungen', self::as('konto-1'))->assertOk()->assertSee('Gesperrt');   // das Konto kommt aus der Sitzung
        $this->post('/rechte/zuweisungen/'.$id.'/entziehen', self::seen($id), self::as('konto-2'))->assertSessionHasErrors('bestaetigt');   // endgültig: nur mit Bestätigung
        $this->post('/rechte/zuweisungen/'.$id.'/entziehen', self::seen($id, ['bestaetigt' => '1']), self::as('konto-2'))->assertSessionHasNoErrors();
        $this->assertSame(Assignments::REVOKED, Assignments::state($id));
    }

    /** #654: «bis und mit» endet um Mitternacht Schweizer Zeit, «ab heute» gilt sofort; die Seite nennt den gewählten Tag. */
    public function test_assignment_ends_at_local_midnight(): void
    {
        self::role('konto-2', 'org_admin');
        $form = fn (string $account, string $until): array => ['konto' => $account, 'rolle' => 'pedagogy.teacher', 'bereich_typ' => 'site', 'bereich_wert' => 'site-nord', 'gueltig_ab' => Days::today(), 'gueltig_bis' => $until];
        foreach (['konto-31' => ['2027-07-31', '2027-07-31 22:00:00'], 'konto-32' => ['2027-01-31', '2027-01-31 23:00:00']] as $account => [$day, $end]) {
            $this->post('/rechte/zuweisungen', $form($account, $day), self::as('konto-1'))->assertSessionHasNoErrors();
            $row = DB::table('access_assignments')->where('subject', $account)->first();
            $this->assertNotNull($row);
            $this->assertSame([now('UTC')->format('Y-m-d H:i:s'), $end], [substr((string) $row->valid_from, 0, 19), substr((string) $row->valid_until, 0, 19)]);
            $this->post('/rechte/zuweisungen/konto', ['konto' => $account], self::as('konto-1'))->assertOk()->assertSee($day);
        }
        DB::table('access_assignments')->where('subject', 'konto-32')->update(['valid_until' => '2027-07-31 23:59:59']);   // vor 0.21.0 vergeben
        $this->post('/rechte/zuweisungen/konto', ['konto' => 'konto-32'], self::as('konto-1'))->assertOk()->assertSee('2027-07-31')->assertDontSee('2027-08-01');
        $this->post('/rechte/zuweisungen', $form('konto-33', '2027-02-31'), self::as('konto-1'))->assertSessionHasErrors('gueltig_bis');
        $this->assertSame(0, DB::table('access_assignments')->where('subject', 'konto-33')->count());
    }

    /** R25, R32: Die eigene Zuweisung ist ein Antrag; nur eine andere Person sieht die Schaltfläche und genehmigt. */
    public function test_own_request_waits_for_a_second_person(): void
    {
        self::role('konto-2', 'org_admin');
        $form = ['konto' => 'konto-1', 'rolle' => 'pedagogy.teacher', 'bereich_typ' => 'site', 'bereich_wert' => 'site-nord', 'gueltig_ab' => '2026-12-18', 'gueltig_bis' => '2027-07-31'];
        $this->post('/rechte/zuweisungen', $form, self::as('konto-1'))->assertSessionHasNoErrors();
        $id = (string) DB::table('access_assignments')->where('subject', 'konto-1')->where('function_role', 'pedagogy.teacher')->value('id');
        $this->assertSame(Assignments::REQUESTED, Assignments::state($id));

        $this->get('/rechte/zuweisungen', self::as('konto-1'))->assertOk()->assertSee('Offene Anträge')->assertSee('Eine andere Person entscheidet.');
        $this->post('/rechte/zuweisungen/'.$id.'/genehmigen', self::seen($id), self::as('konto-1'))->assertSessionHasErrors('schritt');
        $this->get('/rechte/zuweisungen', self::as('konto-2'))->assertOk()->assertSee('Genehmigen');
        $this->post('/rechte/zuweisungen/'.$id.'/genehmigen', self::seen($id), self::as('konto-2'))->assertSessionHasNoErrors();
        $this->assertSame(Assignments::ACTIVE, Assignments::state($id));
    }

    /** R26: Die Seiten der Zuweisungen verlangen `access.assignments.*` oder `access.approvals.*`; fremde Zuweisungen gibt es nicht. */
    public function test_assignment_pages_need_the_right(): void
    {
        $this->get('/rechte/zuweisungen', self::as('konto-17'))->assertForbidden();
        $this->get('/rechte/zuweisungen', self::as('konto-8'))->assertForbidden();
        $this->post('/rechte/zuweisungen/konto', ['konto' => 'konto-1'], self::as('konto-8'))->assertForbidden();
        $this->post('/rechte/zuweisungen', ['konto' => 'konto-30', 'rolle' => 'org_admin', 'bereich_typ' => 'organization', 'gueltig_ab' => '2026-12-18'], self::as('konto-8'))->assertForbidden();
        $this->post('/rechte/zuweisungen/0193a1b2-0000-7000-8000-00000000ffff/entziehen', ['bestaetigt' => '1'], self::as('konto-1'))->assertNotFound();
        $this->assertSame(0, DB::table('access_assignments')->where('subject', 'konto-30')->count());
        $this->post('/rechte/zuweisungen', ['konto' => 'konto-30', 'rolle' => 'pedagogy.teacher', 'bereich_typ' => 'pupil', 'bereich_wert' => 'p-1', 'gueltig_ab' => '2026-12-18'], self::as('konto-1'))
            ->assertSessionHasErrors('bereich_typ');
        $this->assertSame(0, DB::table('security_events')->where('action', 'access.assignments.viewed')->where('result', 'ok')->count());
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.assignments.viewed')->where('result', 'denied')->count());
    }

    /** R27: Der Inspektor erklärt über die Seite, warum ein Konto ein Recht hat; das Konto steht nie in der Adresse, jede Abfrage im Protokoll. */
    public function test_inspector_page_explains_a_right(): void
    {
        $this->get('/rechte/inspektor', self::as('konto-8'))->assertOk()->assertDontSee('Jährliche Überprüfung')->assertDontSee('Eigene Rollen')   // Navigation nur mit Recht
            ->assertSee('pupils.contact')->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/rechte/inspektor', self::as('konto-17'))->assertForbidden();

        $yes = $this->post('/rechte/inspektor', ['konto' => 'konto-17', 'recht' => 'pupils.contact', 'bereich_typ' => 'organization'], self::as('konto-8'));
        $yes->assertOk()->assertSee('Erlaubt.')->assertSee('Der Zugriff wird protokolliert.')->assertDontSee('Wirksam');   // ohne Leserecht keine Liste der Zuweisungen
        $this->post('/rechte/inspektor', ['konto' => 'konto-17', 'recht' => 'pupils.contact', 'bereich_typ' => 'organization'], self::as('konto-1'))->assertOk()->assertSee('Wirksam');
        $this->post('/rechte/inspektor', ['konto' => 'konto-17', 'recht' => 'pupils.contact', 'bereich_typ' => 'class'], self::as('konto-8'))->assertSessionHasErrors('bereich_wert');
        $no = $this->post('/rechte/inspektor', ['konto' => 'konto-99', 'recht' => 'pupils.read', 'bereich_typ' => 'organization'], self::as('konto-8'));
        $no->assertOk()->assertSee('Verweigert.');
        $this->assertSame(2, DB::table('security_events')->where('action', 'access.inspector.used')->where('target_id', 'konto-17')->where('result', 'ok')->count());

        $this->post('/rechte/inspektor', ['konto' => 'konto-17', 'recht' => 'gibt.es.nicht', 'bereich_typ' => 'organization'], self::as('konto-8'))->assertSessionHasErrors('recht');
        $this->post('/rechte/inspektor', ['konto' => 'person@schule.example', 'recht' => 'pupils.read', 'bereich_typ' => 'organization'], self::as('konto-8'))
            ->assertSessionHasErrors('konto')->assertSessionMissing('_old_input');
        $this->post('/rechte/inspektor', ['konto' => 'konto-17', 'recht' => 'pupils.read', 'bereich_typ' => 'organization'], self::as('konto-17'))->assertForbidden();
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.inspector.used')->where('result', 'denied')->count());
    }

    /** R37: Ein Konto lässt sich über die Seite sofort sperren und wieder entsperren; ohne Recht geht nichts. */
    public function test_account_is_locked_and_unlocked(): void
    {
        $this->post('/rechte/zuweisungen/konto/sperren', ['konto' => 'konto-17'], self::as('konto-8'))->assertForbidden();
        $this->post('/rechte/zuweisungen/konto/sperren', ['konto' => 'konto-17'], self::as('konto-1'))->assertRedirect('/rechte/zuweisungen')->assertSessionHasNoErrors();
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, 'konto-17'));
        $this->get('/rechte/zuweisungen', self::as('konto-1'))->assertOk()->assertSee('Konto gesperrt')->assertSee('Kontosperre aufheben');
        $this->post('/rechte/zuweisungen/konto/sperren', ['konto' => 'konto-17'], self::as('konto-1'))->assertSessionHasErrors('schritt');
        $this->post('/rechte/zuweisungen/konto/entsperren', ['konto' => 'konto-17'], self::as('konto-1'))->assertSessionHasNoErrors();
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, 'konto-17'));
        $this->post('/rechte/zuweisungen/konto/loeschen', ['konto' => 'konto-17'], self::as('konto-1'))->assertNotFound();
    }

    /** R9, R32: Die Seite der jährlichen Überprüfung zeigt, was offen ist; bestätigt wird nie die eigene Zuweisung. */
    public function test_review_page_lists_and_confirms(): void
    {
        $this->get('/rechte/ueberpruefung', self::as('konto-8'))->assertForbidden();
        $this->get('/rechte/ueberpruefung', self::as('konto-1'))->assertOk()->assertSee('In diesem Durchgang ist nichts mehr zu bestätigen.');

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-06-15T08:00:00Z'));   // neuer Durchgang ab 1. Juni
        $this->get('/rechte/ueberpruefung', self::as('konto-1'))->assertOk()->assertSee('konto-17')->assertSee('Bestätigen');
        $id = (string) DB::table('access_assignments')->where('subject', 'konto-17')->value('id');
        $this->post('/rechte/ueberpruefung/'.$id, self::seen($id), self::as('konto-1'))->assertRedirect('/rechte/ueberpruefung')->assertSessionHasNoErrors();
        $this->get('/rechte/ueberpruefung', self::as('konto-1'))->assertOk()->assertDontSee('konto-17');
        $own = (string) DB::table('access_assignments')->where('subject', 'konto-1')->value('id');
        $this->post('/rechte/ueberpruefung/'.$own, self::seen($own), self::as('konto-1'))->assertSessionHasErrors('schritt');
        $this->assertSame(3, DB::table('security_events')->where('action', 'access.reviews.viewed')->where('result', 'ok')->count());
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.reviews.viewed')->where('result', 'denied')->count());
    }

    /** R10: Die Matrix lässt sich über die Seite exportieren; jeder Export steht im Protokoll. */
    public function test_matrix_is_exported(): void
    {
        $this->get('/rechte', self::as('konto-8'))->assertOk()->assertSee('Matrix exportieren');
        $file = $this->post('/rechte/export', ['format' => 'csv'], self::as('konto-8'));
        $file->assertOk();
        $this->assertStringContainsString('rollen-rechte', (string) $file->headers->get('Content-Disposition'));
        $this->post('/rechte/export', ['format' => 'csv'], self::as('konto-17'))->assertForbidden();
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.matrix.exported')->count());
    }

    /**
     * R43, F81: Die Seite «Protokoll» zeigt die Einträge der eigenen Organisation, gibt Auskunft zu einem Konto und
     * exportiert nur mit dem eigenen Recht, Begründung und frischem zweitem Faktor; jede Abfrage steht im Protokoll.
     */
    public function test_audit_page_lists_discloses_and_exports(): void
    {
        $this->get('/rechte/protokoll', self::as('konto-17'))->assertForbidden();
        // #436: ohne Zweck und Geschäftsnummer zeigt die Seite nichts
        $this->get('/rechte/protokoll', self::as('konto-9'))->assertOk()->assertSee('Zweck angeben')->assertDontSee('access.assignment.requested')->assertDontSee('Auskunft zu einem Konto');
        $this->post('/rechte/protokoll/auskunft', ['konto' => 'konto-17'], self::as('konto-9'))->assertRedirect('/rechte/protokoll')->assertSessionHasErrors('zweck');
        $this->post('/rechte/protokoll/zweck', ['zweck' => 'incident', 'geschaeftsnummer' => 'Vorname Name'], self::as('konto-9'))->assertSessionHasErrors('zweck');
        $this->post('/rechte/protokoll/zweck', ['zweck' => 'neugier', 'geschaeftsnummer' => 'ISV-2026-0014'], self::as('konto-9'))->assertSessionHasErrors('zweck');
        $this->assertSame(0, DB::table('security_events')->where('action', 'like', 'access.audit.%')->where('result', 'ok')->count());
        $this->post('/rechte/protokoll/zweck', ['zweck' => 'incident', 'geschaeftsnummer' => 'ISV-2026-0014'], self::as('konto-9'))->assertRedirect('/rechte/protokoll')->assertSessionHasNoErrors();
        $page = $this->get('/rechte/protokoll?aktion=access.assignment.&ergebnis=ok', self::as('konto-9'));
        $page->assertOk()->assertSee('access.assignment.')->assertSee('Protokoll exportieren')->assertDontSee('access.audit.viewed');
        $page->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/rechte/protokoll?aktion=Access', self::as('konto-9'))->assertRedirect('/rechte/protokoll')->assertSessionHasErrors('filter');
        $this->get('/rechte/protokoll?von=2026-12-19&bis=2026-12-18', self::as('konto-9'))->assertSessionHasErrors('filter');

        $this->post('/rechte/protokoll/auskunft', ['konto' => 'konto-17'], self::as('konto-9'))->assertOk()
            ->assertSee('Auskunft zum Konto konto-17')->assertSee('Umfang: nur Einträge dieser Organisation.')->assertSee('lassen sich zurzeit nicht abrufen')->assertDontSee('liefert der Plattformbetrieb')->assertHeader('Cache-Control', 'no-store, private')->assertSessionMissing('konto');
        // F129, #365: Vorschläge dieser Schule stehen in der Auskunft
        config(['eduksx.access_takeover.map' => ['lehrperson' => 'pedagogy.teacher']]);
        RoleProposals::propose([['organization_id' => self::ORG, 'subject' => 'konto-17', 'role' => 'lehrperson']], 'GS-2026-20');
        $this->post('/rechte/protokoll/auskunft', ['konto' => 'konto-17'], self::as('konto-9'))->assertOk()
            ->assertSee('Vorschläge für Rollen dieses Kontos')->assertSee('GS-2026-20')->assertSee('lehrperson')->assertSee('Offen');
        config(['eduksx.access_platform.audit_enabled' => true]);   // #441: Zulieferung nur, wenn es sie gibt
        $this->post('/rechte/protokoll/auskunft', ['konto' => 'konto-17'], self::as('konto-9'))->assertOk()->assertSee('liefert der Plattformbetrieb')->assertDontSee('zurzeit nicht abrufen');
        config(['eduksx.access_platform.audit_enabled' => false]);
        $this->post('/rechte/protokoll/auskunft', ['konto' => 'vorname.name@schule.example'], self::as('konto-9'))->assertSessionHasErrors('konto');
        $this->post('/rechte/protokoll/auskunft', ['konto' => 'konto-17'], self::as('konto-17'))->assertForbidden();

        $form = ['begruendung' => 'ISV-2026-014', 'format' => 'csv', 'aktion' => 'access.assignment.'];
        $this->post('/rechte/protokoll/export', $form, self::as('konto-9'))->assertRedirect('/rechte/protokoll')->assertSessionHasErrors('schritt');
        $fresh = [StepUp::SESSION => now()->getTimestamp()];
        $this->withSession($fresh)->post('/rechte/protokoll/export', ['begruendung' => ' '] + $form, self::as('konto-9'))->assertSessionHasErrors('schritt');
        $file = $this->withSession($fresh)->post('/rechte/protokoll/export', $form, self::as('konto-9'));
        $file->assertOk();
        $this->assertStringContainsString('sicherheitsprotokoll', (string) $file->headers->get('Content-Disposition'));
        $this->withSession($fresh)->post('/rechte/protokoll/export', $form, self::as('konto-8'))->assertForbidden();

        $count = fn (string $action, string $result): int => DB::table('security_events')->where('action', $action)->where('result', $result)->count();
        $this->assertSame(1, $count('access.audit.viewed', 'ok'));
        // die Auskunft einer Person ohne Recht nennt im Protokoll kein Ziel aus ihrer Eingabe (F82)
        $this->assertSame(2, $count('access.audit.viewed', 'denied'));
        $this->assertSame(3, $count('access.audit.disclosed', 'ok'));
        $this->assertSame(0, $count('access.audit.disclosed', 'denied'));
        $this->assertSame(1, $count('access.audit.exported', 'failed'));
        $this->assertSame(1, $count('access.audit.exported', 'ok'));
        $this->assertSame(1, $count('access.audit.exported', 'denied'));
        $this->assertNotNull(DB::table('security_events')->where('action', 'access.audit.exported')->where('result', 'ok')->value('reason'));
    }

    /**
     * E76, F83: Die Seite «Halt» zeigt Anträge und Halte nur mit `access.audit.hold`; jeder Schritt verlangt den
     * frischen zweiten Faktor, und erst die zweite Person setzt den Halt.
     */
    public function test_hold_page_requests_and_confirms(): void
    {
        self::role('konto-10', 'governance.security_officer');
        $person = '0193a1b2-0000-7000-8000-00000000b017';
        SecurityLog::step('login.failed', null, 'failed', self::ORG, [], null, new Actor('user', $person));
        $fresh = [StepUp::SESSION => now()->getTimestamp()];
        $form = ['schritt' => 'setzen', 'geschaeftsnummer' => 'ISV-2026-014', 'anlass' => 'incident', 'konto' => $person, 'ueberpruefung' => '2027-03-01'];

        $this->get('/rechte/protokoll/halt', self::as('konto-1'))->assertForbidden();
        $this->get('/rechte/protokoll/halt', self::as('konto-9'))->assertOk()->assertSee('Es ist kein Antrag offen.')->assertHeader('Cache-Control', 'no-store, private');
        $this->post('/rechte/protokoll/halt', $form, self::as('konto-9'))->assertRedirect('/rechte/protokoll/halt')->assertSessionHasErrors('schritt');
        $this->withSession($fresh)->post('/rechte/protokoll/halt', ['geschaeftsnummer' => 'Vorname Name'] + $form, self::as('konto-9'))->assertSessionHasErrors('schritt');
        $this->withSession($fresh)->post('/rechte/protokoll/halt', $form, self::as('konto-1'))->assertForbidden();
        $this->withSession($fresh)->post('/rechte/protokoll/halt', $form, self::as('konto-9'))->assertRedirect('/rechte/protokoll/halt')->assertSessionHasNoErrors();
        $request = (string) DB::table('security_hold_requests')->value('id');

        $this->get('/rechte/protokoll/halt', self::as('konto-9'))->assertOk()->assertSee('ISV-2026-014')->assertSee('Zurückziehen')->assertDontSee('Bestätigen');
        $this->get('/rechte/protokoll/halt', self::as('konto-10'))->assertOk()->assertSee('Bestätigen');
        $this->withSession($fresh)->post("/rechte/protokoll/halt/{$request}/bestaetigen", [], self::as('konto-9'))->assertSessionHasErrors('schritt');
        $this->withSession([StepUp::SESSION => 0])->post("/rechte/protokoll/halt/{$request}/bestaetigen", [], self::as('konto-10'))->assertSessionHasErrors('schritt');
        $this->withSession($fresh)->post("/rechte/protokoll/halt/{$request}/bestaetigen", [], self::as('konto-10'))->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('security_hold_entries')->count());
        $this->get('/rechte/protokoll/halt', self::as('konto-10'))->assertOk()->assertSee('Aufheben beantragen');

        $hold = (string) DB::table('security_holds')->value('id');
        $this->withSession($fresh)->post('/rechte/protokoll/halt', ['schritt' => 'aufheben', 'halt' => $hold], self::as('konto-10'))->assertSessionHasNoErrors();
        $release = (string) DB::table('security_hold_requests')->where('state', 'open')->value('id');
        $this->withSession($fresh)->post("/rechte/protokoll/halt/{$release}/ablehnen", [], self::as('konto-9'))->assertSessionHasNoErrors();
        $this->assertNull(DB::table('security_holds')->value('released_at'));
        // Versuche ohne Recht oder ohne frischen zweiten Faktor stehen mit der Aktion des Pfads im Protokoll
        $count = fn (string $action, string $result): int => DB::table('security_events')->where('action', $action)->where('result', $result)->count();
        $this->assertSame([1, 1, 1, 1], [$count('access.audit.hold_requested', 'failed'), $count('access.audit.hold_requested', 'denied'),
            $count('access.audit.hold_confirmed', 'failed'), $count('access.audit.holds_viewed', 'denied')]);
    }
}
