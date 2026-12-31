<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\ManifestRelease;
use EduKSX\Core\Access\ManifestReleases;
use EduKSX\Core\Access\ManifestRightsReleased;
use EduKSX\Core\Access\MappingRefused;
use EduKSX\Core\Access\RightsReclassified;
use EduKSX\Core\Data\CoreDescriptions;
use EduKSX\Core\Data\DataClasses;
use EduKSX\Core\Database\TableKinds;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/**
 * Freigegebener Stand des Manifests je Organisation (docs/KONZEPT-ROLLEN.md «Lebenszyklus eines Moduls»; Etappe 2c,
 * #157). Jeder Test nennt die Regel, die er belegt (R35).
 */
final class ManifestReleasesTest extends TestCase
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
                'pupils.list' => self::ability('Klassenliste lesen'),
                'reports.read' => self::ability('Berichte lesen', ['inheritable' => false, 'approval' => true]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'contact' => ['pupils.contact'], 'counsellor' => ['reports.read'], 'lister' => ['pupils.list']],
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
            // eigene Teiltransaktion: eine Ablehnung bricht unter PostgreSQL die Testtransaktion nicht ab
            DB::transaction($step);
        } catch (MappingRefused $e) {
            return $e->problems;
        }

        return [];
    }

    /** Darf die Klassenlehrperson das Recht in ihrer Klasse ausüben? */
    private static function allowed(string $ability, bool $fresh = false): bool
    {
        return AccessCheck::decide(LocalClaim::forAccount(self::ORG, 'konto-17', $fresh ? CarbonImmutable::now()->getTimestamp() - 60 : null), new AccessRequest($ability, self::ORG, ['class' => ['class-3a']], ['0193a1b2-0000-7000-8000-0000000000e1']))->allowed;
    }

    /**
     * Update des Moduls: Modulrollen des Manifests ändern.
     *
     * @param  array<string, list<string>>  $roles
     */
    private static function update(array $roles): void
    {
        $manifest = (array) config('eduksx.access');
        $manifest['roles'] = [...(array) $manifest['roles'], ...$roles];
        config(['eduksx.access' => $manifest]);
    }

    /** R28, R29: Ein Update mit neuem Recht vergibt es erst nach der Freigabe; geschützte Rechte bestätigt eine zweite Person. */
    public function test_new_right_takes_effect_after_release(): void
    {
        $this->assertTrue(self::allowed('pupils.contact'));
        $this->assertSame([], ManifestReleases::pending(self::ORG));

        self::update(['contact' => ['pupils.contact', 'reports.read']]);

        $this->assertFalse(self::allowed('reports.read'));
        $this->assertTrue(self::allowed('pupils.contact'));   // Unverändertes gilt weiter
        $this->assertSame(['contact' => ['reports.read']], ManifestReleases::pending(self::ORG));

        $id = ManifestReleases::release(self::ORG, 'konto-8');
        $this->assertSame(ManifestReleases::REQUESTED, ManifestReleases::state(self::ORG, $id));
        $this->assertFalse(self::allowed('reports.read'));
        $this->assertNotSame([], self::refused(fn () => ManifestReleases::approve($id, 'konto-8')));    // ohne das Recht, und der eigene Antrag
        $this->assertNotSame([], self::refused(fn () => ManifestReleases::approve($id, 'konto-17')));
        ManifestReleases::approve($id, 'konto-1');

        $this->assertTrue(self::allowed('reports.read'));
        $this->assertSame([], ManifestReleases::pending(self::ORG));
        $this->assertSame(1, DB::table('access_manifest_releases')->where('state', 'active')->count());
        // F100 d (#340): der Zeitpunkt der Ablösung steht in einem eigenen Feld
        $this->assertSame([CarbonImmutable::now('UTC')->toDateTimeString()], array_map(fn ($t) => CarbonImmutable::parse((string) $t, 'UTC')->toDateTimeString(),
            DB::table('access_manifest_releases')->where('state', 'superseded')->pluck('superseded_at')->all()));
        $this->assertSame(['access.manifest.installed', 'access.manifest.requested', 'access.manifest.approved'],
            DB::table('security_events')->where('action', 'like', 'access.manifest.%')->orderBy('id')->pluck('action')->all());
    }

    /** R28, GR1, GR2 (#470): Eine Rolle, deren Rechte auf die Freigabe warten, ist keine Zugangsrolle und sperrt nichts Unverändertes. */
    public function test_waiting_role_is_no_access_role(): void
    {
        self::update(['member' => []]);
        config(['eduksx.access.access_role' => 'member']);
        $this->assertSame([], AccessManifest::problems((array) config('eduksx.access')));
        $this->assertTrue(self::allowed('pupils.contact'));

        self::update(['new' => ['reports.read'], 'newer' => ['pupils.list']]);
        $this->assertTrue(self::allowed('pupils.contact'));   // drei leere Rollen im freigegebenen Stand
        $this->assertFalse(self::allowed('reports.read'));

        // Eigenschaft eines Rechts geändert: die Rolle an org_admin wartet
        config(['eduksx.access.function_roles.org_admin' => ['lister']]);
        ManifestReleases::approve(ManifestReleases::release(self::ORG, 'konto-8'), 'konto-1');
        $manifest = (array) config('eduksx.access');
        $manifest['abilities']['pupils.list']['approval'] = true;
        config(['eduksx.access' => $manifest]);
        $this->assertArrayHasKey('lister', ManifestReleases::pending(self::ORG));
        $this->assertTrue(self::allowed('pupils.contact'));
    }

    /** R29: Ein entferntes Recht ist sofort weg, ohne Freigabe; ein normales neues Recht gibt eine Person allein frei. */
    public function test_removed_right_is_gone_at_once(): void
    {
        self::update(['contact' => []]);
        $this->assertFalse(self::allowed('pupils.contact'));

        self::update(['contact' => ['pupils.contact', 'pupils.list']]);
        $this->assertTrue(self::allowed('pupils.contact'));
        $this->assertFalse(self::allowed('pupils.list'));
        $id = ManifestReleases::release(self::ORG, 'konto-8');

        $this->assertSame(ManifestReleases::ACTIVE, ManifestReleases::state(self::ORG, $id));
        $this->assertTrue(self::allowed('pupils.list'));
        $this->assertNotSame([], self::refused(fn () => ManifestReleases::release(self::ORG, 'konto-8')));   // es wartet nichts
    }

    /** R29, E39, E46: «Von selbst freigeben» schaltet nur eine zweite Person ein; danach werden normale Rechte mit Meldung wirksam, geschützte warten. */
    public function test_auto_release_needs_a_second_person_and_skips_protected_rights(): void
    {
        Event::fake([ManifestRightsReleased::class]);
        $this->assertSame(0, ManifestReleases::sync());
        $id = ManifestReleases::release(self::ORG, 'konto-8', autoRelease: true);
        $this->assertSame(ManifestReleases::REQUESTED, ManifestReleases::state(self::ORG, $id));
        $this->assertFalse(ManifestReleases::autoRelease(self::ORG));
        ManifestReleases::approve($id, 'konto-1');
        $this->assertTrue(ManifestReleases::autoRelease(self::ORG));

        self::update(['reader' => ['pupils.read', 'pupils.list'], 'contact' => ['pupils.contact', 'reports.read']]);
        $this->assertFalse(self::allowed('pupils.list'));

        $this->assertSame(1, ManifestReleases::sync());
        $this->assertSame(0, ManifestReleases::sync());

        $this->assertTrue(self::allowed('pupils.list'));
        $this->assertFalse(self::allowed('reports.read'));
        $this->assertSame(['contact' => ['reports.read']], ManifestReleases::pending(self::ORG));
        Event::assertDispatched(ManifestRightsReleased::class, fn (ManifestRightsReleased $e): bool => $e->organizationId === self::ORG && $e->rights === ['reader' => ['pupils.list']]);
        $this->assertSame(1, DB::table('security_events')->where('action', 'access.manifest.auto_released')->count());
    }

    /** Ausgangslage für E77 p: Die Klassenlehrperson hat ein Recht `*_protected` und hat ihre Rolle an konto-19 delegiert. */
    private static function elevated(bool $auto = false): string
    {
        $manifest = (array) config('eduksx.access');
        $manifest['abilities']['pupils.read_protected'] = self::ability('Felder mit erhöhtem Schutz lesen', ['inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'elevated' => true]);
        $manifest['roles']['contact'] = ['pupils.contact', 'pupils.read', 'pupils.read_protected'];
        config(['eduksx.access' => $manifest]);
        ManifestReleases::approve(ManifestReleases::release(self::ORG, 'konto-8', $auto), 'konto-1');
        $source = (string) DB::table('access_assignments')->where('subject', 'konto-17')->value('id');
        $delegation = Assignments::delegate($source, 'konto-19', new DateTimeImmutable('2026-12-18T00:00:00Z'), new DateTimeImmutable('2027-02-01T00:00:00Z'), 'konto-17');
        Assignments::approve($delegation, 'konto-1');
        Assignments::approve(Assignments::delegate($source, 'konto-20', new DateTimeImmutable('2026-12-18T00:00:00Z'), new DateTimeImmutable('2027-02-01T00:00:00Z'), 'konto-17'), 'konto-1');

        return $delegation;
    }

    /** Update: das Feld ist neu «besonders schützenswert». */
    private static function reclassify(): void
    {
        $manifest = (array) config('eduksx.access');
        unset($manifest['abilities']['pupils.read_protected']);
        $manifest['abilities']['pupils.read_sensitive'] = self::ability('Besonders schützenswerte Felder lesen', ['inheritable' => false, 'delegable' => false,
            'protection' => 'privileged', 'sensitive' => true, 'approval' => true, 'step_up' => true]);
        $manifest['roles']['contact'] = ['pupils.contact', 'pupils.read', 'pupils.read_sensitive'];
        config(['eduksx.access' => $manifest]);
    }

    /** E77 p (#297): Ein Wechsel der Einstufung wird mit den betroffenen Rollen gemeldet, bevor er wirkt; mit der Freigabe enden die Delegationen, Zuweisungen bleiben. */
    public function test_reclassified_right_is_reported_and_delegations_end(): void
    {
        $delegation = self::elevated();
        $this->assertTrue(self::allowed('pupils.read_protected', true));
        $assignments = DB::table('access_assignments')->whereNull('delegated_from')->orderBy('id')->get()->toJson();
        Event::fake([RightsReclassified::class]);
        $this->assertSame([], ManifestReleases::reclassified(self::ORG));

        self::reclassify();
        $changes = [['from' => 'pupils.read_protected', 'to' => 'pupils.read_sensitive', 'module_roles' => ['contact'], 'function_roles' => ['pedagogy.class_teacher']]];
        $this->assertSame($changes, ManifestReleases::reclassified(self::ORG));
        $id = ManifestReleases::release(self::ORG, 'konto-8');
        Event::assertDispatched(RightsReclassified::class, fn (RightsReclassified $e): bool => $e->organizationId === self::ORG && $e->changes === $changes);
        // vor dem Wirksamwerden: gemeldet, noch nichts geändert
        $this->assertSame(ManifestReleases::REQUESTED, ManifestReleases::state(self::ORG, $id));
        $this->assertFalse(self::allowed('pupils.read_protected', true));
        $this->assertFalse(self::allowed('pupils.read_sensitive', true));
        $this->assertSame(Assignments::ACTIVE, Assignments::state($delegation));
        ManifestReleases::sync();
        Event::assertDispatchedTimes(RightsReclassified::class, 1);   // je Stand einmal

        ManifestReleases::approve($id, 'konto-1');
        $this->assertTrue(self::allowed('pupils.read_sensitive', true));
        $this->assertSame(Assignments::REVOKED, Assignments::state($delegation));
        $this->assertSame(2, DB::table('security_events')->where('action', 'access.delegation.ended')->count());
        $this->assertSame($assignments, DB::table('access_assignments')->whereNull('delegated_from')->orderBy('id')->get()->toJson());
        $this->assertSame([], ManifestReleases::reclassified(self::ORG));
        $entry = DB::table('security_events')->where('action', 'access.manifest.reclassified')->sole();
        $this->assertStringContainsString('pupils.read_protected', (string) $entry->details);
    }

    /** E77 p (#297): Auch mit «von selbst freigeben» und nach einem weiteren Update geht der Wechsel nicht verloren; die Meldung kommt mit dem täglichen Lauf. */
    public function test_reclassification_survives_auto_release(): void
    {
        $delegation = self::elevated(auto: true);
        Event::fake([RightsReclassified::class]);
        self::reclassify();
        self::update(['reader' => ['pupils.read', 'pupils.list']]);
        $this->assertSame(1, ManifestReleases::sync());   // gibt nur `pupils.list` frei
        Event::assertDispatchedTimes(RightsReclassified::class, 1);
        $this->assertFalse(self::allowed('pupils.read_protected', true));
        $this->assertFalse(self::allowed('pupils.read_sensitive', true));
        $this->assertCount(1, ManifestReleases::reclassified(self::ORG));
        $this->assertSame(Assignments::ACTIVE, Assignments::state($delegation));

        ManifestReleases::approve(ManifestReleases::release(self::ORG, 'konto-8'), 'konto-1');
        $this->assertSame(Assignments::REVOKED, Assignments::state($delegation));
    }

    /** E77 p (#297): Kommt das neue Recht erst mit einem späteren Update und in einer anderen Modulrolle, fällt der Wechsel trotzdem auf. */
    public function test_reclassification_across_two_updates_is_found(): void
    {
        $delegation = self::elevated();
        Event::fake([RightsReclassified::class]);
        self::update(['contact' => ['pupils.contact', 'pupils.read', 'reports.read']]);   // erstes Update: Recht weg, etwas anderes neu
        ManifestReleases::approve(ManifestReleases::release(self::ORG, 'konto-8'), 'konto-1');
        Event::assertNotDispatched(RightsReclassified::class);
        $this->assertSame(Assignments::ACTIVE, Assignments::state($delegation));
        $this->assertFalse(self::allowed('pupils.read_protected', true));

        self::reclassify();
        $manifest = (array) config('eduksx.access');
        $manifest['roles'] = [...array_diff_key((array) $manifest['roles'], ['contact' => 1]), 'carer' => $manifest['roles']['contact']];
        $manifest['function_roles'] = ['pedagogy.teacher' => ['reader'], 'pedagogy.class_teacher' => ['carer']];
        config(['eduksx.access' => $manifest]);
        $this->assertSame([['from' => 'pupils.read_protected', 'to' => 'pupils.read_sensitive', 'module_roles' => ['contact'], 'function_roles' => ['pedagogy.class_teacher']]],
            ManifestReleases::reclassified(self::ORG));
        ManifestReleases::approve(ManifestReleases::release(self::ORG, 'konto-8'), 'konto-1');
        $this->assertSame(Assignments::REVOKED, Assignments::state($delegation));
        $this->assertSame([], ManifestReleases::reclassified(self::ORG));
    }

    /** E77 p (#297): Kam die Meldung nicht an, wirkt das neue Recht nicht; der tägliche Lauf meldet erneut. */
    public function test_release_waits_for_the_report(): void
    {
        self::elevated();
        $fails = true;
        $received = 0;
        Event::listen(RightsReclassified::class, function () use (&$fails, &$received): void {
            if ($fails) {
                throw new \RuntimeException('Mailversand gestört');
            }
            $received++;
        });
        self::reclassify();
        $id = ManifestReleases::release(self::ORG, 'konto-8');
        $this->assertStringContainsString('noch nicht gemeldet', implode(' ', self::refused(fn () => ManifestReleases::approve($id, 'konto-1'))));
        $this->assertFalse(self::allowed('pupils.read_sensitive', true));

        $fails = false;
        ManifestReleases::sync();
        ManifestReleases::sync();
        $this->assertSame(1, $received);
        ManifestReleases::approve($id, 'konto-1');
        $this->assertTrue(self::allowed('pupils.read_sensitive', true));
    }

    /** E77 p (#297): Fällt nur ein Recht weg oder kommt nur eines dazu, ist das kein Wechsel der Einstufung. */
    public function test_only_a_change_of_group_counts_as_reclassified(): void
    {
        $before = ['a' => ['x.read_protected' => '1', 'x.write_protected' => '1'], 'b' => ['x.read_protected' => '1'], 'c' => ['x.read_sensitive' => '1']];
        $this->assertSame([], ManifestRelease::reclassified($before, ['a' => ['x.write_protected' => '1'], 'b' => [], 'c' => ['x.read_sensitive' => '1']]));
        $this->assertSame([], ManifestRelease::reclassified($before, [...$before, 'd' => ['x.read_sensitive' => '1', 'y.read_sensitive' => '1']]));
        $this->assertSame([['from' => 'x.read_protected', 'to' => 'x.read_sensitive', 'module_roles' => ['a', 'b']]],
            ManifestRelease::reclassified($before, ['a' => ['x.read_sensitive' => '1', 'x.write_protected' => '1'], 'b' => [], 'c' => ['x.read_sensitive' => '1']]));
    }

    /** R28: Ohne freigegebenen Stand gibt keine Modulrolle ein Recht; den ersten hält die Installation mit Auftragsreferenz fest. */
    public function test_without_baseline_nothing_is_granted(): void
    {
        DB::table('access_manifest_releases')->delete();
        $this->assertFalse(self::allowed('pupils.contact'));
        $this->assertNotSame([], self::refused(fn () => ManifestReleases::release(self::ORG, 'konto-8')));

        $this->artisan('eduksx:manifest-freigeben', ['organisation' => self::ORG])->assertFailed();   // ohne Auftrag
        $this->artisan('eduksx:manifest-freigeben', ['organisation' => self::ORG, '--auftrag' => 'SP-2026/120', '--kuerzel' => 'ab'])->assertSuccessful();
        $this->assertTrue(self::allowed('pupils.contact'));
        $this->artisan('eduksx:manifest-freigeben', ['organisation' => self::ORG, '--auftrag' => 'SP-2026/121', '--kuerzel' => 'ab'])->assertFailed();   // nur der erste Stand
        $this->assertSame('SP-2026/120', DB::table('access_manifest_releases')->where('state', 'active')->value('reference'));
    }

    /** R15, R26: Freigeben verlangt `access.mappings.update`, bestätigen `access.approvals.approve`; wer nichts damit zu tun hat, erfährt nichts. */
    public function test_steps_need_the_right(): void
    {
        self::update(['contact' => ['pupils.contact', 'reports.read']]);
        foreach (['konto-1', 'konto-17', 'konto-99'] as $by) {   // Organisations-Admin ohne `access.mappings.update`, Fachrolle, ohne Rolle
            $this->assertNotSame([], self::refused(fn () => ManifestReleases::release(self::ORG, $by)), $by);
        }
        $this->assertNotSame([], self::refused(fn () => ManifestReleases::release('keine-uuid', 'konto-8')));
        $id = ManifestReleases::release(self::ORG, 'konto-5');
        $missing = self::refused(fn () => ManifestReleases::approve('0193a1b2-0000-7000-8000-0000000000ff', 'konto-17'));
        $this->assertNotSame([], $missing);
        $this->assertSame($missing, self::refused(fn () => ManifestReleases::approve($id, 'konto-17')));
        $this->assertNotSame([], self::refused(fn () => ManifestReleases::approve($id, 'konto-5')));   // nie selbst
        ManifestReleases::reject($id, 'konto-1');
        $this->assertSame(ManifestReleases::REJECTED, ManifestReleases::state(self::ORG, $id));
        $this->assertFalse(self::allowed('reports.read'));
    }

    /** R11: Gibt ein Update einer Funktionsrolle in der Vorlage eine weitere Modulrolle, gilt sie erst nach der Freigabe durch eine zweite Person. */
    public function test_new_template_mapping_takes_effect_after_release(): void
    {
        $this->assertFalse(self::allowed('reports.read'));
        $manifest = (array) config('eduksx.access');
        $manifest['function_roles'] = ['pedagogy.teacher' => ['reader'], 'pedagogy.class_teacher' => ['contact', 'counsellor']];
        config(['eduksx.access' => $manifest]);

        $this->assertFalse(self::allowed('reports.read'));
        $this->assertTrue(self::allowed('pupils.contact'));   // Unverändertes gilt weiter
        $this->assertSame(['@template' => ['pedagogy.class_teacher/counsellor']], ManifestReleases::pending(self::ORG));

        $id = ManifestReleases::release(self::ORG, 'konto-8');
        $this->assertSame(ManifestReleases::REQUESTED, ManifestReleases::state(self::ORG, $id));
        $this->assertFalse(self::allowed('reports.read'));
        ManifestReleases::approve($id, 'konto-1');

        $this->assertTrue(self::allowed('reports.read'));
        $this->assertSame([], ManifestReleases::pending(self::ORG));
    }

    /** R31: Vor der Freigabe zeigt die Wirkungsanalyse, welche Funktionsrollen Rechte gewinnen. */
    public function test_impact_names_the_function_roles(): void
    {
        $this->assertSame([], ManifestReleases::impact(self::ORG));

        self::update(['contact' => ['pupils.contact', 'reports.read']]);

        $this->assertSame(['pedagogy.class_teacher' => ['gained' => ['reports.read'], 'lost' => []]], ManifestReleases::impact(self::ORG));
    }

    /** R11: Ein Stand aus der Zeit vor Vorlage und Katalog lässt sich nur mit zweiter Person nachziehen; danach wartet nichts mehr. */
    public function test_older_snapshot_is_captured_with_a_second_person(): void
    {
        $row = DB::table('access_manifest_releases')->where('state', 'active')->first();
        $snapshot = (array) json_decode((string) $row->snapshot, true);
        unset($snapshot['@template'], $snapshot['@parents']);
        DB::table('access_manifest_releases')->where('id', $row->id)->update(['snapshot' => json_encode((object) $snapshot)]);

        $id = ManifestReleases::release(self::ORG, 'konto-8');
        $this->assertSame(ManifestReleases::REQUESTED, ManifestReleases::state(self::ORG, $id));
        ManifestReleases::approve($id, 'konto-1');

        $this->assertNotSame([], self::refused(fn () => ManifestReleases::release(self::ORG, 'konto-8')));   // nichts wartet mehr
        $this->assertNull(ManifestReleases::state('0193a1b2-0000-7000-8000-00000000b002', $id));   // andere Organisation
    }

    /** Tabelle nach den Datenbank-Standards: Hauptobjekt der Organisation, jede Spalte mit Datenklasse und Beschreibung. */
    public function test_table_conforms_to_standard(): void
    {
        $this->assertSame([], TableKinds::problems('access_manifest_releases'));
        foreach (Schema::getColumnListing('access_manifest_releases') as $column) {
            $this->assertTrue(DataClasses::has('access_manifest_releases', $column), $column);
        }
        $this->assertArrayHasKey('access_manifest_releases', CoreDescriptions::TABLES);
    }
}
