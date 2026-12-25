<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Einstieg in die Rechteverwaltung und leichte Stufe auf der Seite «Plattformbetrieb» (#507; docs/KONZEPT-ROLLEN.md E120,
 * E87, E88; Architektur RO13 FP3 bis FP6). Nur erfundene Referenzen.
 */
final class PlatformLightTierPagesTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const FORM = ['konto' => 'person-7', 'rolle' => 'moderation', 'gueltig_bis' => '2027-06-30'];

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'access-state', 'access-assignments'] as $group) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$group);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $base = ['inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'category' => 'functional', 'actors' => ['person'],
            'sensitive' => false, 'approval' => false, 'step_up' => true, 'expiry_required' => true, 'audit' => true, 'scope_types' => [], 'context' => 'platform'];
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'eduksx.module' => 'glossary',
            'eduksx.access_state.enabled' => true,
            'eduksx.access_state.local' => true,
            'eduksx.access_state.ident_url' => null,
            'eduksx.access_mappings.enabled' => true,
            'eduksx.access_admin.enabled' => true,
            'eduksx.access_admin.middleware' => ['web'],
            'eduksx.access_platform.operator_role' => 'platform_admin',
            'eduksx.access_platform.grant_ability' => 'users.manage',
            'eduksx.access' => [
                'schema' => 2,
                'mode' => 'hybrid',
                'abilities' => [
                    'terms.read' => [...$base, 'label' => 'Begriffe lesen', 'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'step_up' => false,
                        'expiry_required' => false, 'scope_types' => ['organization'], 'context' => 'organization'],
                    'proposals.moderate' => [...$base, 'label' => 'Vorschläge moderieren'],
                    'terms.publish_global' => [...$base, 'label' => 'Begriffe für alle veröffentlichen'],
                    'users.manage' => [...$base, 'label' => 'Plattformrollen verwalten', 'category' => 'access'],
                    'platform.manage' => [...$base, 'label' => 'Plattform verwalten', 'category' => 'technical'],
                ],
                'roles' => ['reader' => ['terms.read'], 'moderation' => ['proposals.moderate'], 'global_editor' => ['terms.publish_global'],
                    'user_admin' => ['users.manage'], 'platform_admin' => ['platform.manage']],
                'function_roles' => ['pedagogy.teacher' => ['reader']],
                'functional_platform_roles' => ['moderation'],
            ],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('de');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        AccessAdmin::using(fn (Request $request): array => ['organization' => $request->hasHeader('X-Ohne') ? null : self::ORG, 'account' => (string) $request->header('X-Konto')]);
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        PlatformAssignments::installOperator('betrieb-1', 'GS-2026-17');
        PlatformAssignments::installOperator('betrieb-2', 'GS-2026-17');
        foreach (['verwaltung-1', 'verwaltung-2'] as $subject) {
            self::standard($subject, 'user_admin');
        }
    }

    protected function tearDown(): void
    {
        AccessAdmin::using(null);
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** Vergabe nach E41, mit zweiter Person. */
    private static function standard(string $subject, string $role): string
    {
        $id = PlatformAssignments::request(Assignment::PERSON, $subject, $role, CarbonImmutable::now('UTC')->addMonths(6), 'betrieb-1', true);
        PlatformAssignments::approve($id, 'betrieb-2', true);

        return $id;
    }

    private function fresh(): self
    {
        return $this->withSession([StepUp::SESSION => now()->getTimestamp()]);
    }

    private static function idOf(string $subject): string
    {
        return (string) DB::table(PlatformAssignments::TABLE)->where('subject', $subject)->value('id');
    }

    /** `/rechte` führt auf die erste Seite, die offen steht; ohne jedes Recht bleibt es bei 403. */
    public function test_entry_leads_to_the_first_open_page(): void
    {
        $this->get('/rechte', ['X-Konto' => 'betrieb-1'])->assertRedirect('/rechte/plattform')->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/rechte', ['X-Konto' => 'betrieb-1', 'X-Ohne' => '1'])->assertRedirect('/rechte/plattform');
        $this->get('/rechte', ['X-Konto' => 'verwaltung-1'])->assertRedirect('/rechte/plattform');
        $this->get('/rechte', ['X-Konto' => 'konto-1'])->assertOk();   // die Matrix wie bisher
        $this->get('/rechte', ['X-Konto' => 'person-7'])->assertForbidden();
        $this->get('/rechte', ['X-Konto' => ''])->assertForbidden();
        AccessAdmin::using(null);
        $this->get('/rechte', ['X-Konto' => 'betrieb-1'])->assertNotFound();
    }

    /** E88: vergeben und entziehen ohne zweite Person, mit frischem Faktor, nie an sich selbst. */
    public function test_rights_administration_grants_and_revokes(): void
    {
        $by = ['X-Konto' => 'verwaltung-1'];
        $this->withSession([StepUp::SESSION => 0])->post('/rechte/plattform/fachlich', self::FORM, $by)->assertRedirect('/rechte/plattform')->assertSessionHasErrors('schritt');
        $this->assertSame('', self::idOf('person-7'));
        $this->assertStringContainsString('step_up', (string) DB::table('security_events')->where('action', 'access.platform.granted')->where('result', 'denied')->value('details'));

        $this->fresh()->post('/rechte/plattform/fachlich', self::FORM, $by)->assertRedirect('/rechte/plattform')->assertSessionHasNoErrors();
        $id = self::idOf('person-7');
        $this->assertSame(PlatformAssignments::ACTIVE, PlatformAssignments::state($id));
        $this->fresh()->post('/rechte/plattform/fachlich', [...self::FORM, 'konto' => 'verwaltung-1'], $by)->assertSessionHasErrors('schritt');
        $this->fresh()->post('/rechte/plattform/fachlich', [...self::FORM, 'konto' => 'person-8', 'rolle' => 'global_editor'], $by)->assertSessionHasErrors('rolle')->assertSessionMissing('_old_input');
        $this->assertSame('', self::idOf('person-8'));

        // wer vergeben hat, überprüft nicht selbst (FP5)
        $this->fresh()->get('/rechte/plattform', $by)->assertOk()->assertSee('person-7')->assertDontSee('Überprüfung bestätigen');
        $this->fresh()->get('/rechte/plattform', ['X-Konto' => 'verwaltung-2'])->assertSee('Überprüfung bestätigen');
        $this->fresh()->post("/rechte/plattform/{$id}/ueberpruefen", [], $by)->assertSessionHasErrors('schritt');
        $this->fresh()->post("/rechte/plattform/{$id}/ueberpruefen", [], ['X-Konto' => 'verwaltung-2'])->assertSessionHasNoErrors();

        $this->fresh()->post("/rechte/plattform/{$id}/entziehen", [], $by)->assertSessionHasErrors('bestaetigt');
        $this->fresh()->post("/rechte/plattform/{$id}/entziehen", ['bestaetigt' => '1'], $by)->assertSessionHasNoErrors();
        $this->assertSame(PlatformAssignments::REVOKED, PlatformAssignments::state($id));
    }

    /** FP3: Die Rechteverwaltung sieht und ändert keine andere Plattformrolle; ohne Faktor zeigt die Seite keine Daten. */
    public function test_rights_administration_sees_only_the_light_tier(): void
    {
        $other = self::standard('redaktion-3', 'global_editor');
        $by = ['X-Konto' => 'verwaltung-1'];
        $this->fresh()->post('/rechte/plattform/fachlich', self::FORM, $by)->assertSessionHasNoErrors();
        $this->fresh()->get('/rechte/plattform', $by)->assertOk()->assertSee('person-7')->assertDontSee('redaktion-3')->assertDontSee('betrieb-2')
            ->assertSee('Fachliche Plattformrolle vergeben')->assertDontSee('Plattformrolle beantragen')->assertDontSee('global_editor')->assertDontSee('Als gesichtet bestätigen');
        $this->withSession([StepUp::SESSION => 0])->get('/rechte/plattform', $by)->assertOk()->assertDontSee('person-7');

        foreach (['entziehen', 'ueberpruefen'] as $step) {
            $this->fresh()->post("/rechte/plattform/{$other}/{$step}", ['bestaetigt' => '1'], $by)->assertSessionHasErrors('schritt');
        }
        foreach (['bestaetigen', 'ablehnen', 'sichten'] as $step) {
            $this->fresh()->post("/rechte/plattform/{$other}/{$step}", ['bestaetigt' => '1'], $by)->assertForbidden();
        }
        $this->fresh()->post('/rechte/plattform', self::FORM, $by)->assertForbidden();
        $this->assertSame(PlatformAssignments::ACTIVE, PlatformAssignments::state($other));
        $this->fresh()->get('/rechte/plattform', ['X-Konto' => 'person-7'])->assertForbidden();
        $this->fresh()->post('/rechte/plattform/fachlich', [...self::FORM, 'konto' => 'person-8'], ['X-Konto' => 'person-7'])->assertForbidden();
        $this->assertStringContainsString('not_granter', (string) DB::table('security_events')->where('action', 'access.platform.granted')->where('result', 'denied')->value('details'));

        // eine unbekannte ID antwortet gleich wie eine fremde Plattformrolle
        $errors = fn (string $id): array => $this->fresh()->post("/rechte/plattform/{$id}/entziehen", ['bestaetigt' => '1'], $by)->getSession()?->get('errors')?->all() ?? [];
        $this->assertNotSame([], $errors($other));
        $this->assertSame($errors($other), $errors('0193a1b2-0000-7000-8000-00000000ffff'));
    }

    /** FP5: Eine gesperrte Vergabe nimmt eine andere Person der Rechteverwaltung wieder auf. */
    public function test_another_administrator_resumes(): void
    {
        $this->fresh()->post('/rechte/plattform/fachlich', self::FORM, ['X-Konto' => 'verwaltung-1'])->assertSessionHasNoErrors();
        $id = self::idOf('person-7');
        DB::table(PlatformAssignments::TABLE)->where('id', $id)->update(['state' => PlatformAssignments::SUSPENDED]);
        $this->fresh()->get('/rechte/plattform', ['X-Konto' => 'verwaltung-1'])->assertSee('Gesperrt')->assertDontSee('Wieder aufnehmen');
        $this->fresh()->get('/rechte/plattform', ['X-Konto' => 'verwaltung-2'])->assertSee('Wieder aufnehmen');
        $this->fresh()->post("/rechte/plattform/{$id}/fortsetzen", [], ['X-Konto' => 'verwaltung-2'])->assertSessionHasNoErrors();
        $this->assertSame(PlatformAssignments::ACTIVE, PlatformAssignments::state($id));
    }

    /** Ohne fachliche Plattformrolle im Manifest gibt es die leichte Stufe nicht, also auch keine leere Seite. */
    public function test_without_functional_platform_roles(): void
    {
        config(['eduksx.access.functional_platform_roles' => []]);
        $this->get('/rechte', ['X-Konto' => 'verwaltung-1'])->assertForbidden();
        $this->fresh()->get('/rechte/plattform', ['X-Konto' => 'verwaltung-1'])->assertForbidden();
    }

    /** FP6: Der Plattformbetrieb sichtet die Vergabe; vergeben kann er in der leichten Stufe nicht. */
    public function test_operator_sights(): void
    {
        $this->fresh()->post('/rechte/plattform/fachlich', self::FORM, ['X-Konto' => 'verwaltung-1'])->assertSessionHasNoErrors();
        $id = self::idOf('person-7');
        $operator = ['X-Konto' => 'betrieb-1'];
        $this->fresh()->get('/rechte/plattform', $operator)->assertOk()->assertSee('noch nicht gesichtet')->assertSee('Als gesichtet bestätigen')
            ->assertSee('Plattformrolle beantragen')->assertDontSee('Fachliche Plattformrolle vergeben');
        $this->withSession([StepUp::SESSION => 0])->post("/rechte/plattform/{$id}/sichten", [], $operator)->assertSessionHasErrors('schritt');
        $this->fresh()->post("/rechte/plattform/{$id}/sichten", [], $operator)->assertRedirect('/rechte/plattform')->assertSessionHasNoErrors();
        $this->assertSame('betrieb-1', DB::table(PlatformAssignments::TABLE)->where('id', $id)->value('sighted_by_id'));
        $this->fresh()->get('/rechte/plattform', $operator)->assertDontSee('noch nicht gesichtet')->assertDontSee('Als gesichtet bestätigen');
        $this->fresh()->post('/rechte/plattform/fachlich', [...self::FORM, 'konto' => 'person-8'], $operator)->assertForbidden();
    }
}
