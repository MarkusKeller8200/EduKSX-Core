<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessLockRefused;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\AccessSession;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** Rechteverwaltung der Organisation aus einer Sitzung über Ident (Architektur MX11, MX12; F108 r, #442). Nur erfundene Konten. */
final class IdentSessionAdministrationTest extends BesideIdentTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('eduksx.access_mappings.enabled', true);
        $app['config']->set('eduksx.access_admin.enabled', true);
        $app['config']->set('eduksx.access_admin.middleware', ['web']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        IdentityLinks::link(self::identity(), self::ADMIN);
        IdentTransitions::lead(self::LED);
    }

    protected function tearDown(): void
    {
        AccessAdmin::using(null);
        parent::tearDown();
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @param  list<string>  $amr
     */
    private static function claim(array $entries, string $subject = 'sub-1', string $organization = self::LED, array $amr = ['mfa']): RoleClaim
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/plattformrolle.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($claims['eduksx_platform']);
        $claims = [...$claims, 'iss' => self::ISSUER, 'sub' => $subject, 'aud' => 'client-1', 'iat' => $now, 'exp' => $now + 300, 'amr' => $amr, 'auth_time' => $now];
        $claims['eduksx_orgs'] = [['id' => $organization, 'name' => 'Schule Beispiel']];
        $claims['eduksx_roles'] = [...$claims['eduksx_roles'], 'organization_id' => $organization, 'version' => '1', 'actor' => 'person', 'modules' => ['glossary' => array_map(
            fn (array $entry): array => ['role' => 'reader', 'scopes' => ['organization' => $organization], 'inherited' => false, 'assignment' => 'i-1', 'source_role' => 'org_admin', ...$entry], $entries)]];

        return RoleClaim::read($claims, 'glossary', $organization, 'client-1', CarbonImmutable::now());
    }

    /** @param  list<array<string, mixed>>  $entries */
    private function identSession(array $entries, string $account = self::ADMIN, string $subject = 'sub-1'): Request
    {
        $request = $this->signedIn($account, 'ident');
        $request->attributes->set(AccessGates::ROLE_CLAIM, self::claim($entries, $subject));

        return $request;
    }

    /**
     * E108, F45, R29: Der freigegebene Stand des Manifests gehört zur lokalen Quelle. Ein Claim aus Ident braucht ihn nicht
     * und wird von ihm nicht eingeschränkt; ein lokaler Claim bekommt ohne ihn weiter kein Recht.
     */
    public function test_local_release_does_not_limit_claims_from_ident(): void
    {
        config(['eduksx.access_mappings.enabled' => true]);
        $request = new AccessRequest('terms.read', self::LED, ['organization' => [self::LED]]);

        $this->identSession([[]]);
        $claim = self::claim([[]]);
        $this->assertTrue(self::reads(self::LED, $claim)->allowed);
        $this->assertCount(1, AccessCheck::scopes($claim, $request, ['organization']));

        // Rechte, die das Manifest nicht kennt, gibt auch Ident nicht
        config(['eduksx.access.roles.reader' => []]);
        $this->assertFalse(self::reads(self::LED, $claim)->allowed);
        config(['eduksx.access.roles.reader' => ['terms.read']]);

        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $local = AccessSession::roleClaim($this->signedIn(self::PERSON), self::ORG, self::PERSON);
        $this->assertNotNull($local);
        $this->assertFalse(self::reads(self::ORG, $local)->allowed);
        $this->assertSame([], AccessCheck::scopes($local, new AccessRequest('terms.read', self::ORG, ['organization' => [self::ORG]]), ['organization']));
    }

    /** Im Übergang: überprüfen, sperren und entziehen, aber nichts Neues (MX9, MX11). */
    public function test_steps_with_rights_from_ident(): void
    {
        $id = self::insert(self::LED, self::PERSON, 'pedagogy.teacher');
        $second = self::insert(self::LED, self::ADMIN2, 'pedagogy.teacher');
        $dormant = self::insert(self::LED, self::ADMIN2, 'pedagogy.teacher');
        DB::table('access_assignments')->where('id', $dormant)->update(['dormant_at' => now(), 'dormant_reason' => 'organization']);
        $this->identSession([[]]);

        $this->assertCount(1, Assignments::listFor(self::LED, self::PERSON, self::ADMIN));
        $this->assertSame(['dormant'], array_values(array_diff(array_column(Assignments::listFor(self::LED, self::ADMIN2, self::ADMIN), 'status'), ['effective'])));   // A10
        Assignments::review($id, self::ADMIN);
        Assignments::suspend($id, self::ADMIN);
        $this->assertStringContainsString('MX9', self::refused(fn () => Assignments::resume($id, self::ADMIN))[0]);
        Assignments::revoke($id, self::ADMIN);
        $this->assertSame(Assignments::REVOKED, Assignments::state($id));
        $this->assertSame(AccessState::IDENT, json_decode((string) DB::table(SecurityLog::table())->where('action', 'access.assignment.revoked')->value('details'), true)['source']);

        $this->assertStringContainsString('MX9', self::refused(fn () => Assignments::request(new Assignment(Assignment::PERSON, self::PERSON, self::LED, 'pedagogy.teacher', [],
            ['organization' => self::LED], CarbonImmutable::now()), self::ADMIN))[0]);

        // überprüfen verlängert die Frist des Übergangs nicht
        Assignments::review($second, self::ADMIN);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addDays(31));
        self::synced(self::LED);
        $this->assertSame([], Assignments::effective(self::LED, self::ADMIN2));
    }

    /** Nur ein eigener, passender Eintrag im Token dieser Anfrage gibt die Befugnis. */
    public function test_entries_that_give_nothing(): void
    {
        $id = self::insert(self::LED, self::PERSON, 'pedagogy.teacher');
        $cases = [
            'fremde Kennung' => fn () => $this->identSession([[]], subject: 'sub-9'),
            'geerbt' => fn () => $this->identSession([['inherited' => true]]),
            'delegiert' => fn () => $this->identSession([['delegated' => true, 'delegated_from' => 'i-0', 'valid_until' => '2027-01-10T00:00:00Z']]),
            'abgelaufen' => fn () => $this->identSession([['valid_until' => '2026-12-01T00:00:00Z']]),
            'ohne Recht' => fn () => $this->identSession([['source_role' => 'pedagogy.teacher']]),
            'enger' => fn () => $this->identSession([['scopes' => ['class' => 'k-1']]]),
            'ohne Token' => fn () => $this->signedIn(self::ADMIN, 'ident'),
            'anderer Anbieter' => function (): void {
                $this->signedIn(self::ADMIN, 'google')->attributes->set(AccessGates::ROLE_CLAIM, self::claim([[]]));
            },
            'ohne zweiten Faktor' => function (): void {
                $this->signedIn(self::ADMIN, 'ident')->attributes->set(AccessGates::ROLE_CLAIM, self::claim([[]], amr: ['pwd']));
            },
            'lokale Sitzung' => function (): void {
                $this->signedIn(self::ADMIN)->attributes->set(AccessGates::ROLE_CLAIM, self::claim([[]]));
            },
        ];
        foreach ($cases as $name => $session) {
            $session();
            $this->assertNotSame([], self::refused(fn () => Assignments::suspend($id, self::ADMIN)), $name);
            $this->assertFalse(AccessAdmin::allowsAssignments(self::LED, self::ADMIN, AccessAdministration::ASSIGNMENTS_SUSPEND), $name);
        }
        // eine andere Organisation deckt das Token nicht, eine andere Person erbt es nicht
        $this->identSession([[]]);
        $this->assertFalse(AccessAdmin::allowsAssignments(self::ORG, self::ADMIN, AccessAdministration::ASSIGNMENTS_READ));
        $this->assertFalse(AccessAdmin::allowsAssignments(self::LED, self::ADMIN2, AccessAdministration::ASSIGNMENTS_READ));
        $this->assertTrue(AccessAdmin::allowsAssignments(self::LED, self::ADMIN, AccessAdministration::ASSIGNMENTS_READ));

        // gesperrt in Ident, Stand veraltet
        DB::table('access_states')->where('organization_id', self::LED)->update(['synced_at' => now()->subDays(3)]);
        $this->assertFalse(AccessAdmin::allowsAssignments(self::LED, self::ADMIN, AccessAdministration::ASSIGNMENTS_READ));
    }

    /** Die eigene Zuweisung bleibt die eigene, auch unter der Kennung aus Ident; lokale Rechte und Präsidium zählen nicht. */
    public function test_own_assignment_and_president(): void
    {
        $own = self::insert(self::LED, 'sub-1', 'pedagogy.teacher');
        DB::table('access_assignments')->where('id', $own)->update(['created_at' => '2024-08-01 00:00:00', 'valid_from' => '2024-08-01 00:00:00']);
        $this->identSession([[]]);
        $this->assertStringContainsString('R32', self::refused(fn () => Assignments::review($own, self::ADMIN))[0]);
        $this->assertTrue(Assignments::reviewsDue(self::LED, self::ADMIN)[0]['own']);

        $admin = self::insert(self::LED, self::PERSON, 'org_admin');
        $this->identSession([['source_role' => 'board.president']]);
        self::refused(fn () => Assignments::review($admin, self::ADMIN));
        $this->assertFalse(AccessAdmin::allowsAssignments(self::LED, self::ADMIN, AccessAdministration::REVIEWS_MANAGE));
    }

    /** Eigene Rollen, Zuordnung und Sperren von Konten behalten ihre Regeln. */
    public function test_other_parts_keep_their_rules(): void
    {
        $this->identSession([[]]);
        foreach ([AccessAdministration::ROLES_CREATE, AccessAdministration::MAPPINGS_UPDATE, AccessAdministration::ASSIGNMENTS_SUSPEND] as $right) {
            $this->assertFalse(AccessAdmin::allows(self::LED, self::ADMIN, $right), $right);
        }
        $this->expectException(AccessLockRefused::class);
        AccessLocks::suspendAccount(self::LED, self::PERSON, self::ADMIN);
    }

    /** Ident nennt die Organisation unter einer anderen ID. */
    public function test_other_organization_id(): void
    {
        $local = '0193a1b2-0000-7000-8000-00000000a00c';
        $id = self::insert($local, self::PERSON, 'pedagogy.teacher');
        DB::table('access_ident_transitions')->where('organization_id', self::LED)->delete();
        IdentTransitions::lead($local, self::LED, 1);
        $this->identSession([[]]);
        Assignments::suspend($id, self::ADMIN);
        $this->assertSame(Assignments::SUSPENDED, Assignments::state($id));
    }

    /** Seite «Zuweisungen» in einer Sitzung über Ident: eigene Rollen, Verweis auf Ident, keine Vergabe (MX12). */
    public function test_page(): void
    {
        $id = self::insert(self::LED, self::PERSON, 'pedagogy.teacher');
        AccessAdmin::using(fn (): array => ['organization' => self::LED, 'account' => self::ADMIN]);
        // steht im Modul für die Middleware `eduksx.ident-claims`
        Event::listen(RouteMatched::class, fn ($event) => $event->request->attributes->set(AccessGates::ROLE_CLAIM, self::claim([[]])));
        $this->signedIn(self::ADMIN);
        $page = $this->withSession([Federation::SESSION_PROVIDER => 'ident', 'eduksx_access_konto' => self::PERSON])->get(route('eduksx.access.assignments'))->assertOk();
        $page->assertSee(__('eduksx::access.session_roles'))->assertSee('org_admin')->assertSee(__('eduksx::access.organization_led'))
            ->assertSee('zb-'.$id.'-sperren')->assertSee('zb-'.$id.'-entziehen')
            ->assertDontSee(__('eduksx::access.assignment_new'))->assertDontSee(__('eduksx::access.account_step_sperren'));
        $this->get(route('eduksx.access.reviews'))->assertOk();
        $this->get(route('eduksx.access.roles'))->assertForbidden();
    }
}
