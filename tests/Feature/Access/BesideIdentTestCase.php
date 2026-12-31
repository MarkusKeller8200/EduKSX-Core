<?php

namespace EduKSX\Core\Tests\Feature\Access;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessCheck;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AssignmentRefused;
use EduKSX\Core\Access\Assignments;
use EduKSX\Core\Access\PlatformClaim;
use EduKSX\Core\Access\PlatformRelease;
use EduKSX\Core\Access\RoleClaim;
use EduKSX\Core\Federation\AccountResolver;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\ExternalPrivileges;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\ManagesIdentityLinks;
use EduKSX\Core\Federation\ModeAccounts;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Service\ReportsModuleAccess;
use EduKSX\Core\Service\ReportsTemporaryLock;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Testing\ReleasedState;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Lokale Zuweisungen neben Ident (E108, #442): Grundlage der Tests, mit erfundenen Konten und Organisationen. */
abstract class BesideIdentTestCase extends TestCase
{
    use RefreshDatabase;

    /** Selbst gegründet, bleibt lokal (SG8). */
    protected const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    /** Führt Ident. */
    protected const LED = '0193a1b2-0000-7000-8000-00000000a002';

    protected const ISSUER = 'https://ident.example.test';

    protected const ADMIN = '0f1e2d3c-0000-4000-8000-000000000001';

    protected const ADMIN2 = '0f1e2d3c-0000-4000-8000-000000000002';

    protected const PERSON = '0f1e2d3c-0000-4000-8000-000000000003';

    protected const EMERGENCY = '0f1e2d3c-0000-4000-8000-000000000004';

    protected const STAFF = '0f1e2d3c-0000-4000-8000-000000000005';

    /** @var list<array<string, mixed>> */
    protected array $entries = [];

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
        BesideAccounts::$reported = [];
        BesideAccounts::$locked = [];
        CarbonImmutable::setTestNow();
        $this->app?->detectEnvironment(fn (): string => 'testing');   // sonst fragt das Zurückrollen der Migrationen nach
        parent::tearDown();
    }

    protected static function synced(string $key): void
    {
        $now = now('UTC')->startOfSecond();
        DB::table('access_states')->updateOrInsert(['organization_id' => $key, 'source' => 'ident'], [
            'id' => (string) Str::uuid7(), 'security_version' => 1, 'configuration_version' => '1', 'synced_at' => $now,
            'released' => json_encode(ReleasedState::of()['roles']), 'released_version' => '1', 'created_at' => $now, 'updated_at' => $now]);
    }

    protected static function mode(string $mode): void
    {
        DB::table(AuthMode::TABLE)->insert(['id' => (string) Str::uuid7(), 'mode' => $mode, 'reason' => 'command', 'provider' => $mode === 'local' ? null : 'ident', 'changed_at' => now('UTC')->startOfSecond()]);
    }

    protected static function identity(string $subject = 'sub-1'): Identity
    {
        return new Identity(provider: 'ident', issuer: self::ISSUER, subject: $subject);
    }

    /** Sitzung in der laufenden Anfrage; `$provider` null = lokal angemeldet. */
    protected function signedIn(?string $account, ?string $provider = null): Request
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

    protected static function insert(string $organization, string $subject, string $role, bool $sensitive = false): string
    {
        $id = (string) Str::uuid7();
        DB::table('access_assignments')->insert(['id' => $id, 'organization_id' => $organization, 'actor' => 'person', 'subject' => $subject, 'function_role' => $role,
            'scopes' => json_encode(['organization' => $organization]), 'valid_from' => '2026-08-01 00:00:00', 'state' => 'active', 'sensitive' => $sensitive,
            'requested_by_id' => 'system', 'created_at' => now(), 'created_by_id' => 'system', 'updated_at' => now(), 'updated_by_id' => 'system']);

        return $id;
    }

    protected static function platformRole(string $subject, string $role): string
    {
        $id = (string) Str::uuid7();
        DB::table('access_platform_assignments')->insert(['id' => $id, 'actor' => 'person', 'subject' => $subject, 'role' => $role, 'valid_from' => '2026-12-01 00:00:00',
            'valid_until' => '2027-11-01 00:00:00', 'state' => 'active', 'tier' => $role === 'moderation' ? 'light' : 'standard', 'requested_by_id' => 'konto-a', 'decided_by_id' => 'konto-b', 'decided_at' => now(),
            'reviewed_at' => '2026-12-01 00:00:00', 'created_at' => now(), 'created_by_id' => 'system', 'updated_at' => now(), 'updated_by_id' => 'system']);

        return $id;
    }

    protected static function identPlatformClaim(string $role, string $subject = 'sub-1', ?string $since = null): PlatformClaim
    {
        return PlatformClaim::read(self::identClaims($role, $subject, $since), 'glossary', 'client-1', CarbonImmutable::now());
    }

    /** @return array<string, mixed> */
    protected static function identClaims(string $role, string $subject = 'sub-1', ?string $since = null): array
    {
        $now = CarbonImmutable::now()->getTimestamp();
        $claims = json_decode((string) file_get_contents(Schemas::directory().'/v2/examples/oidc-claims/valid/plattformrolle.json'), true, flags: JSON_THROW_ON_ERROR);
        $claims = [...$claims, 'iss' => self::ISSUER, 'sub' => $subject, 'aud' => 'client-1', 'iat' => $now, 'exp' => $now + 300, 'amr' => ['mfa'], 'auth_time' => $now];
        $claims['eduksx_platform'] = ['version' => '1', 'actor' => 'person', 'modules' => ['glossary' => [['role' => $role, 'assignment' => 'p-4', ...($since !== null ? ['valid_from' => $since] : []), 'valid_until' => '2027-06-30T22:00:00Z']]]];
        $claims['eduksx_roles']['modules'] = ['glossary' => []];

        return $claims;
    }

    /** Zwei bestätigte Betriebsrollen aus Ident und die Freigabe des Betriebs (KONZEPT-ROLLEN §8p PE2, PE3). */
    protected static function releaseSwitch(string $mode, string ...$accounts): void
    {
        $times = ['created_at' => now('UTC')->startOfSecond(), 'expires_at' => now('UTC')->startOfSecond()->addDays(7)];
        foreach ($accounts as $account) {
            if (! IdentAccounts::isLinked($account)) {
                IdentityLinks::link(self::identity('sub-'.$account), $account);
            }
            DB::table(PlatformRelease::TABLE)->insert(['id' => (string) Str::uuid7(), 'kind' => 'operator', 'account_id' => $account, 'mode' => null, ...$times]);
        }
        DB::table(PlatformRelease::TABLE)->insert(['id' => (string) Str::uuid7(), 'kind' => 'release', 'account_id' => null, 'mode' => $mode, ...$times]);
    }

    protected static function reads(string $organization, RoleClaim $claim): AccessDecision
    {
        return AccessCheck::decide($claim, new AccessRequest('terms.read', $organization, ['organization' => [$organization]]));
    }

    protected static function logged(string $action): int
    {
        return DB::table(SecurityLog::table())->where('action', $action)->count();
    }

    protected static function shownStatus(string $organization, string $subject): string
    {
        return Assignments::overview($organization, $subject)[0]['status'];
    }

    /** @return list<string> */
    protected static function refused(callable $step): array
    {
        try {
            DB::transaction($step);
        } catch (AssignmentRefused $e) {
            return $e->problems;
        }
        self::fail('Erwartet: abgewiesen.');
    }
}

/** Konten mit der Zusage des Moduls nach MX8. */
final class BesideAccounts implements AccountResolver, ExternalPrivileges, ManagesIdentityLinks, ModeAccounts, ReportsModuleAccess, ReportsTemporaryLock
{
    public static bool $other = false;

    /** @var list<string> Konten mit Zugang aus dem Modul, ohne Zuweisung im Core (#545) */
    public static array $reported = [];

    public function hasModuleAccess(Authenticatable $account, ?string $organizationId): bool
    {
        return in_array($account->getAuthIdentifier(), self::$reported, true);
    }

    /** @var array<string, \DateTimeInterface|null> Gesperrte Konten; Beginn, wenn nur vorübergehend (#560) */
    public static array $locked = [];

    public function temporarilyLockedSince(Authenticatable $account): ?\DateTimeInterface
    {
        return self::$locked[$account->getAuthIdentifier()] ?? null;
    }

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

    /** @var (\Closure(string): bool)|null */
    public static ?\Closure $ownLogin = null;

    public function hasOtherLogin(Authenticatable $account, string $provider): bool
    {
        return self::$ownLogin === null || (self::$ownLogin)((string) $account->getAuthIdentifier());
    }

    public function mayManageLinks(Authenticatable $manager, Authenticatable $account): bool
    {
        return true;
    }

    public function endingLink(string $accountId, string $provider): void {}

    public function linkChanged(Authenticatable $account, string $provider, string $change): void {}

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
        return array_key_exists($account->getAuthIdentifier(), self::$locked);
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
