<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessInspector;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\MappingRefused;
use EduKSX\Core\Access\RoleMappings;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Rechte-Inspektor und Vorschau im lokalen Betrieb (docs/KONZEPT-ROLLEN.md «Durchsetzung und Auditierung»; Etappe 8,
 * #152). Jeder Test nennt die Regel, die er belegt (R35).
 */
final class AccessInspectorTest extends TestCase
{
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
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $app['config']->set('eduksx.access_mappings.enabled', true);
        $app['config']->set('eduksx.access', [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'pupils.read' => self::ability('Lernende lesen'),
                'pupils.contact' => self::ability('Erziehungsberechtigte kontaktieren', ['inheritable' => false]),
                'reports.read' => self::ability('Berichte lesen', ['inheritable' => false, 'approval' => true]),
                'pupils.read_protected' => self::ability('Lernende: Felder mit erhöhtem Schutz lesen', ['inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'elevated' => true]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'contact' => ['pupils.contact'], 'counsellor' => ['reports.read'], 'protected_reader' => ['pupils.read_protected']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'pedagogy.class_teacher' => ['contact']],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});   // Protokoll angeschlossen (E68)
        // Ausgangslage: Organisations-Admin (genehmigt), ADV und Applikationsverantwortliche (ändern die Zuordnung), eine Klassenlehrperson
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        self::role('konto-5', 'governance.data_owner');
        self::role('konto-8', 'ict.application_manager');
        self::role('konto-17', 'pedagogy.class_teacher', ['class' => 'class-3a']);
    }

    protected function tearDown(): void
    {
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

    /** @param  array<string, string>|null  $scopes */
    private static function role(string $subject, string $role, ?array $scopes = null): string
    {
        return Assignments::request(new Assignment('person', $subject, self::ORG, $role, [], $scopes ?? ['organization' => self::ORG],
            new DateTimeImmutable('2026-08-17T00:00:00Z'), $scopes !== null ? new DateTimeImmutable('2027-08-01T00:00:00Z') : null), 'konto-1');
    }

    /** @return list<string> */
    private static function refused(callable $step): array
    {
        try {
            // ohne eigene Teiltransaktion: der abgewiesene Versuch soll im Protokoll stehen bleiben
            $step();
        } catch (MappingRefused $e) {
            return $e->problems;
        }

        return [];
    }

    /** R19, R27: Für ein erlaubtes Recht nennt der Inspektor Herkunft und Geltungsbereich jedes Wegs; der Aufruf steht im Protokoll. */
    public function test_allowed_right_shows_origin_and_scope(): void
    {
        self::role('konto-17', 'pedagogy.teacher', ['site' => 'site-nord']);

        $result = AccessInspector::explain(self::ORG, 'konto-17', new AccessRequest('pupils.contact', self::ORG, ['class' => ['class-3a']]), 'konto-8');

        $this->assertTrue($result['allowed']);
        $this->assertCount(1, $result['paths']);
        $this->assertSame('contact', $result['paths'][0]['role']);
        $this->assertSame('pedagogy.class_teacher', $result['paths'][0]['source_role']);
        $this->assertSame(['class' => 'class-3a'], $result['paths'][0]['scopes']);
        $this->assertSame(['effective', 'effective'], array_column($result['assignments'], 'status'));
        $this->assertSame([AccessInspector::AUDIT], $result['conditions']);
        $event = DB::table('security_events')->where('action', 'access.inspector.used')->first();
        $this->assertNotNull($event);
        $this->assertSame('account', $event->target_type);
        $this->assertSame('ok', $event->result);
    }

    /** R19: Für ein verweigertes Recht nennt der Inspektor den Grund: kein Recht, falscher Geltungsbereich, abgelaufen. */
    public function test_denied_right_names_the_reason(): void
    {
        $none = AccessInspector::explain(self::ORG, 'konto-17', new AccessRequest('reports.read', self::ORG, ['class' => ['class-3a']]), 'konto-8');
        $this->assertFalse($none['allowed']);
        $this->assertSame('no_path', $none['reason']);

        $scope = AccessInspector::explain(self::ORG, 'konto-17', new AccessRequest('pupils.contact', self::ORG, ['class' => ['class-4b']]), 'konto-8');
        $this->assertFalse($scope['allowed']);
        $this->assertTrue(in_array('out_of_scope', array_column($scope['rejected'], 'reason'), true));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-08-02T08:00:00Z'));
        $late = AccessInspector::explain(self::ORG, 'konto-17', new AccessRequest('pupils.contact', self::ORG, ['class' => ['class-3a']]), 'konto-8');
        $this->assertFalse($late['allowed']);
        $this->assertSame(['expired'], array_column($late['assignments'], 'status'));
    }

    /** R31: Die Vorschau einer Zuordnungsänderung nennt die betroffenen Konten mit gewonnenen und verlorenen Rechten. */
    public function test_preview_lists_affected_accounts(): void
    {
        $id = RoleMappings::draft(self::ORG, ['pedagogy.class_teacher' => ['reader']], 'konto-8');
        $impact = RoleMappings::validate($id, 'konto-8');

        $affected = AccessInspector::affected(self::ORG, $impact['roles'], 'konto-8');

        $this->assertCount(1, $affected);
        $this->assertSame('konto-17', $affected[0]['subject']);
        $this->assertSame('pedagogy.class_teacher', $affected[0]['function_role']);
        $this->assertSame([], $affected[0]['gained']);
        $this->assertSame(['pupils.contact'], $affected[0]['lost']);
        $event = DB::table('security_events')->where('action', 'access.inspector.previewed')->sole();
        $details = json_decode((string) $event->details, true);
        $this->assertSame(['pedagogy.class_teacher'], $details['roles']);
        $this->assertSame(1, $details['accounts']);
        $this->assertStringNotContainsString('konto-17', (string) $event->details);
    }

    /** R31, Datenminimierung: Ohne Wirkung nennt die Vorschau keine Konten; eine Rolle ohne gewonnene oder verlorene Rechte zählt nicht. */
    public function test_preview_without_effect_lists_nobody(): void
    {
        $affected = AccessInspector::affected(self::ORG, ['pedagogy.class_teacher' => ['gained' => [], 'lost' => []]], 'konto-8');

        $this->assertSame([], $affected);
        $details = json_decode((string) DB::table('security_events')->where('action', 'access.inspector.previewed')->sole()->details, true);
        $this->assertSame([], $details['roles']);
    }

    /** R19, Datenminimierung: Frühere Zuweisungen zeigt der Inspektor befristet und ohne Werte, Verweise auf einzelne Lernende nie. */
    public function test_overview_shows_only_what_is_needed(): void
    {
        $old = self::role('konto-17', 'pedagogy.teacher', ['site' => 'site-nord']);
        Assignments::revoke($old, 'konto-1');

        $now = AccessInspector::explain(self::ORG, 'konto-17', new AccessRequest('pupils.contact', self::ORG, ['class' => ['class-3a']]), 'konto-8');
        $scopes = array_column($now['assignments'], 'scopes', 'status');
        $this->assertSame(['class' => 'class-3a'], $scopes['effective']);
        $this->assertSame(['site' => '*'], $scopes['revoked']);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-04-01T08:00:00Z'));
        $later = AccessInspector::explain(self::ORG, 'konto-17', new AccessRequest('pupils.contact', self::ORG, ['class' => ['class-3a']]), 'konto-8');
        $this->assertSame(['effective'], array_column($later['assignments'], 'status'));
    }

    /** R19: Ein unbekanntes Konto ergibt dieselbe Auskunft wie eines ohne Zuweisungen; auch dieser Aufruf steht im Protokoll, ohne Geltungsbereiche. */
    public function test_unknown_account_gets_the_same_shape(): void
    {
        $result = AccessInspector::explain(self::ORG, 'konto-99', new AccessRequest('pupils.contact', self::ORG, ['class' => ['class-3a']]), 'konto-8');

        $this->assertFalse($result['allowed']);
        $this->assertSame([], $result['assignments']);
        $event = DB::table('security_events')->where('action', 'access.inspector.used')->sole();
        $this->assertSame('konto-99', $event->target_id);
        $this->assertStringNotContainsString('class-3a', (string) $event->details);
    }

    /** R2: Eine Anfrage für eine andere Organisation ergibt keinen Weg. */
    public function test_request_for_another_organization_finds_no_path(): void
    {
        $other = '0193a1b2-0000-7000-8000-00000000a002';

        $result = AccessInspector::explain(self::ORG, 'konto-17', new AccessRequest('pupils.contact', $other, ['class' => ['class-3a']]), 'konto-8');

        $this->assertFalse($result['allowed']);
        $this->assertSame('no_path', $result['reason']);
    }

    /** R19, R26, E33: Ohne `access.inspector.use` gibt es keine Auskunft; der Versuch steht als abgewiesen im Protokoll. Ohne lokalen Betrieb gar nichts. */
    public function test_needs_the_right(): void
    {
        $request = new AccessRequest('pupils.contact', self::ORG, ['class' => ['class-3a']]);

        $this->assertNotSame([], self::refused(fn () => AccessInspector::explain(self::ORG, 'konto-17', $request, 'konto-17')));
        $this->assertNotSame([], self::refused(fn () => AccessInspector::explain(self::ORG, 'konto-17', $request, 'konto-5')));   // ADV: nicht in der Vorlage
        $this->assertNotSame([], self::refused(fn () => AccessInspector::affected(self::ORG, [], 'konto-17')));
        $this->assertSame(3, DB::table('security_events')->where('action', 'like', 'access.inspector.%')->where('result', 'denied')->count());
        $this->assertSame(0, DB::table('security_events')->where('action', 'like', 'access.inspector.%')->where('result', 'ok')->count());

        config(['eduksx.access_state.local' => false]);
        $this->expectException(LogicException::class);
        AccessInspector::explain(self::ORG, 'konto-17', $request, 'konto-8');
    }

    /** E77 n, R19: Der Inspektor nennt «erhöhter Schutz» als eigenes Merkmal, auch wenn das Recht fehlt. */
    public function test_elevated_is_named_as_its_own_condition(): void
    {
        $result = AccessInspector::explain(self::ORG, 'konto-17', new AccessRequest('pupils.read_protected', self::ORG, ['class' => ['class-3a']]), 'konto-8');

        $this->assertFalse($result['allowed']);
        $this->assertSame([AccessInspector::AUDIT, AccessInspector::ELEVATED], $result['conditions']);
        $this->assertNotContains(AccessInspector::STEP_UP, $result['conditions']);
    }
}
