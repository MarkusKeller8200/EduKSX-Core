<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessActor;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\ClaimEntry;
use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\GuestAccess;
use EduKSX\Core\Access\InvalidRoleClaim;
use EduKSX\Core\Access\LocalAssignmentDesk;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Access\RoleMapping;
use EduKSX\Core\Access\StepReason;
use EduKSX\Core\Access\SupplementaryRoles;
use EduKSX\Core\Accounts\ManagedAccount;
use EduKSX\Core\Accounts\ManagedAccounts;
use EduKSX\Core\CoreServiceProvider;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Zusatzrolle «Prüfung der eigenen Lieferung» (docs/KONZEPT-ROLLEN.md E133; Architektur DB-Standard RS12 d; #698). Nur erfundene Referenzen. */
final class SupplementaryRolesTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const ROLE = SupplementaryRoles::DELIVERY_REVIEWER;

    private const SCOPES = ['organization' => self::ORG, 'transition' => 'uebertritt-2027', 'sending_organization' => 'gemeinde-a'];

    /** @var list<string> */
    private static array $withFactor = [];

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'access-state', 'access-assignments'] as $set) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$set);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.module', 'registry');
        $app['config']->set('eduksx.access_state.enabled', true);
        $app['config']->set('eduksx.access_state.local', true);
        $app['config']->set('eduksx.access_state.ident_url', null);
        $app['config']->set('eduksx.access', self::manifest());
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {});
        self::$withFactor = ['konto-20'];
        SupplementaryRoles::secondFactorUsing(fn (string $organization, string $account): bool => $organization === self::ORG && in_array($account, self::$withFactor, true));
        Assignments::installFirstAdmin(self::ORG, 'konto-1');
        Assignments::request(new Assignment('person', 'konto-2', self::ORG, 'org_admin', [], ['organization' => self::ORG], new DateTimeImmutable('2026-08-17T00:00:00Z')), 'konto-1');
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, list<string>>  $functionRoles
     * @return array<string, mixed>
     */
    private static function manifest(array $functionRoles = []): array
    {
        $ability = fn (string $label, bool $sensitive): array => [
            'inheritable' => false, 'delegable' => false, 'protection' => $sensitive ? 'privileged' : 'normal', 'category' => 'functional', 'actors' => ['person'],
            'sensitive' => $sensitive, 'approval' => $sensitive, 'step_up' => $sensitive, 'expiry_required' => $sensitive, 'audit' => true,
            'scope_types' => ['organization', 'transition', 'sending_organization'], 'label' => $label,
        ];

        // die fünf Rechte von EduKSX-Registry #1031, je Zweck eines
        $protected = array_map(fn (string $label): array => $ability($label, true), [
            'delivery_lists.read_ahv_sensitive' => 'AHV-Nummer', 'delivery_lists.read_special_details' => 'Besondere Angaben', 'delivery_lists.export' => 'Export',
        ]);
        foreach (['delivery_lists.read_origins_protected' => 'Herkunft', 'delivery_lists.read_languages_protected' => 'Sprachen'] as $name => $label) {
            $protected[$name] = [...$ability($label, true), 'sensitive' => false, 'elevated' => true, 'export' => false, 'base_ability' => 'delivery_lists.read'];   // E77 c, h
        }

        return [
            'schema' => 2, 'mode' => 'organization',
            'abilities' => ['deliveries.read' => $ability('Lieferung lesen', false), 'delivery_lists.read' => $ability('Listen lesen', false), ...$protected],
            'roles' => ['sender' => ['deliveries.read', 'delivery_lists.read'], 'delivery_reviewer' => ['delivery_lists.read', ...array_keys($protected)]],
            'function_roles' => [...['transition.administration' => ['sender'], self::ROLE => ['delivery_reviewer']], ...$functionRoles],
        ];
    }

    /** @param  array<string, string>  $scopes */
    private static function base(string $role = 'transition.administration', array $scopes = self::SCOPES, string $until = '2027-08-01T00:00:00Z', string $subject = 'konto-20'): string
    {
        return Assignments::request(new Assignment('person', $subject, self::ORG, $role, [], $scopes, new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable($until), 'uebertritt-2027'), 'konto-1');
    }

    private static function supplement(string $base, string $by = 'konto-1', string $until = '2027-06-01T00:00:00Z'): string
    {
        return Assignments::requestSupplement($base, self::ROLE, new DateTimeImmutable($until), 'uebertritt-2027', $by);
    }

    /** Wirksame Zusatzrolle. */
    private static function granted(string $base): string
    {
        $id = self::supplement($base);
        Assignments::approve($id, 'konto-2');

        return $id;
    }

    private static function reason(callable $step): ?StepReason
    {
        try {
            DB::transaction($step);   // eine Ablehnung bricht unter PostgreSQL die Testtransaktion nicht ab
        } catch (AssignmentRefused $e) {
            return $e->reason;
        }

        return null;
    }

    private static function allowed(string $ability = 'delivery_lists.read_ahv_sensitive', string $municipality = 'gemeinde-a', ?int $factorAt = -60): bool
    {
        $now = CarbonImmutable::now('UTC');
        $claim = LocalClaim::forAccount(self::ORG, 'konto-20', $factorAt === null ? null : $now->getTimestamp() + $factorAt);

        return AccessCheck::decide($claim, new AccessRequest($ability, self::ORG, ['transition' => ['uebertritt-2027'], 'sending_organization' => [$municipality]], records: ['0193a1b2-0000-7000-8000-0000000000d1']))->allowed;
    }

    /** E133 b, c: Antrag mit Geltungsbereich der Grundzuweisung; erst die zweite Person macht ihn wirksam, der Zugriff verlangt den frischen zweiten Faktor. */
    public function test_antrag_zweite_person_und_zugriff(): void
    {
        $id = self::supplement(self::base());

        $this->assertSame(Assignments::REQUESTED, Assignments::state($id));
        $this->assertEquals(self::SCOPES, Assignments::find($id)?->scopes);
        $this->assertFalse(self::allowed());
        $this->assertFalse(self::allowed('delivery_lists.read_origins_protected'));
        $this->assertSame(StepReason::SecondPerson, self::reason(fn () => Assignments::approve($id, 'konto-1')));

        Assignments::approve($id, 'konto-2');
        $this->assertTrue(self::allowed());
        $this->assertTrue(self::allowed('delivery_lists.export'));
        $this->assertTrue(self::allowed('delivery_lists.read_origins_protected'));
        $this->assertFalse(self::allowed(factorAt: null));
        $this->assertFalse(self::allowed(municipality: 'gemeinde-b'));
    }

    /** E133 a: Ohne passende Grundrolle gibt es sie nicht, auch nicht bei anderer Gemeinde, anderem Übertritt oder kürzerer Laufzeit. */
    public function test_nur_neben_der_grundrolle_im_gleichen_bereich(): void
    {
        $direct = fn (array $scopes, string $until = '2027-06-01T00:00:00Z'): ?StepReason => self::reason(fn () => Assignments::request(new Assignment('person', 'konto-20', self::ORG, self::ROLE, [], $scopes,
            new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable($until), 'uebertritt-2027'), 'konto-1'));

        $this->assertSame(StepReason::Combination, $direct(self::SCOPES));
        foreach (['transition.principal', 'transition.teacher'] as $role) {
            $other = self::base($role);
            $this->assertSame(StepReason::MissingRight, self::reason(fn () => self::supplement($other)));
            $this->assertSame(StepReason::Combination, $direct(self::SCOPES));
        }
        self::base();
        $this->assertSame(StepReason::Combination, $direct([...self::SCOPES, 'sending_organization' => 'gemeinde-b']));
        $this->assertSame(StepReason::Combination, $direct([...self::SCOPES, 'transition' => 'uebertritt-2028']));
        $this->assertSame(StepReason::Combination, $direct(self::SCOPES, '2027-09-01T00:00:00Z'));
        $this->assertSame(StepReason::InvalidInput, $direct(['organization' => self::ORG]));
        $this->assertSame(StepReason::InvalidInput, $direct([...self::SCOPES, 'transition_class' => 'klasse-1']));
        $this->assertNull($direct(self::SCOPES));
    }

    /** E133 a: Eine auf eine Klasse eingeschränkte Grundzuweisung trägt die Zusatzrolle nicht. */
    public function test_engere_grundzuweisung_genuegt_nicht(): void
    {
        $narrow = self::base(scopes: [...self::SCOPES, 'transition_class' => 'klasse-1']);

        $this->assertSame(StepReason::InvalidInput, self::reason(fn () => self::supplement($narrow)));
        $this->assertSame(StepReason::Combination, self::reason(fn () => Assignments::request(new Assignment('person', 'konto-20', self::ORG, self::ROLE, [], self::SCOPES,
            new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2027-06-01T00:00:00Z'), 'uebertritt-2027'), 'konto-1')));
    }

    /** E133 b: Zweiter Faktor beim Antrag und bei der Genehmigung; ohne Auskunft des Moduls nie. */
    public function test_nur_mit_zweitem_faktor(): void
    {
        $base = self::base();
        $id = self::supplement($base);
        self::$withFactor = [];

        $this->assertSame(StepReason::SecondFactorMissing, self::reason(fn () => Assignments::approve($id, 'konto-2')));
        $this->assertSame(StepReason::SecondFactorMissing, self::reason(fn () => self::supplement($base)));
        self::$withFactor = ['konto-20'];
        SupplementaryRoles::secondFactorUsing(null);
        $this->assertSame(StepReason::SecondFactorMissing, self::reason(fn () => Assignments::approve($id, 'konto-2')));
    }

    /** E133 b: Niemand beantragt sie für sich selbst; wer keine Zuweisungen vergeben darf, auch nicht für andere. */
    public function test_nicht_fuer_sich_selbst_und_nicht_durch_die_abgebende_gemeinde(): void
    {
        self::$withFactor = ['konto-1', 'konto-20'];
        $own = Assignments::request(new Assignment('person', 'konto-1', self::ORG, 'transition.administration', [], self::SCOPES, new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2027-08-01T00:00:00Z'), 'uebertritt-2027'), 'konto-2');
        $base = self::base();
        self::base('transition.administration_head', subject: 'konto-21');

        $this->assertSame(StepReason::OwnAccount, self::reason(fn () => self::supplement($own)));
        $this->assertSame(StepReason::MissingRight, self::reason(fn () => self::supplement($base, 'konto-21')));
        $id = self::supplement($base);
        $this->assertSame(StepReason::MissingRight, self::reason(fn () => Assignments::approve($id, 'konto-21')));
    }

    /** E133 d: Entzug oder Sperre der Grundzuweisung beendet sie sofort und endgültig; ein offener Antrag ist abgelehnt. */
    public function test_endet_mit_entzug_und_sperre(): void
    {
        $base = self::base();
        $active = self::granted($base);
        Assignments::suspend($base, 'konto-1');
        $this->assertSame(Assignments::REVOKED, Assignments::state($active));
        $this->assertDatabaseHas('security_events', ['action' => 'access.supplement.ended', 'target_id' => $active]);
        $this->assertFalse(self::allowed());
        Assignments::resume($base, 'konto-2');
        $this->assertFalse(self::allowed());

        $open = self::supplement($base);
        Assignments::revoke($base, 'konto-1');
        $this->assertSame(Assignments::REJECTED, Assignments::state($open));
    }

    /** E133 d: Auch die Sperre des Kontos oder der Grundrolle beendet sie; nach dem Aufheben lebt sie nicht auf. */
    public function test_endet_mit_sperre_von_konto_und_rolle(): void
    {
        $base = self::base();
        $first = self::granted($base);
        AccessLocks::suspendAccount(self::ORG, 'konto-20', 'konto-1');
        AccessLocks::resumeAccount(self::ORG, 'konto-20', 'konto-2');
        $this->assertSame(Assignments::REVOKED, Assignments::state($first));
        $this->assertTrue(self::allowed('deliveries.read'));

        $second = self::granted($base);
        AccessLocks::suspendRole(self::ORG, 'transition.administration', 'konto-1');
        AccessLocks::resumeRole(self::ORG, 'transition.administration', 'konto-2');
        $this->assertSame(Assignments::REVOKED, Assignments::state($second));
    }

    /** E133 d: Ein Wechsel der Grundrolle ohne Lücke lässt sie bestehen. */
    public function test_bleibt_beim_wechsel_ohne_luecke(): void
    {
        $base = self::base();
        $id = self::granted($base);
        self::base('transition.administration_head');
        Assignments::revoke($base, 'konto-1');

        $this->assertSame(Assignments::ACTIVE, Assignments::state($id));
        $this->assertTrue(self::allowed());
    }

    /** E133 d: Endet eine nachfolgende Grundzuweisung früher, gilt die Zusatzrolle sofort nicht mehr und lebt mit einer neuen nicht auf. */
    public function test_ablauf_der_grundzuweisung(): void
    {
        $base = self::base();
        $id = self::granted($base);
        self::base('transition.administration_head', until: '2027-02-01T00:00:00Z');
        Assignments::revoke($base, 'konto-1');

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-02-01T00:00:00Z'));
        $this->assertFalse(self::allowed());
        self::base();
        $this->assertTrue(self::allowed('deliveries.read'));
        $this->assertFalse(self::allowed());
    }

    /** E133 d: Der tägliche Lauf hält fest, was ohne Grundzuweisung nicht mehr gilt. */
    public function test_taeglicher_lauf(): void
    {
        $base = self::base();
        $id = self::granted($base);
        DB::table('access_assignments')->where('id', $base)->update(['valid_until' => '2026-12-18 07:00:00']);

        $this->artisan('eduksx:zuweisungen-pruefen')->expectsOutputToContain('Zusatzrollen ohne Grundzuweisung beendet: 1.')->assertSuccessful();
        $this->assertSame(Assignments::REVOKED, Assignments::state($id));
        $this->assertSame(0, Assignments::endUnsupported(null, null, 'system'));
    }

    /** E133 e: Nie delegiert, nie ohne Konto, keine eigene Rolle darunter, nicht in der Auswahl der Seite. */
    public function test_keine_anderen_wege(): void
    {
        $base = self::base();
        $id = self::granted($base);
        $this->assertNotNull(self::reason(fn () => Assignments::delegate($id, 'konto-22', new DateTimeImmutable('2026-12-18T08:00:00Z'), new DateTimeImmutable('2027-01-31T00:00:00Z'), 'konto-20')));
        $this->assertNotSame([], CustomRole::problems('org.transition.reviewer_a', self::ROLE, 'Prüfung A', []));
        $this->assertSame([], LocalClaim::forGuest(self::ORG, 'g-1', 'z-1', self::ROLE, self::SCOPES, new DateTimeImmutable('2027-01-01T00:00:00Z'))->entries);
        $this->assertNotContains(self::ROLE, (new LocalAssignmentDesk)->roles(new AccessActor(self::ORG, 'konto-1')));

        config()->set('eduksx.guest_access.enabled', true);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('E133');
        GuestAccess::issue(self::ORG, 'transition.teacher', self::ROLE, [...self::SCOPES, 'transition_class' => 'k-1'], CarbonImmutable::now()->addDays(5), 'uebertritt-2027', 'mail');
    }

    /** E133 f: Ihre Modulrolle steht weder in der Vorlage noch in der Zuordnung einer Schule bei einer anderen Funktionsrolle. */
    public function test_modulrolle_gehoert_nur_ihr(): void
    {
        $this->assertSame([], AccessManifest::problems(self::manifest()));
        $this->assertStringContainsString('E133', implode(' ', AccessManifest::problems(self::manifest(['transition.administration' => ['sender', 'delivery_reviewer']]))));
        $this->assertStringContainsString('E133', implode(' ', RoleMapping::problems(self::manifest(), ['transition.administration' => ['delivery_reviewer']])));
        $this->assertSame([], RoleMapping::problems(self::manifest(), [self::ROLE => []]));
        $this->assertStringContainsString('E133', implode(' ', AccessManifest::problems([...self::manifest(), AccessManifest::ASSIGNABLE_ROLES => ['delivery_reviewer']])));
    }

    /** E133 f: Ihre geschützten Rechte hat im Bereich «transition» niemand sonst, auch nicht über eine andere Modulrolle; die aufnehmende Schule schon. */
    public function test_geschuetzte_rechte_gehoeren_im_bereich_nur_ihr(): void
    {
        $manifest = self::manifest(['administration.pupils' => ['office']]);
        $manifest['roles']['office'] = ['delivery_lists.read_ahv_sensitive'];
        $this->assertSame([], AccessManifest::problems($manifest));

        $wrong = $manifest;
        $wrong['function_roles']['transition.administration'] = ['sender', 'office'];
        $this->assertStringContainsString('E133', implode(' ', AccessManifest::problems($wrong)));
        $own = [...$manifest, CustomRole::MANIFEST_KEY => ['org.transition.office_a' => 'transition.administration']];
        $this->assertStringContainsString('E133', implode(' ', RoleMapping::problems($own, ['org.transition.office_a' => ['office']])));
        $this->assertSame([], RoleMapping::problems($own, ['administration.head' => ['office']]));

        $entry = fn (string $source): ClaimEntry => new ClaimEntry('office', self::SCOPES, false, 'a-1', $source);
        $this->assertCount(1, SupplementaryRoles::withoutDetours($manifest, [$entry('administration.pupils')]));
        $this->assertSame([], SupplementaryRoles::withoutDetours($manifest, [$entry('transition.administration'), $entry('org.transition.office_a')]));
    }

    /** E133 c: Jedes geschützte Recht verlangt den frischen zweiten Faktor, ein Ende und das Protokoll. */
    public function test_manifest_verlangt_zweiten_faktor(): void
    {
        foreach (['step_up', 'expiry_required'] as $flag) {
            foreach (['delivery_lists.read_ahv_sensitive', 'delivery_lists.export'] as $ability) {
                $manifest = self::manifest();
                $manifest['abilities'][$ability][$flag] = false;
                $this->assertStringContainsString('E133', implode(' ', AccessManifest::problems($manifest)), $ability.' '.$flag);
            }
        }
    }

    /** Ab Werk sagt die Kontoverwaltung des Moduls, ob das Konto einen zweiten Faktor hat; ohne sie gilt: keiner. */
    public function test_zweiter_faktor_aus_der_kontoverwaltung(): void
    {
        (new CoreServiceProvider($this->app))->boot();
        $this->assertFalse(SupplementaryRoles::hasSecondFactor(self::ORG, 'konto-20'));

        $accounts = $this->createStub(ManagedAccounts::class);
        $accounts->method('account')->willReturnCallback(fn (string $id, ?string $organization): ?ManagedAccount => $organization === self::ORG && in_array($id, ['konto-20', 'konto-21'], true)
            ? new ManagedAccount($id, $organization, 'Konto', 'konto@example.org', [], false, null, $id === 'konto-20', false, false, true) : null);
        $this->app->instance(ManagedAccounts::class, $accounts);
        $this->assertTrue(SupplementaryRoles::hasSecondFactor(self::ORG, 'konto-20'));
        $this->assertFalse(SupplementaryRoles::hasSecondFactor(self::ORG, 'konto-21'));
        $this->assertFalse(SupplementaryRoles::hasSecondFactor(self::ORG, 'konto-99'));
    }

    /** E133 d: Nach einer Lücke zwischen zwei Grundzuweisungen lebt sie nicht auf, auch ohne den täglichen Lauf; das Protokoll nennt die Folge. */
    public function test_luecke_zwischen_grundzuweisungen(): void
    {
        $base = self::base();
        $id = self::granted($base);
        self::base('transition.administration_head', until: '2027-02-01T00:00:00Z');
        Assignments::request(new Assignment('person', 'konto-20', self::ORG, 'transition.administration', [], self::SCOPES, new DateTimeImmutable('2027-02-01T12:00:00Z'),
            new DateTimeImmutable('2027-08-01T00:00:00Z'), 'uebertritt-2027'), 'konto-1');
        Assignments::revoke($base, 'konto-1');
        $this->assertSame('2027-02-01T00:00:00+00:00', Assignments::find($id)?->validUntil?->format('c'));
        $this->assertDatabaseHas('security_events', ['action' => 'access.supplement.shortened', 'target_id' => $id]);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-02-01T13:00:00Z'));
        $this->assertTrue(self::allowed('deliveries.read'));
        $this->assertFalse(self::allowed());
    }

    /** E133 f: Aus Ident gilt sie nie: Ein Token mit der Rolle ist ungültig, und ihre Modulrolle auf anderem Weg gibt kein Recht. */
    public function test_nie_aus_ident(): void
    {
        $now = CarbonImmutable::now('UTC')->getTimestamp();
        $claims = fn (array $entry): array => ['iss' => 'https://ident.example', 'sub' => '312845729384756201', 'aud' => 'registry', 'iat' => $now, 'exp' => $now + 300, 'auth_time' => $now, 'amr' => ['mfa'], 'sid' => 's-7', 'eduksx_orgs' => [['id' => self::ORG, 'name' => 'Schule Beispiel']],
            'eduksx_roles' => ['organization_id' => self::ORG, 'version' => '1', 'actor' => 'person', 'modules' => ['registry' => [
                ['role' => 'delivery_reviewer', 'scopes' => self::SCOPES, 'inherited' => false, 'assignment' => 'a-1', 'valid_until' => '2027-06-01T00:00:00Z', ...$entry]]]]];
        $read = fn (array $entry): RoleClaim => RoleClaim::read($claims($entry), 'registry', self::ORG, 'registry', CarbonImmutable::now('UTC'));

        $detour = $read(['source_role' => 'transition.administration']);
        $this->assertCount(1, $detour->entries);
        $this->assertSame([], SupplementaryRoles::withoutDetours(self::manifest(), $detour->entries));
        $this->assertSame([], SupplementaryRoles::withoutDetours(self::manifest(), $read(['origin' => 'module'])->entries));

        try {
            $read(['source_role' => self::ROLE]);
            $this->fail('Ein Token aus Ident mit der Zusatzrolle hätte abgewiesen werden müssen.');
        } catch (InvalidRoleClaim $e) {
            $this->assertStringContainsString('E133', implode(' ', $e->reasons));
        }
    }
}
