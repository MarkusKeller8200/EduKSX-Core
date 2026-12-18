<?php

namespace EduKSX\Core\Tests\Unit\Access;

use DateTimeImmutable;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\AccessResolver;
use EduKSX\Core\Access\ClaimEntry;
use EduKSX\Core\Access\PlatformEntry;
use PHPUnit\Framework\TestCase;

/**
 * Prüfung im Plattformkontext (docs/KONZEPT-ROLLEN.md «Plattformkontext», R45, E61, E62; #148). Jeder Test nennt die
 * Regel, die er belegt (R35).
 */
final class PlatformResolverTest extends TestCase
{
    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function ability(array $override = []): array
    {
        return [...[
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'class'],
            'label' => 'Lernende lesen', 'context' => 'organization',
        ], ...$override];
    }

    /**
     * @param  array<string, mixed>  $manage  Abweichungen am Plattformrecht `tenants.manage`
     * @return array<string, mixed>
     */
    private static function manifest(array $manage = []): array
    {
        return [
            'schema' => 2,
            'mode' => 'hybrid',
            'abilities' => [
                'pupils.read' => self::ability(),
                'tenants.manage' => self::ability([
                    'inheritable' => false, 'delegable' => false, 'category' => 'technical', 'expiry_required' => true,
                    'scope_types' => [], 'label' => 'Mandanten verwalten', 'context' => 'platform', ...$manage,
                ]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'operator' => ['tenants.manage']],
            'function_roles' => ['pedagogy.teacher' => ['reader']],
        ];
    }

    private static function entry(string $role = 'operator', string $assignment = 'p-4'): PlatformEntry
    {
        return new PlatformEntry($role, $assignment, new DateTimeImmutable('2027-06-30T22:00:00Z'));
    }

    /**
     * @param  list<PlatformEntry>  $entries
     * @param  array<string, mixed>|null  $manifest
     */
    private static function decide(array $entries, string $ability = 'tenants.manage', ?array $manifest = null, string $actor = 'person', bool $stale = false, bool $stepUp = false): AccessDecision
    {
        return AccessResolver::decidePlatform($manifest ?? self::manifest(), $entries, $ability, $actor, $stale, $stepUp);
    }

    public function test_manifest_is_valid(): void
    {
        $this->assertSame([], AccessManifest::problems(self::manifest()));
        $this->assertSame('platform', AccessManifest::context(self::manifest(), 'tenants.manage'));
        $this->assertSame('organization', AccessManifest::context(self::manifest(), 'pupils.read'));
        $this->assertNull(AccessManifest::context(self::manifest(), 'unknown.ability'));
    }

    /** R45, E61: Eine Plattformrolle aus dem eigenen Claim erlaubt ein Recht der Plattform; der Weg nennt die Zuweisung. */
    public function test_platform_role_allows_platform_ability(): void
    {
        $decision = self::decide([self::entry()]);

        $this->assertTrue($decision->allowed);
        $this->assertSame(AccessDecision::ALLOWED, $decision->reason);
        $this->assertSame(['p-4'], $decision->forLog()['assignments']);
        $this->assertSame([], $decision->paths[0]['scopes']);
    }

    /** R45: Eine Plattformrolle gilt nie für ein Recht einer Organisation, auch wenn die Modulrolle es enthielte. */
    public function test_platform_claim_never_allows_organization_ability(): void
    {
        $decision = self::decide([self::entry('reader')], 'pupils.read');

        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessDecision::ORGANIZATION, $decision->reason);
    }

    /** R45: Eine Zuweisung in der Organisation gilt nie für ein Recht der Plattform. */
    public function test_organization_claim_never_allows_platform_ability(): void
    {
        $entry = new ClaimEntry('operator', ['organization' => self::ORG], false, 'a-17', 'pedagogy.teacher', new DateTimeImmutable('2027-06-30T22:00:00Z'));
        $decision = AccessResolver::decide(self::manifest(), [$entry], new AccessRequest('tenants.manage', self::ORG), 'person', false, true);

        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessDecision::PLATFORM, $decision->reason);
        $this->assertSame([], AccessResolver::scopes(self::manifest(), [$entry], new AccessRequest('tenants.manage', self::ORG), ['class'], 'person', false, true));
    }

    /** R34: Ohne passenden Eintrag, mit unbekanntem Recht oder ungültigem Manifest wird verweigert. */
    public function test_denies_without_path(): void
    {
        $this->assertSame(AccessDecision::NO_PATH, self::decide([])->reason);
        $this->assertSame(AccessDecision::NO_PATH, self::decide([self::entry('reader')])->reason);
        $this->assertSame(AccessDecision::UNKNOWN_ABILITY, self::decide([self::entry()], 'tenants.delete')->reason);
        $this->assertSame(AccessDecision::MANIFEST_INVALID, self::decide([self::entry()], manifest: ['schema' => 2])->reason);
    }

    /** E62: Ein veralteter Sperrstand der Plattform verweigert alle Plattformrechte, auch gewöhnliche. */
    public function test_stale_state_denies_every_platform_ability(): void
    {
        $decision = self::decide([self::entry()], stale: true);

        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessDecision::STALE, $decision->reason);
    }

    /** R16, R8: Akteur, Step-up und Schutzklasse `system` gelten im Plattformkontext wie in der Organisation. */
    public function test_actor_step_up_and_system_apply(): void
    {
        $this->assertSame(AccessDecision::ACTOR, self::decide([self::entry()], actor: 'service')->reason);
        $stepUp = self::manifest(['step_up' => true]);
        $this->assertSame(AccessDecision::STEP_UP, self::decide([self::entry()], manifest: $stepUp)->reason);
        $this->assertTrue(self::decide([self::entry()], manifest: $stepUp, stepUp: true)->allowed);
    }
}
