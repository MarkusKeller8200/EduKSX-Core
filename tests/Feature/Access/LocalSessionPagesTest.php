<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AuditHolds;
use EduKSX\Core\Access\DormantAssignments;
use EduKSX\Core\Access\ManifestReleases;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Data\Actor;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Spec\Schemas;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

/** Seiten der Rechteverwaltung in einer lokalen Sitzung neben Ident (Architektur MX2 bis MX4, MX6; #473, #478). Nur erfundene Konten. */
final class LocalSessionPagesTest extends BesideIdentTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $config = $app['config'];
        $config->set('eduksx.access_mappings.enabled', true);
        $config->set('eduksx.access_admin.enabled', true);
        $config->set('eduksx.access_admin.middleware', ['web']);
        $config->set('eduksx.access.function_roles', [...(array) $config->get('eduksx.access.function_roles'), 'governance.security_officer' => ['reader'], 'governance.data_protection_officer' => ['reader']]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        ManifestReleases::baseline(self::ORG);
        AccessAdmin::using(fn (Request $request): array => ['organization' => self::ORG, 'account' => (string) $request->header('X-Konto')]);
    }

    protected function tearDown(): void
    {
        AccessAdmin::using(null);
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $session */
    private function as(string $account, array $session = []): static
    {
        $this->flushSession();
        $this->signedIn($account);

        return $this->withSession([StepUp::SESSION => now()->getTimestamp(), ...$session])->withHeader('X-Konto', $account);
    }

    private static function claim(string $sourceRole): RoleClaim
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/plattformrolle.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($claims['eduksx_platform']);
        $claims = [...$claims, 'iss' => self::ISSUER, 'sub' => 'sub-1', 'aud' => 'client-1', 'iat' => $now, 'exp' => $now + 300, 'amr' => ['mfa'], 'auth_time' => $now];
        $claims['eduksx_orgs'] = [['id' => self::LED, 'name' => 'Schule Beispiel']];
        $claims['eduksx_roles'] = [...$claims['eduksx_roles'], 'organization_id' => self::LED, 'version' => '1', 'actor' => 'person', 'modules' => ['glossary' => [
            ['role' => 'reader', 'scopes' => ['organization' => self::LED], 'inherited' => false, 'assignment' => 'i-1', 'source_role' => $sourceRole]]]];

        return RoleClaim::read($claims, 'glossary', self::LED, 'client-1', CarbonImmutable::now());
    }

    /** #473: Jeder Schritt, den die Seiten beschriften, hat eine gültige Adresse. */
    public function test_every_labelled_step_has_an_address(): void
    {
        $pattern = Route::getRoutes()->getByName('eduksx.access.assignment.step')?->wheres['step'] ?? '';
        $steps = [];
        foreach (array_keys((array) __('eduksx::access', locale: 'de')) as $key) {
            if (preg_match('/^[a-z]+_step_(?!up)(.+)$/', (string) $key, $m) === 1) {
                $steps[] = $m[1];
            }
        }
        $this->assertContains('neu-vergeben', $steps);
        foreach ($steps as $step) {
            $this->assertSame(1, preg_match('/^'.$pattern.'$/D', $step), $step);
        }
    }

    /** #507, MX8, MX11: In einer Sitzung über Ident zählt die Plattformrolle aus dem Token, in einer lokalen daneben keine lokale. */
    public function test_light_tier_page_with_ident(): void
    {
        self::platformRole(self::ADMIN2, 'user_admin');
        $this->as(self::ADMIN2)->get('/rechte/plattform')->assertForbidden();

        IdentityLinks::link(self::identity(), self::ADMIN);
        Event::listen(RouteMatched::class, fn (RouteMatched $event) => $event->request->attributes->set(AccessGates::PLATFORM_CLAIM, self::identPlatformClaim('user_admin')));
        $session = [Federation::SESSION_PROVIDER => 'ident'];
        $this->as(self::ADMIN, $session)->get('/rechte')->assertRedirect('/rechte/plattform');
        $this->as(self::ADMIN, $session)->get('/rechte/plattform')->assertOk()->assertSee('fachlich-konto')->assertDontSee('id="konto"', false);
        $this->as(self::ADMIN, $session)->post('/rechte/plattform/fachlich', ['konto' => self::PERSON, 'rolle' => 'moderation', 'gueltig_bis' => '2027-06-30'])->assertSessionHasNoErrors();
        $id = (string) DB::table(PlatformAssignments::TABLE)->where('subject', self::PERSON)->value('id');
        $this->assertSame(PlatformAssignments::ACTIVE, PlatformAssignments::state($id));
        $this->as(self::ADMIN, $session)->post("/rechte/plattform/{$id}/entziehen", ['bestaetigt' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(PlatformAssignments::REVOKED, PlatformAssignments::state($id));
    }

    /** #473, MX6: Eine ruhende Zuweisung und eine ruhende Plattformrolle über die Seite neu vergeben. */
    public function test_reinstate_through_the_pages(): void
    {
        self::insert(self::ORG, self::ADMIN, 'org_admin');
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $platform = self::platformRole(self::PERSON, 'moderation');
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->assertNotSame([], DormantAssignments::open());
        IdentityLinks::unlink(self::identity());

        $this->as(self::ADMIN)->post("/rechte/zuweisungen/{$id}/neu-vergeben", ['stand' => (string) DB::table('access_assignments')->where('id', $id)->value('lock_version')])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('revoked', DB::table('access_assignments')->where('id', $id)->value('state'));
        $this->assertSame(1, self::logged('access.assignment.reinstated'));
        // Plattformrollen vergibt nur eine Sitzung über Ident (MX11)
        config(['eduksx.access.roles.platform_admin' => ['platform.manage', 'users.manage']]);
        Event::listen(RouteMatched::class, fn (RouteMatched $event) => $event->request->attributes->set(AccessGates::PLATFORM_CLAIM, self::identPlatformClaim('platform_admin')));
        $ident = [Federation::SESSION_PROVIDER => 'ident'];
        $this->as(self::ADMIN, $ident)->get(route('eduksx.access.platform'))->assertOk()->assertSee($platform.'/neu-vergeben');
        $this->as(self::ADMIN, $ident)->post("/rechte/plattform/{$platform}/neu-vergeben")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(PlatformAssignments::REVOKED, PlatformAssignments::state($platform));
        $this->as(self::ADMIN)->post("/rechte/zuweisungen/{$id}/unbekannt")->assertNotFound();
    }

    /** #478, MX2, MX3: Lokal angemeldet gelten die lokalen Rechte auf den Halt, mit zweiter Person. */
    public function test_hold_in_a_local_session(): void
    {
        self::insert(self::ORG, self::ADMIN, 'governance.security_officer');
        self::insert(self::ORG, self::ADMIN2, 'governance.data_protection_officer');
        SecurityLog::step('login.failed', null, 'failed', self::ORG, [], null, new Actor('user', self::STAFF));
        // verknüpfte Person: Einträge unter Konto und Kennung aus Ident gehören zusammen (#434)
        IdentityLinks::link(self::identity(), self::STAFF);
        SecurityLog::step('login.failed', null, 'failed', self::ORG, ['by' => 'sub-1'], null, new Actor('user', null));
        $form = ['schritt' => 'setzen', 'geschaeftsnummer' => 'ISV-2026-014', 'anlass' => SecurityHolds::INCIDENT, 'konto' => self::STAFF, 'ueberpruefung' => '2027-03-01'];

        $this->as(self::PERSON)->get(route('eduksx.access.holds'))->assertForbidden();
        $this->as(self::ADMIN)->get(route('eduksx.access.holds'))->assertOk();
        $this->as(self::ADMIN, [StepUp::SESSION => 0])->post('/rechte/protokoll/halt', $form)->assertRedirect('/rechte/protokoll/halt')->assertSessionHasErrors('schritt');
        $this->as(self::ADMIN)->post('/rechte/protokoll/halt', $form)->assertRedirect('/rechte/protokoll/halt')->assertSessionHasNoErrors();
        $id = (string) DB::table('security_hold_requests')->value('id');
        $this->as(self::ADMIN)->post("/rechte/protokoll/halt/{$id}/bestaetigen")->assertSessionHasErrors('schritt');   // eigener Antrag
        $this->as(self::ADMIN2)->post("/rechte/protokoll/halt/{$id}/bestaetigen")->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('security_holds')->count());
        $this->assertSame(2, DB::table(SecurityHolds::ENTRIES)->join(SecurityLog::table(), SecurityLog::table().'.id', '=', 'security_event_id')->where('action', 'login.failed')->count());
    }

    /** #478, MX4: In einer Sitzung über Ident springen lokale Rechte nie ein; mit Claim gilt die Organisation aus dem Token. */
    public function test_hold_in_a_session_through_ident(): void
    {
        self::insert(self::ORG, self::ADMIN, 'governance.security_officer');
        $this->as(self::ADMIN, [Federation::SESSION_PROVIDER => 'ident'])->get(route('eduksx.access.holds'))->assertForbidden();

        $role = 'governance.security_officer';
        Event::listen(RouteMatched::class, function (RouteMatched $event) use (&$role): void {
            $event->request->attributes->set(AccessGates::ROLE_CLAIM, self::claim($role));
        });
        $this->as(self::ADMIN, [Federation::SESSION_PROVIDER => 'ident'])->get(route('eduksx.access.holds'))->assertOk();
        // lokale Sitzung: ein Claim in der Anfrage gibt nichts
        $this->as(self::PERSON)->get(route('eduksx.access.holds'))->assertForbidden();
        $role = 'pedagogy.teacher';
        $this->as(self::ADMIN, [Federation::SESSION_PROVIDER => 'ident'])->get(route('eduksx.access.holds'))->assertForbidden();
    }

    /** #478: Einen Antrag aus der anderen Quelle bestätigt niemand; er wird abgelehnt und neu gestellt. */
    public function test_hold_request_from_the_other_source_is_not_confirmed(): void
    {
        self::insert(self::ORG, self::ADMIN, 'governance.security_officer');
        $this->signedIn(self::ADMIN);
        $id = AuditHolds::request(self::ORG, self::ADMIN, AuditHolds::PLACE, ['case_ref' => 'ISV-2026-014', 'kind' => SecurityHolds::INCIDENT, 'actor_id' => self::STAFF, 'review_on' => '2027-03-01']);
        DB::table('security_hold_requests')->where('id', $id)->update(['organization_id' => self::LED]);

        $this->signedIn(self::ADMIN2, 'ident')->attributes->set(AccessGates::ROLE_CLAIM, $claim = self::claim('governance.security_officer'));
        $this->assertNotSame([], self::refused(fn () => AuditHolds::confirm(self::LED, $id, $claim)));
        AuditHolds::reject(self::LED, $id, $claim);
        $this->assertSame(0, DB::table('security_holds')->count());
    }
}
