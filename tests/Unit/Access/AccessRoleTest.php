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
    private static function manifest(array $roles, array $functionRoles, ?string $marked = 'member'): array
    {
        return [
            'schema' => 2, 'mode' => 'organization',
            'abilities' => ['terms.read' => ['inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional', 'actors' => ['person'], 'sensitive' => false,
                'approval' => false, 'step_up' => false, 'expiry_required' => false, 'audit' => false, 'scope_types' => ['organization'], 'label' => 'Begriffe lesen']],
            'roles' => ['reader' => ['terms.read'], ...$roles],
            'function_roles' => $functionRoles,
        ] + ($marked !== null ? ['access_role' => $marked] : []);
    }

    public function test_one_role_without_rights_for_staff(): void
    {
        $manifest = self::manifest(['member' => []], ['pedagogy.teacher' => ['member', 'reader'], 'administration.clerk' => ['member'], 'ict.system_admin' => ['member'], 'org_admin' => ['reader']]);
        $this->assertSame([], AccessManifest::problems($manifest));
        $this->assertSame('member', AccessRole::name($manifest));
        $this->assertNull(AccessRole::name(self::manifest([], ['pedagogy.teacher' => ['reader']], null)));
        // Module der Plattform führen keine
        $this->assertNull(AccessRole::name([...self::manifest(['member' => []], []), 'mode' => 'platform']));
        // auch ohne Zuordnung
        $this->assertSame('member', AccessRole::name(self::manifest(['member' => []], [])));
    }

    /** GR1 (#493): Nur die Kennzeichnung zählt; eine andere leere Rolle ist ein Fehler, keine zweite Zugangsrolle. */
    public function test_only_the_marked_role_counts(): void
    {
        $manifest = self::manifest(['member' => [], 'visitor' => []], ['pedagogy.teacher' => ['member']]);
        $this->assertSame('member', AccessRole::name($manifest));
        $this->assertCount(1, AccessManifest::problems($manifest));
        $this->assertStringContainsString('«visitor»: Ohne Rechte zulässig', AccessManifest::problems($manifest)[0]);

        $unmarked = self::manifest(['member' => []], ['pedagogy.teacher' => ['member']], null);
        $this->assertNull(AccessRole::name($unmarked));
        $this->assertStringContainsString('access_role', implode("\n", AccessManifest::problems($unmarked)));
    }

    public function test_invalid_marking(): void
    {
        foreach (['reader', 'gibtsnicht', '', ['member'], true] as $marked) {
            $manifest = [...self::manifest([], ['pedagogy.teacher' => ['reader']], null), 'access_role' => $marked];
            $this->assertNull(AccessRole::name($manifest));
            $this->assertStringContainsString('access.access_role: genau eine', implode("\n", AccessManifest::problems($manifest)));
        }
        $platform = [...self::manifest(['member' => []], []), 'mode' => 'platform'];
        $this->assertStringContainsString('access.access_role', implode("\n", AccessManifest::problems($platform)));
        // eine Funktion der Governance bekommt sie nie
        $this->assertStringContainsString('(GR2)', implode("\n", AccessManifest::problems(self::manifest(['member' => []], ['governance.security_officer' => ['member']]))));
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
        $this->assertSame([], AccessManifest::problems(self::manifest(['audit_hold' => []], ['governance.security_officer' => ['audit_hold']], null)));
        // an anderen Funktionen ist sie unzulässig
        $manifest['function_roles']['pedagogy.teacher'][] = 'audit_hold';
        $this->assertCount(1, AccessManifest::problems($manifest));
        $this->assertSame('member', AccessRole::name($manifest));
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

    /** GR1, GR5: Eine Rolle ohne Rechte allein für die Governance begründet kein Konto. */
    public function test_which_roles_open_an_account(): void
    {
        $manifest = self::manifest(['member' => [], 'audit_hold' => []], ['pedagogy.teacher' => ['member'], 'governance.security_officer' => ['audit_hold']]);
        $this->assertTrue(AccessRole::opensAccount($manifest, ['member']));
        $this->assertTrue(AccessRole::opensAccount($manifest, ['audit_hold', 'reader']));
        $this->assertFalse(AccessRole::opensAccount($manifest, ['audit_hold']));
        $this->assertTrue(AccessRole::opensAccount(['abilities' => [], 'roles' => ['reader' => []]], ['reader']), 'bisheriges Modell (E32)');
    }
}
