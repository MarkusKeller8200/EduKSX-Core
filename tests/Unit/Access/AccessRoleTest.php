<?php

namespace EduKSX\Core\Tests\Unit\Access;

use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\AccessRole;
use EduKSX\Core\Access\RoleMapping;
use PHPUnit\Framework\TestCase;

/** Zugangsrolle ohne Rechte (#470, Architektur RO27: GR1, GR2). */
final class AccessRoleTest extends TestCase
{
    /**
     * @param  array<string, list<string>>  $roles
     * @param  array<string, list<string>>  $functionRoles
     * @return array<string, mixed>
     */
    private static function manifest(array $roles, array $functionRoles): array
    {
        return [
            'schema' => 2, 'mode' => 'organization',
            'abilities' => ['terms.read' => ['inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional', 'actors' => ['person'], 'sensitive' => false,
                'approval' => false, 'step_up' => false, 'expiry_required' => false, 'audit' => false, 'scope_types' => ['organization'], 'label' => 'Begriffe lesen']],
            'roles' => ['reader' => ['terms.read'], ...$roles],
            'function_roles' => $functionRoles,
        ];
    }

    public function test_one_role_without_rights_for_staff(): void
    {
        $manifest = self::manifest(['member' => []], ['pedagogy.teacher' => ['member', 'reader'], 'administration.clerk' => ['member'], 'ict.system_admin' => ['member'], 'org_admin' => ['reader']]);
        $this->assertSame([], AccessManifest::problems($manifest));
        $this->assertSame('member', AccessRole::name($manifest));
        $this->assertNull(AccessRole::name(self::manifest([], ['pedagogy.teacher' => ['reader']])));
        // Module der Plattform führen keine
        $this->assertNull(AccessRole::name([...self::manifest(['member' => []], []), 'mode' => 'platform']));
        // ohne Zuordnung bleibt sie die Zugangsrolle
        $this->assertSame('member', AccessRole::name(self::manifest(['member' => []], [])));
    }

    public function test_at_most_one(): void
    {
        $manifest = self::manifest(['member' => [], 'visitor' => []], ['pedagogy.teacher' => ['member']]);
        $this->assertStringContainsString('Höchstens eine Modulrolle ohne Rechte', implode("\n", AccessManifest::problems($manifest)));
        $this->assertNull(AccessRole::name($manifest));
    }

    public function test_never_outside_staff(): void
    {
        foreach (['pupil.student', 'parent.guardian', 'board.member', 'external.therapist', 'org_admin'] as $role) {
            $problems = implode("\n", AccessManifest::problems(self::manifest(['member' => []], [$role => ['member']])));
            $this->assertStringContainsString("function_roles «{$role}»: Die Zugangsrolle ist nur für Mitarbeitende", $problems, $role);
        }
    }

    public function test_role_only_for_governance_is_no_access_role(): void
    {
        $manifest = self::manifest(['member' => [], 'audit_hold' => []], ['pedagogy.teacher' => ['member'], 'governance.security_officer' => ['audit_hold']]);
        $this->assertSame([], AccessManifest::problems($manifest));
        $this->assertSame('member', AccessRole::name($manifest));
        // hängt sie auch an anderen Funktionen, zählt sie als Zugangsrolle
        $manifest['function_roles']['pedagogy.teacher'][] = 'audit_hold';
        $this->assertCount(2, AccessManifest::problems($manifest));
    }

    public function test_school_mapping_follows_the_same_rules(): void
    {
        $manifest = self::manifest(['member' => [], 'audit_hold' => []], ['pedagogy.teacher' => ['member'], 'governance.security_officer' => ['audit_hold']]);
        $this->assertSame([], RoleMapping::problems($manifest, ['care.carer' => ['member'], 'governance.data_protection_officer' => ['audit_hold'], 'pedagogy.teacher' => []]));
        $this->assertStringContainsString('(GR2)', implode("\n", RoleMapping::problems($manifest, ['pupil.student' => ['member']])));
        $this->assertStringContainsString('(GR2)', implode("\n", RoleMapping::problems($manifest, ['governance.data_protection_officer' => ['member']])));
        // eigene Rollen der Schule zählen nach ihrer Grundrolle
        $manifest['custom_roles'] = ['org.pedagogy.coach' => 'pedagogy.teacher', 'org.pupil.scout' => 'pupil.student'];
        $this->assertSame([], RoleMapping::problems($manifest, ['org.pedagogy.coach' => ['member']]));
        $this->assertStringContainsString('(GR2)', implode("\n", RoleMapping::problems($manifest, ['org.pupil.scout' => ['member']])));
        $this->assertStringContainsString('(GR1)', implode("\n", RoleMapping::problems($manifest, ['pedagogy.teacher' => ['audit_hold']])));
    }
}
