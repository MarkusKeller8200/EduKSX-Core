<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\AccessGates;
use EduKSX\Core\Access\AccessLockRefused;
use EduKSX\Core\Access\AccessLocks;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\AccessSession;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\DormantAssignments;
use EduKSX\Core\Access\EmergencyRole;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\LocalClaim;
use EduKSX\Core\Access\LocalStanding;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\PlatformClaim;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\ExternalPrivileges;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\ModeAccounts;
use EduKSX\Core\Http\Middleware\SessionTimeout;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lokale Zuweisungen neben Zuweisungen aus Ident (EduKSX-Architektur KONZEPT-ROLLEN §8h MX1–MX20; docs/KONZEPT-ROLLEN.md
 * E108; #442). Jeder Test nennt die Regel, die er belegt (R35). Nur erfundene Referenzen.
 */
final class LocalBesideIdentTest extends TestCase
{
    use RefreshDatabase;

    /** Selbst gegründet, bleibt lokal (SG8). */
    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    /** Führt Ident. */
    private const LED = '0193a1b2-0000-7000-8000-00000000a002';

    private const ISSUER = 'https://ident.example.test';

    private const ADMIN = '0f1e2d3c-0000-4000-8000-000000000001';

    private const ADMIN2 = '0f1e2d3c-0000-4000-8000-000000000002';

    private const PERSON = '0f1e2d3c-0000-4000-8000-000000000003';

    private const EMERGENCY = '0f1e2d3c-0000-4000-8000-000000000004';

    private const STAFF = '0f1e2d3c-0000-4000-8000-000000000005';

    /** @var list<array<string, mixed>> */
    private array $entries = [];

    protected function defineDatabaseMigrations(): void
    {
        foreach (['security', 'access-state', 'access-assignments', 'federation'] as $set) {
            $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/'.$set);
        }
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $config = $app['config'];
        $config->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $config->set('eduksx.module', 'glossary');
        $config->set('eduksx.access_state', [...$config->get('eduksx.access_state'), 'enabled' => true, 'local' => true, 'local_with_ident' => true, 'ident_url' => self::ISSUER]);
        $config->set('eduksx.federation.providers', [
            'ident' => ['kind' => 'generic', 'issuer' => self::ISSUER, 'client_id' => 'client-1'],
            'google' => ['kind' => 'google', 'client_id' => 'client-2', 'domains' => 'schule.example'],
        ]);
        $config->set('eduksx.federation.ident_provider', 'ident');
        $platform = ['inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'category' => 'functional', 'actors' => ['person'], 'sensitive' => false,
            'approval' => false, 'step_up' => true, 'expiry_required' => true, 'audit' => true, 'scope_types' => [], 'label' => 'Moderieren', 'context' => 'platform'];
        $config->set('eduksx.access', [
            'schema' => 2,
            'mode' => 'hybrid',
            'abilities' => [
                'terms.read' => [...$platform, 'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'step_up' => false, 'expiry_required' => false,
                    'scope_types' => ['organization'], 'label' => 'Begriffe lesen', 'context' => 'organization'],
                'proposals.moderate' => $platform,
                'users.manage' => [...$platform, 'category' => 'access', 'label' => 'Plattformrollen verwalten'],
                'platform.manage' => [...$platform, 'category' => 'technical', 'label' => 'Plattform verwalten'],
                'signin.repair' => [...$platform, 'category' => 'technical', 'label' => 'Anmeldung prüfen und zurückstellen'],
            ],
            'roles' => ['reader' => ['terms.read'], 'moderation' => ['proposals.moderate'], 'user_admin' => ['users.manage'], 'platform_admin' => ['platform.manage'], 'signin_repair' => ['signin.repair']],
            'function_roles' => ['pedagogy.teacher' => ['reader'], 'org_admin' => ['reader']],
            'functional_platform_roles' => ['moderation'],
        ]);
        $config->set('eduksx.access_platform', [...(array) $config->get('eduksx.access_platform'), 'operator_role' => 'platform_admin', 'grant_ability' => 'users.manage', 'emergency_role' => 'signin_repair']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23T08:00:00Z'));
        AccessAudit::using(function (array $entry): void {
            $this->entries[] = $entry;
        });
        Federation::accountsUsing(new BesideAccounts(array_map(fn (string $id): array => ['id' => $id, 'password' => 'x',
            'emergency' => $id === self::EMERGENCY, 'privileged' => $id !== self::STAFF, 'external' => ! in_array($id, [self::EMERGENCY, self::STAFF], true)],
            [self::ADMIN, self::ADMIN2, self::PERSON, self::EMERGENCY, self::STAFF])));
        self::synced(AccessState::PLATFORM);
        self::synced(self::LED);
    }

    protected function tearDown(): void
    {
        AccessAudit::using(null);
        Federation::accountsUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private static function synced(string $key): void
    {
        $now = now('UTC')->startOfSecond();
        DB::table('access_states')->updateOrInsert(['organization_id' => $key, 'source' => 'ident'], [
            'id' => (string) Str::uuid7(), 'security_version' => 1, 'configuration_version' => '1', 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    }

    private static function mode(string $mode): void
    {
        DB::table(AuthMode::TABLE)->insert(['id' => (string) Str::uuid7(), 'mode' => $mode, 'reason' => 'command', 'provider' => $mode === 'local' ? null : 'ident', 'changed_at' => now('UTC')->startOfSecond()]);
    }

    private static function identity(string $subject = 'sub-1'): Identity
    {
        return new Identity(provider: 'ident', issuer: self::ISSUER, subject: $subject);
    }

    /** Sitzung in der laufenden Anfrage; `$provider` null = lokal angemeldet. */
    private function signedIn(?string $account, ?string $provider = null): Request
    {
        $request = Request::create('/');
        $session = app('session')->driver('array');
        $session->flush();
        $request->setLaravelSession($session);
        if ($provider !== null) {
            $session->put(Federation::SESSION_PROVIDER, $provider);
        }
        app()->instance('request', $request);
        $account === null ? Auth::forgetUser() : Auth::setUser(new GenericUser(['id' => $account, 'remember_token' => null]));

        return $request;
    }

    private static function insert(string $organization, string $subject, string $role, bool $sensitive = false): string
    {
        $id = (string) Str::uuid7();
        DB::table('access_assignments')->insert(['id' => $id, 'organization_id' => $organization, 'actor' => 'person', 'subject' => $subject, 'function_role' => $role,
            'scopes' => json_encode(['organization' => $organization]), 'valid_from' => '2026-08-01 00:00:00', 'state' => 'active', 'sensitive' => $sensitive,
            'requested_by_id' => 'system', 'created_at' => now(), 'created_by_id' => 'system', 'updated_at' => now(), 'updated_by_id' => 'system']);

        return $id;
    }

    private static function platformRole(string $subject, string $role): string
    {
        $id = (string) Str::uuid7();
        DB::table('access_platform_assignments')->insert(['id' => $id, 'actor' => 'person', 'subject' => $subject, 'role' => $role, 'valid_from' => '2026-12-01 00:00:00',
            'valid_until' => '2027-11-01 00:00:00', 'state' => 'active', 'tier' => $role === 'moderation' ? 'light' : 'standard', 'requested_by_id' => 'konto-a', 'decided_by_id' => 'konto-b', 'decided_at' => now(),
            'reviewed_at' => '2026-12-01 00:00:00', 'created_at' => now(), 'created_by_id' => 'system', 'updated_at' => now(), 'updated_by_id' => 'system']);

        return $id;
    }

    private static function identPlatformClaim(string $role): PlatformClaim
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/plattformrolle.json'), true, flags: JSON_THROW_ON_ERROR);
        $claims = [...$claims, 'iss' => self::ISSUER, 'sub' => 'sub-1', 'aud' => 'client-1', 'iat' => $now, 'exp' => $now + 300, 'amr' => ['mfa'], 'auth_time' => $now];
        $claims['eduksx_platform'] = ['version' => '1', 'actor' => 'person', 'modules' => ['glossary' => [['role' => $role, 'assignment' => 'p-4', 'valid_until' => '2027-06-30T22:00:00Z']]]];
        $claims['eduksx_roles']['modules'] = ['glossary' => []];

        return PlatformClaim::read($claims, 'glossary', 'client-1', CarbonImmutable::now());
    }

    private static function reads(string $organization, RoleClaim $claim): AccessDecision
    {
        return AccessCheck::decide($claim, new AccessRequest('terms.read', $organization, ['organization' => [$organization]]));
    }

    private static function logged(string $action): int
    {
        return DB::table(SecurityLog::table())->where('action', $action)->count();
    }

    private static function shownStatus(string $organization, string $subject): string
    {
        return Assignments::overview($organization, $subject)[0]['status'];
    }

    /** @return list<string> */
    private static function refused(callable $step): array
    {
        try {
            DB::transaction($step);
        } catch (AssignmentRefused $e) {
            return $e->problems;
        }
        self::fail('Erwartet: abgewiesen.');
    }

    /** #442 (a), MX1, MX7: Ein lokales Konto behält seine Rollen, wenn Ident angeschlossen ist. */
    public function test_local_account_keeps_its_roles(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $request = $this->signedIn(self::PERSON);

        $claim = AccessSession::roleClaim($request, self::ORG, self::PERSON);
        $this->assertNotNull($claim);
        $this->assertSame('local', $claim->source);
        $this->assertTrue(self::reads(self::ORG, $claim)->allowed);
        $this->assertNull(AccessSession::hint($request));
    }

    /** Ohne den eigenen Schalter ändert ein Update nichts: Mit Adresse von Ident führt Ident allein. */
    public function test_switch_is_off_by_default(): void
    {
        config(['eduksx.access_state.local_with_ident' => false]);
        $this->assertFalse(AccessState::local());
        $this->assertFalse(AccessState::beside());
        $this->assertNull(AccessSession::roleClaim($this->signedIn(self::PERSON), self::ORG, self::PERSON));
        $this->assertFalse((require __DIR__.'/../../../config/eduksx.php')['access_state']['local_with_ident']);
    }

    /** MX6: In Produktion bleibt der lokale Teil neben Ident aus, bis die Wiederherstellung geregelt ist. */
    public function test_production_refuses_local_part(): void
    {
        config(['eduksx.access_state.local_production' => true]);
        foreach (['prod', 'demo', 'production'] as $environment) {   // jede unbekannte Umgebung zählt als Produktion
            $this->app->detectEnvironment(fn (): string => $environment);
            $this->assertFalse(AccessState::local(), $environment);
        }
        $this->assertTrue(AccessState::ident());
        $this->assertTrue(AccessState::besideRefused());
        $this->artisan('eduksx:zugriffsstand', ['--status' => true])->expectsOutputToContain('noch nicht möglich')->assertSuccessful();
    }

    /** #442 (b), MX2 bis MX4: In einer Sitzung über Ident gelten nur Rollen aus dem Token, auch wenn es fehlt. */
    public function test_ident_session_uses_only_token(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $local = LocalClaim::forAccount(self::ORG, self::PERSON);
        $this->assertTrue(self::reads(self::ORG, $local)->allowed);

        $request = $this->signedIn(self::PERSON, 'ident');
        $this->assertSame('ident', AccessSession::source($request));
        $this->assertNull(AccessSession::roleClaim($request, self::ORG, self::PERSON));   // Token fehlt: kein Rückfall
        $this->assertSame(AccessDecision::SOURCE, self::reads(self::ORG, $local)->reason);
        $this->assertSame(AccessSession::RENEW, AccessSession::hint($request));
        config(['eduksx.federation.ident_provider' => null, 'eduksx.federation.providers.ident.kind' => 'ident']);
        $this->assertSame('ident', AccessSession::source($request));   // an der Art des Anbieters erkannt
        // ein Anbieter, der nicht mehr eingerichtet ist: nie lokale Rollen
        $this->assertNull(AccessSession::roleClaim($this->signedIn(self::PERSON, 'frueher'), self::ORG, self::PERSON));
    }

    /** MX2: In einer lokalen Sitzung gilt kein Claim aus Ident. */
    public function test_local_session_refuses_ident_claim(): void
    {
        $claim = self::identPlatformClaim('moderation');
        $this->signedIn(self::PERSON, 'ident');
        $this->assertTrue(AccessCheck::decidePlatform($claim, 'proposals.moderate')->allowed);
        $this->signedIn(self::PERSON);
        $this->assertSame(AccessDecision::SOURCE, AccessCheck::decidePlatform($claim, 'proposals.moderate')->reason);
    }

    /** MX7: In `mixed` nie lokale Rollen in einer Sitzung über Google, auch nicht in der Rechteverwaltung. */
    public function test_other_provider_has_basic_rights_in_mixed(): void
    {
        self::mode('mixed');
        self::insert(self::ORG, self::ADMIN, 'org_admin');
        $this->signedIn(self::ADMIN);
        Assignments::request(self::teacher(self::PERSON), self::ADMIN);

        $request = $this->signedIn(self::ADMIN, 'google');
        $this->assertNull(AccessSession::roleClaim($request, self::ORG, self::ADMIN));
        $this->assertSame(AccessSession::PROVIDER, AccessSession::hint($request));
        self::refused(fn () => Assignments::request(self::teacher(self::ADMIN2), self::ADMIN));
    }

    private static function teacher(string $subject, string $organization = self::ORG): Assignment
    {
        return new Assignment('person', $subject, $organization, 'pedagogy.teacher', [], ['organization' => $organization], new DateTimeImmutable('2026-08-17T00:00:00Z'));
    }

    /** #442 (c), MX13: Ein veralteter Stand von Ident sperrt nur Rechte aus Ident. */
    public function test_stale_ident_state_blocks_only_ident(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        self::platformRole(self::PERSON, 'moderation');
        $claim = self::identPlatformClaim('moderation');
        DB::table('access_states')->where('source', 'ident')->update(['synced_at' => '2026-12-23 07:00:00']);

        $this->signedIn(self::PERSON, 'ident');
        $this->assertFalse(AccessCheck::decidePlatform($claim, 'proposals.moderate')->allowed);
        $request = $this->signedIn(self::PERSON);
        $this->assertTrue(self::reads(self::ORG, LocalClaim::forAccount(self::ORG, self::PERSON))->allowed);
        $local = AccessSession::platformClaim($request, self::PERSON, CarbonImmutable::now()->getTimestamp());
        $this->assertTrue(AccessCheck::decidePlatform($local, 'proposals.moderate')->allowed);
    }

    /** MX5, MX6: Verknüpfen lässt ruhen; Lösen und Ausschalten von Ident wecken nichts. */
    public function test_link_rests_assignments_for_good(): void
    {
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        self::platformRole(self::PERSON, 'moderation');
        IdentityLinks::link(self::identity(), self::PERSON);

        $this->assertSame('dormant', self::shownStatus(self::ORG, self::PERSON));
        $this->assertSame(['reason' => 'linked', 'since' => '2026-12-23T08:00:00Z'], Assignments::overview(self::ORG, self::PERSON)[0]['dormant'] ?? null);
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        $this->assertSame([], PlatformAssignments::effective(self::PERSON));
        $this->assertSame(AccessSession::LINKED, AccessSession::hint($this->signedIn(self::PERSON)));
        $this->assertCount(2, DormantAssignments::of(self::PERSON));
        $this->assertSame(1, self::logged('access.assignment.dormant'));
        $this->assertSame(1, self::logged('access.platform.dormant'));
        $this->assertStringNotContainsString('sub-1', (string) json_encode(DB::table(SecurityLog::table())->get()));

        IdentityLinks::unlink(self::identity());
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        config(['eduksx.access_state.ident_url' => null]);
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        $this->assertSame([], PlatformAssignments::effective(self::PERSON));
        $this->assertNotNull(DB::table('access_assignments')->where('id', $id)->value('dormant_at'));
    }

    /** MX6: Das Ruhen hängt nicht am Schalter für den lokalen Teil. */
    public function test_link_rests_with_switch_off(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        config(['eduksx.access_state.local_with_ident' => false]);
        IdentityLinks::link(self::identity(), self::PERSON);
        config(['eduksx.access_state.ident_url' => null]);
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
    }

    /** MX6: Früher verknüpfte Konten holt der tägliche Lauf nach; schon vorher wirkt nichts. */
    public function test_daily_run_catches_up_and_ends_after_twelve_months(): void
    {
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        DB::table('identity_links')->insert(['id' => (string) Str::uuid7(), 'issuer' => self::ISSUER, 'subject' => 'sub-1', 'account_id' => self::PERSON, 'linked_at' => now()]);
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        $this->artisan('eduksx:zuweisungen-pruefen')->assertSuccessful();
        $this->assertSame('dormant', self::shownStatus(self::ORG, self::PERSON));

        CarbonImmutable::setTestNow('2027-12-24T08:00:00Z');
        $this->assertSame(1, DormantAssignments::run()['ended']);
        $this->assertSame('revoked', DB::table('access_assignments')->value('state'));
        $this->assertSame(1, self::logged('access.assignment.dormancy_ended'));
    }

    /** MX6: Zurück nur als neue Vergabe durch eine andere Person, nicht solange das Konto verknüpft ist. */
    public function test_reinstate_is_a_new_grant(): void
    {
        self::insert(self::ORG, self::ADMIN, 'org_admin');
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $own = self::insert(self::ORG, self::ADMIN2, 'org_admin');
        IdentityLinks::link(self::identity(), self::PERSON);
        IdentityLinks::link(self::identity('sub-2'), self::ADMIN2);
        self::refused(fn () => Assignments::reinstate($id, self::ADMIN));
        self::refused(fn () => Assignments::suspend($id, self::ADMIN));

        IdentityLinks::unlink(self::identity());
        IdentityLinks::unlink(self::identity('sub-2'));
        self::refused(fn () => Assignments::reinstate($own, self::ADMIN2));
        $new = Assignments::reinstate($id, self::ADMIN);
        $this->assertNotSame($id, $new);
        $this->assertSame([$new], array_keys(Assignments::effective(self::ORG, self::PERSON)));
        $this->assertSame('revoked', Assignments::state($id));
        $this->assertSame(1, self::logged('access.assignment.reinstated'));
    }

    /** MX13: Sperren vereinigen sich über die Verknüpfung; das Lösen hebt keine auf, erst Ident selbst. */
    public function test_locks_apply_from_both_sources(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $now = now('UTC')->startOfSecond();
        DB::table('access_state_entries')->insert(['id' => (string) Str::uuid7(), 'source' => 'ident', 'organization_id' => self::ORG, 'kind' => 'account', 'entry_id' => 'sub-1',
            'effect' => 'locked', 'security_version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));

        IdentityLinks::unlink(self::identity());
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));

        // eine eigene Sperre daneben: Wird sie aufgehoben, gilt die Kopie weiter
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'locked', self::PERSON);
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'unlocked', self::PERSON);
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));

        // hebt Ident die Sperre auf, fällt auch die Kopie weg; eine hier gesetzte bleibt
        $this->assertSame(AccessState::GAP, AccessState::applyEvent(['organization_id' => self::ORG, 'module' => 'glossary', 'security_version' => 8,
            'changes' => [['kind' => 'account', 'effect' => 'unlocked', 'id' => 'sub-1']]]));
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        $this->assertSame([1, 1], [self::logged('access.account.lock_kept'), self::logged('access.account.lock_released')]);
        AccessState::record(self::ORG, AccessState::ACCOUNT, 'locked', self::PERSON);
        self::fullState(10);
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));

        // letzter Weg auf dem Server, auch mit ausgeschaltetem lokalem Teil
        config(['eduksx.access_state.local_with_ident' => false]);
        $this->artisan('eduksx:sperre-aufheben', ['organisation' => self::ORG, 'konto' => self::PERSON])->assertFailed();
        $this->artisan('eduksx:sperre-aufheben', ['organisation' => self::ORG, 'konto' => self::PERSON, '--auftrag' => 'GR-2026-17'])->assertSuccessful();
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        $this->artisan('eduksx:sperre-aufheben', ['organisation' => self::ORG, 'konto' => self::PERSON, '--auftrag' => 'GR-2026-17'])->assertFailed();
    }

    /** MX13: Verschwindet die Sperre aus dem Stand von Ident, ohne aufgehoben zu sein, bleibt das gelöste Konto gesperrt; das Modul hebt sie auf. */
    public function test_vanished_ident_lock_stays_until_lifted_here(): void
    {
        foreach (['sub-1', 'sub-2'] as $subject) {
            IdentityLinks::link(self::identity($subject), self::PERSON);
        }
        AccessState::applyEvent(['organization_id' => self::ORG, 'module' => 'glossary', 'security_version' => 1,
            'changes' => [['kind' => 'account', 'effect' => 'locked', 'id' => 'sub-1'], ['kind' => 'account', 'effect' => 'locked', 'id' => 'sub-2']]]);
        IdentTransitions::release(self::ORG);   // die Organisation gehört ab jetzt nicht mehr zu Ident
        self::insert(self::ORG, self::ADMIN, 'org_admin');
        config(['eduksx.access_state.ident_url' => null]);   // Lösen behält Sperren auch nach dem Ausschalten
        foreach (['sub-1', 'sub-2'] as $subject) {
            IdentityLinks::unlink(self::identity($subject));
        }
        config(['eduksx.access_state.ident_url' => self::ISSUER]);
        AccessState::applyEvent(['organization_id' => self::ORG, 'module' => 'glossary', 'security_version' => 2, 'changes' => [['kind' => 'account', 'effect' => 'unlocked', 'id' => 'sub-1']]]);
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON), 'die Sperre der zweiten Kennung gilt weiter');
        try {
            AccessLocks::resumeAccount(self::ORG, self::PERSON, self::ADMIN);
            $this->fail('Erwartet: abgewiesen, Ident führt die Sperre.');
        } catch (AccessLockRefused $e) {
            $this->assertStringContainsString('MX13', $e->problems[0]);
        }
        AccessState::forgetAccount('sub-2');
        $this->assertSame(0, DB::table('access_state_entries')->where('kept_from', 'sub-2')->count());
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        AccessLocks::resumeAccount(self::ORG, self::PERSON, self::ADMIN);
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
    }

    /** MX9: Löscht Ident eine Organisation, deren Beginn nicht festgehalten war, wirken lokale Rollen nicht wieder. */
    public function test_deleted_ident_organisation_wakes_nothing(): void
    {
        self::insert(self::LED, self::ADMIN, 'org_admin');
        AccessState::forgetOrganization(self::LED);
        $this->assertSame([], Assignments::effective(self::LED, self::ADMIN));
        $this->assertSame('dormant', self::shownStatus(self::LED, self::ADMIN));
    }

    private static function fullState(int $version): void
    {
        self::assertTrue(AccessState::applyState(['organization_id' => self::ORG, 'module' => 'glossary', 'security_version' => $version, 'configuration_version' => '1',
            'generated_at' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'complete' => true, 'entries' => []]));
    }

    /** MX13: Eine Sperre aus Ident gilt nach dem Ausschalten von Ident weiter, ebenso unter abweichender Organisations-ID. */
    public function test_ident_locks_outlive_connection_and_follow_mapping(): void
    {
        IdentityLinks::link(self::identity(), self::PERSON);
        $now = now('UTC')->startOfSecond();
        $entry = ['source' => 'ident', 'organization_id' => self::LED, 'kind' => 'account', 'entry_id' => 'sub-1', 'effect' => 'locked', 'security_version' => 1, 'created_at' => $now, 'updated_at' => $now];
        DB::table('access_state_entries')->insert(['id' => (string) Str::uuid7(), ...$entry]);
        $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        IdentTransitions::lead(self::ORG, self::LED);
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        config(['eduksx.access_state.ident_url' => null]);
        $this->assertTrue(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
    }

    /** MX6: Auch ohne Ident kommt nichts zurück, solange das Konto verknüpft ist, und die Frist läuft weiter. */
    public function test_dormancy_survives_disconnecting(): void
    {
        self::insert(self::ORG, self::ADMIN, 'org_admin');
        $id = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        $platform = self::platformRole(self::PERSON, 'moderation');
        IdentityLinks::link(self::identity(), self::PERSON);
        config(['eduksx.access_state.ident_url' => null]);
        self::refused(fn () => Assignments::reinstate($id, self::ADMIN));
        CarbonImmutable::setTestNow('2027-12-24T08:00:00Z');
        $this->artisan('eduksx:zuweisungen-pruefen')->assertSuccessful();
        $this->assertSame('revoked', Assignments::state($id));
        $this->assertSame('revoked', DB::table('access_platform_assignments')->where('id', $platform)->value('state'));
    }

    /** MX3, MX7: Kein Baustein der Rechteverwaltung nutzt lokale Rollen in einer Sitzung über Google. */
    public function test_administration_ignores_local_roles_in_other_sessions(): void
    {
        self::mode('mixed');
        self::insert(self::ORG, self::ADMIN, 'org_admin');
        $this->signedIn(self::ADMIN);
        $this->assertTrue(AccessAdmin::allows(self::ORG, self::ADMIN, AccessAdministration::ASSIGNMENTS_CREATE));
        $this->signedIn(self::ADMIN, 'google');
        $this->assertFalse(AccessAdmin::allows(self::ORG, self::ADMIN, AccessAdministration::ASSIGNMENTS_CREATE));
        try {
            AccessLocks::suspendAccount(self::ORG, self::PERSON, self::ADMIN);
            $this->fail('Erwartet: abgewiesen.');
        } catch (AccessLockRefused) {
            $this->assertFalse(AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON));
        }
        // Wer die handelnde Person prüft, geht über Assignments::own(); effective() ohne diese Prüfung nur an bekannten Stellen
        $direct = [];
        foreach (glob(__DIR__.'/../../../src/Access/*.php') ?: [] as $file) {
            if (preg_match('/(?<![a-zA-Z])Assignments::effective\(\$organizationId/', preg_replace('#^\s*(\*|//).*$#m', '', (string) file_get_contents($file)) ?? '') === 1) {
                $direct[] = basename($file, '.php');
            }
        }
        $this->assertSame(['AccessLocks', 'LocalClaim'], $direct);
        $this->assertSame(1, substr_count((string) file_get_contents(__DIR__.'/../../../src/Access/Assignments.php'), 'self::effective('), 'nur in own()');
    }

    /** MX6, MX9: Eine Delegation wirkt nicht mehr als ihre Quelle, auch vor dem täglichen Lauf. */
    public function test_delegation_ends_with_its_source(): void
    {
        $source = self::insert(self::ORG, self::ADMIN, 'pedagogy.teacher');
        $delegation = self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        DB::table('access_assignments')->where('id', $delegation)->update(['delegated_from' => $source, 'valid_until' => '2027-01-31 00:00:00']);
        $this->assertCount(1, Assignments::effective(self::ORG, self::PERSON));
        DB::table('identity_links')->insert(['id' => (string) Str::uuid7(), 'issuer' => self::ISSUER, 'subject' => 'sub-1', 'account_id' => self::ADMIN, 'linked_at' => now()]);
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
    }

    /** MX9: Kennt der Core die Organisation schon aus Ident, aber ohne Beginn, wirkt lokal nichts, bis es geklärt ist. */
    public function test_known_organisation_without_start_is_denied(): void
    {
        self::insert(self::LED, self::PERSON, 'pedagogy.teacher');
        $this->assertSame([], Assignments::effective(self::LED, self::PERSON));
        IdentTransitions::connect();
        $this->assertSame('2026-12-23', IdentTransitions::ledSince(self::LED)?->format('Y-m-d'));
        $this->assertCount(1, Assignments::effective(self::LED, self::PERSON));   // Übergang läuft ab jetzt

        // Ident kennt die Organisation nicht: klarstellen, sie bleibt lokal
        self::synced(self::ORG);
        self::insert(self::ORG, self::PERSON, 'pedagogy.teacher');
        DB::table('access_states')->where('organization_id', self::ORG)->update(['synced_at' => '2026-12-20 07:00:00']);
        $this->assertSame([], Assignments::effective(self::ORG, self::PERSON));
        IdentTransitions::release(self::ORG);
        $this->assertCount(1, Assignments::effective(self::ORG, self::PERSON));
        $this->assertSame(1, self::logged('access.organization.released'));
    }

    /** R34, R38: Fehlt die Migration des Sperrstands, scheitert die Prüfung laut, statt Sperren zu übersehen. */
    public function test_missing_migration_fails_loudly(): void
    {
        Schema::table('access_state_entries', fn ($t) => $t->dropUnique('access_state_entries_source_unique'));
        Schema::table('access_state_entries', fn ($t) => $t->renameColumn('source', 'fehlt'));
        $this->expectException(QueryException::class);
        // im Sicherungspunkt, damit PostgreSQL nach dem Fehler weiterarbeiten kann
        DB::transaction(fn () => AccessState::isBlocked(self::ORG, AccessState::ACCOUNT, self::PERSON, AccessState::LOCAL));
    }

    /** MX9: Führt Ident die Organisation, ruhen geschützte Rollen sofort, übrige nach 30 Tagen; neue entstehen nicht. */
    public function test_organisation_led_by_ident(): void
    {
        self::insert(self::LED, self::ADMIN, 'org_admin');
        self::insert(self::LED, self::PERSON, 'pedagogy.teacher');
        // MX19: Konten ohne Weg über Ident zeigen, mit ihrer Anzahl bestätigen und ohne Namen protokollieren
        $this->assertSame([self::ADMIN => ['org_admin'], self::PERSON => ['pedagogy.teacher']], IdentTransitions::withoutIdent(self::LED));
        $this->assertStringContainsString('MX19', self::refused(fn () => IdentTransitions::lead(self::LED))[0]);
        $this->assertNull(IdentTransitions::ledSince(self::LED));
        $this->assertSame(0, self::logged('access.organization.led'));
        $this->assertSame(1, IdentTransitions::lead(self::LED, null, 2));
        $entry = DB::table(SecurityLog::table())->where('action', 'access.organization.led')->sole();
        $this->assertSame(2, json_decode((string) $entry->details, true)['accounts_without_ident']);
        $this->assertStringNotContainsString(self::PERSON, (string) $entry->details);

        $this->assertSame([], Assignments::effective(self::LED, self::ADMIN));
        $this->assertCount(1, Assignments::effective(self::LED, self::PERSON));
        $this->assertStringContainsString('MX9', self::refused(fn () => Assignments::installFirstAdmin(self::LED, self::ADMIN2))[0]);

        DB::table('access_states')->where('source', 'ident')->update(['synced_at' => '2026-12-23 07:00:00']);
        $this->assertSame([], Assignments::effective(self::LED, self::PERSON));   // Übergang nur bei aktuellem Stand
        CarbonImmutable::setTestNow('2027-01-22T08:00:00Z');
        self::synced(self::LED);
        $this->assertSame([], Assignments::effective(self::LED, self::PERSON));
        // aufheben und neu zuordnen startet die Frist nicht neu
        IdentTransitions::release(self::LED);
        $this->assertSame(1, self::logged('access.organization.released'));
        IdentTransitions::lead(self::LED);
        $this->assertSame('2026-12-23', IdentTransitions::ledSince(self::LED)?->format('Y-m-d'));
        $this->assertSame('dormant', self::shownStatus(self::LED, self::PERSON));
    }

    /** SG8: Eine selbst gegründete Organisation bleibt lokal, bis jemand sie zuordnet. */
    public function test_self_founded_organisation_stays_local(): void
    {
        self::mode('mixed');
        Assignments::installFirstAdmin(self::ORG, self::ADMIN);
        CarbonImmutable::setTestNow('2027-03-01T08:00:00Z');
        DormantAssignments::run();
        $this->assertCount(1, Assignments::effective(self::ORG, self::ADMIN));
        $this->assertNull(IdentTransitions::ledSince(self::ORG));
    }

    /** MX7, MX8: In `mixed` nur Externe und nur fachliche Plattformrollen; ein Wechsel zurück weckt nichts. */
    public function test_mixed_mode_limits_local_roles(): void
    {
        self::platformRole(self::PERSON, 'moderation');
        self::platformRole(self::PERSON, 'user_admin');
        self::insert(self::ORG, self::STAFF, 'pedagogy.teacher');
        DormantAssignments::run();   // Beginn des Anschlusses
        $this->assertCount(2, PlatformAssignments::effective(self::PERSON));

        self::mode('mixed');
        $this->assertSame(['moderation'], array_column(PlatformAssignments::effective(self::PERSON), 'role'));
        $this->assertSame([], Assignments::effective(self::ORG, self::STAFF));
        DormantAssignments::run();
        CarbonImmutable::setTestNow('2026-12-23T08:05:00Z');
        self::mode('local');
        $this->assertSame(['moderation'], array_column(PlatformAssignments::effective(self::PERSON), 'role'));
        $this->assertSame([], Assignments::effective(self::ORG, self::STAFF));
    }

    /** MX7: Im Modus `local` gelten Betriebsrollen höchstens 30 Tage nach dem Anschluss, ohne Beginn nie. */
    public function test_operator_role_ends_after_transition(): void
    {
        self::platformRole(self::PERSON, 'platform_admin');
        $this->assertSame([], PlatformAssignments::effective(self::PERSON));
        IdentTransitions::connect();
        $this->assertCount(1, PlatformAssignments::effective(self::PERSON));
        CarbonImmutable::setTestNow('2027-01-22T08:00:00Z');
        $this->assertSame([], PlatformAssignments::effective(self::PERSON));
    }

    /** MX8, MX11: Moderation vergibt nur, wer das Recht aus der Sitzung über Ident hat; andere Rollen gar nicht. */
    public function test_grant_only_from_ident_session(): void
    {
        self::mode('mixed');
        self::platformRole(self::ADMIN2, 'user_admin');
        $until = CarbonImmutable::now('UTC')->addMonths(6);
        $this->signedIn(self::ADMIN2);
        self::refused(fn () => PlatformAssignments::grant(self::PERSON, 'moderation', $until, self::ADMIN2, true));

        IdentityLinks::link(self::identity(), self::ADMIN);
        $request = $this->signedIn(self::ADMIN, 'ident');
        self::refused(fn () => PlatformAssignments::grant(self::PERSON, 'moderation', $until, self::ADMIN, true));   // ohne Token
        $request->attributes->set(AccessGates::PLATFORM_CLAIM, self::identPlatformClaim('user_admin'));
        $id = PlatformAssignments::grant(self::PERSON, 'moderation', $until, self::ADMIN, true);
        $this->assertSame('active', PlatformAssignments::state($id));
        self::refused(fn () => PlatformAssignments::grant(self::STAFF, 'moderation', $until, self::ADMIN, true));   // meldet sich nur über Ident an
        $this->assertStringContainsString('"source":"ident"', (string) DB::table(SecurityLog::table())->where('action', 'access.platform.granted')->where('details', 'like', '%assignment_id%')->value('details'));

        $request->attributes->set(AccessGates::PLATFORM_CLAIM, self::identPlatformClaim('platform_admin'));
        self::refused(fn () => PlatformAssignments::request('person', self::PERSON, 'user_admin', $until, self::ADMIN, true));
    }

    /** MX10: Ein Notfallkonto wirkt mit seiner Rolle, entscheidet nichts und lässt sich nie verknüpfen. */
    public function test_emergency_account(): void
    {
        self::mode('federated');
        self::refused(fn () => PlatformAssignments::installOperator(self::EMERGENCY, 'GS-2026-17'));   // nur mit dem eigenen Befehl
        self::platformRole(self::EMERGENCY, 'platform_admin');   // aus der Zeit davor: wirkt neben Ident nicht mehr
        $this->assertSame([], PlatformAssignments::effective(self::EMERGENCY));
        $command = 'eduksx:notfallkonto-rolle';
        $this->artisan($command, ['konto' => self::EMERGENCY])->assertFailed();   // ohne Auftrag
        $this->artisan($command, ['konto' => self::PERSON, '--auftrag' => 'GS-2026-17'])->assertFailed();   // kein Notfallkonto
        $this->artisan($command, ['konto' => self::EMERGENCY, '--auftrag' => 'GS-2026-17'])->assertSuccessful();
        $this->artisan($command, ['konto' => self::EMERGENCY, '--auftrag' => 'GS-2026-17'])->assertFailed();   // schon gesetzt
        $this->assertSame(1, self::logged('access.platform.emergency_set'));
        $this->signedIn(self::EMERGENCY);
        $this->assertCount(1, PlatformAssignments::effective(self::EMERGENCY));
        $this->assertFalse(PlatformAssignments::isOperator(self::EMERGENCY));
        self::refused(fn () => Assignments::installFirstAdmin(self::ORG, self::EMERGENCY));
        DormantAssignments::run();
        $this->assertSame(['signin_repair'], array_column(PlatformAssignments::effective(self::EMERGENCY), 'role'));
        $this->assertSame('platform', DB::table('access_platform_assignments')->where('tier', 'standard')->value('dormant_reason'));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addYears(3));   // fest: weder Ablauf noch versäumte Überprüfung
        self::synced(AccessState::PLATFORM);
        PlatformAssignments::lockOverdue();
        $this->assertCount(1, PlatformAssignments::effective(self::EMERGENCY));
        try {
            IdentityLinks::link(self::identity(), self::EMERGENCY);
            $this->fail('Ein Notfallkonto wird nie verknüpft.');
        } catch (FederationFailed) {
        }
        $this->artisan($command, ['konto' => self::EMERGENCY, '--auftrag' => 'GS-2026-18', '--entfernen' => true])->assertSuccessful();
        $this->assertSame([], PlatformAssignments::effective(self::EMERGENCY));
        $this->assertSame(1, self::logged('access.platform.emergency_removed'));
    }

    /** MX10: Die Seite ändert die feste Rolle nicht, und sie wirkt nur, solange das Konto ein Notfallkonto ist. */
    public function test_emergency_role_is_fixed_and_narrow(): void
    {
        $id = EmergencyRole::set(self::EMERGENCY, 'GS-2026-17');
        $request = $this->signedIn(self::ADMIN, 'ident');
        $request->attributes->set(AccessGates::PLATFORM_CLAIM, self::identPlatformClaim('platform_admin'));
        self::refused(fn () => PlatformAssignments::revoke($id, self::ADMIN, true));
        self::refused(fn () => PlatformAssignments::review($id, self::ADMIN, true));

        DB::table('access_platform_assignments')->where('id', $id)->update(['subject' => self::PERSON]);
        $this->assertSame([], PlatformAssignments::effective(self::PERSON));
        config(['eduksx.access_state.ident_url' => null]);   // auch ohne Ident
        $this->assertSame([], PlatformAssignments::effective(self::PERSON));

        foreach (['platform_admin', 'moderation', 'user_admin', 'gibt_es_nicht'] as $role) {
            config(['eduksx.access_platform.emergency_role' => $role]);
            $this->assertNotSame([], EmergencyRole::problems(), $role);
            $this->assertNull(EmergencyRole::role());
        }
    }

    /** MX8: Externe mit fachlicher Rolle melden sich in `mixed` lokal an, mit zweitem Faktor und kurzer Leerlaufzeit. */
    public function test_privileged_external_may_sign_in_locally(): void
    {
        self::mode('mixed');
        $user = new GenericUser(['id' => self::PERSON, 'external' => true, 'privileged' => true]);
        self::platformRole(self::PERSON, 'moderation');
        $this->assertTrue(AuthMode::allowsLocal($user));
        $this->assertTrue(AuthMode::requiresSecondFactor($user));
        $this->assertFalse(AuthMode::requiresSecondFactor(new GenericUser(['id' => self::ADMIN, 'external' => true, 'privileged' => false])));
        self::insert(self::ORG, self::ADMIN, 'org_admin');   // das Modul meldet nichts, der Core kennt die Rolle
        $this->assertTrue(AuthMode::requiresSecondFactor(new GenericUser(['id' => self::ADMIN, 'external' => true, 'privileged' => false])));
        $this->assertTrue(LocalStanding::externalWithRole(self::PERSON));

        $request = $this->signedIn(self::PERSON);
        $request->session()->put([SessionTimeout::STARTED => now()->getTimestamp(), SessionTimeout::SEEN => now()->subMinutes(31)->getTimestamp()]);
        $this->assertSame(302, (new SessionTimeout)->handle($request, fn () => response('ok'))->getStatusCode());

        $id = self::platformRole(self::PERSON, 'user_admin');
        $this->assertFalse(AuthMode::allowsLocal($user));
        DB::table('access_platform_assignments')->where('id', $id)->delete();
        BesideAccounts::$other = true;
        $this->assertFalse(AuthMode::allowsLocal($user));
        BesideAccounts::$other = false;
        IdentityLinks::link(self::identity(), self::PERSON);
        $this->assertFalse(AuthMode::allowsLocal($user));
    }

    /** MX16: Zugriffe nennen die Quelle; die lokale Anmeldung eines verknüpften Kontos steht im Protokoll. */
    public function test_log_names_the_source(): void
    {
        self::platformRole(self::PERSON, 'moderation');
        $request = $this->signedIn(self::PERSON);
        $claim = AccessSession::platformClaim($request, self::PERSON, CarbonImmutable::now()->getTimestamp());
        AccessCheck::decidePlatform($claim, 'proposals.moderate');
        $this->assertSame('local', $this->entries[array_key_last($this->entries)]['source'] ?? null);

        IdentityLinks::link(self::identity(), self::PERSON);
        AuthMode::localLoginSucceeded(new GenericUser(['id' => self::PERSON]));
        $this->assertSame(1, self::logged('auth.local_login_linked'));
    }
}

/** Konten mit der Zusage des Moduls nach MX8. */
final class BesideAccounts implements AccountResolver, ExternalPrivileges, ModeAccounts
{
    public static bool $other = false;

    /** @param  list<array<string, mixed>>  $accounts */
    public function __construct(private array $accounts) {}

    public function find(string $accountId): ?Authenticatable
    {
        foreach ($this->accounts as $account) {
            if ($account['id'] === $accountId) {
                return new GenericUser($account);
            }
        }

        return null;
    }

    public function hasOtherPrivileges(Authenticatable $account): bool
    {
        return self::$other;
    }

    public function findByLogin(string $login): ?Authenticatable
    {
        return null;
    }

    public function isLocked(Authenticatable $account): bool
    {
        return false;
    }

    public function isPrivileged(Authenticatable $account): bool
    {
        return (bool) ($account->privileged ?? false);
    }

    public function verifyPassword(Authenticatable $account, string $password): bool
    {
        return false;
    }

    public function verifySecondFactor(Authenticatable $account, string $code): bool
    {
        return false;
    }

    public function provision(Identity $identity): ?Authenticatable
    {
        return null;
    }

    public function login(Request $request, Authenticatable $account, Identity $identity): Response
    {
        return redirect('/start');
    }

    public function isEmergency(Authenticatable $account): bool
    {
        return (bool) ($account->emergency ?? false);
    }

    public function isExternal(Authenticatable $account): bool
    {
        return (bool) ($account->external ?? false);
    }

    public function emergencyAccountsReady(): bool
    {
        return true;
    }

    public function revokeLocalSessions(Authenticatable $except): void {}

    public function deactivate(string $accountId): void {}

    public function activeAccountIds(): iterable
    {
        return array_column($this->accounts, 'id');
    }
}
