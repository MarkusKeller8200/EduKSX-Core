<?php

namespace EduKSX\Core\Tests\Unit\Access;

use DateTimeImmutable;
use EduKSX\Core\Access\AccessAdministration;
use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Access\GrantAuthority;
use EduKSX\Core\Access\RoleCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Vergabebefugnis und Vorlage der Rechteverwaltung (docs/KONZEPT-ROLLEN.md «Rechte der Rechteverwaltung»; R26, E26,
 * E27, E36). Jeder Test nennt die Regel, die er belegt (R35).
 */
final class GrantAuthorityTest extends TestCase
{
    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000a002';

    /** @param  array<string, string>  $scopes */
    private static function person(string $role, array $scopes, string $organization = self::ORG): Assignment
    {
        return new Assignment('person', 'konto-1', $organization, $role, [], $scopes, new DateTimeImmutable('2026-08-17T00:00:00Z'));
    }

    private static function service(): Assignment
    {
        return new Assignment('service', 'dienst-export', self::ORG, null, ['reader'], ['organization' => self::ORG],
            new DateTimeImmutable('2026-08-17T00:00:00Z'), new DateTimeImmutable('2027-08-01T00:00:00Z'), 'Auftrag 2026-031');
    }

    /** E27: Die Vorlage nennt nur zuweisbare Rollen des Katalogs und nur bekannte Rechte. */
    public function test_template_uses_known_roles_and_rights(): void
    {
        foreach (AccessAdministration::roles() as $role) {
            $this->assertSame([], RoleCatalog::keyProblems($role), $role);
            $this->assertNotSame([], AccessAdministration::rights($role), $role);
            $this->assertSame([], array_values(array_diff(AccessAdministration::rights($role), AccessAdministration::RIGHTS)), $role);
        }
        $this->assertSame([], AccessAdministration::rights('pedagogy.principal'));
        $this->assertSame([], AccessAdministration::rights('org.governance.eigene_rolle'));
    }

    /** E47: Kontrolle (`access.audit.read`) und Vergabe liegen in der Vorlage nie bei derselben Rolle. */
    public function test_template_separates_control_and_granting(): void
    {
        foreach (AccessAdministration::roles() as $role) {
            $granting = AccessAdministration::grants($role, AccessAdministration::ASSIGNMENTS_CREATE)
                || AccessAdministration::grants($role, AccessAdministration::ROLES_CREATE)
                || AccessAdministration::grants($role, AccessAdministration::ROLES_UPDATE);
            $this->assertFalse($granting && AccessAdministration::grants($role, AccessAdministration::AUDIT_READ), $role);
        }
    }

    /** R26: Ohne wirksame Zuweisung mit dem Recht ist kein Schritt zulässig; eine Fachrolle gibt kein Recht der Verwaltung (R6). */
    public function test_right_is_required(): void
    {
        $target = self::person('pedagogy.class_teacher', ['class' => 'class-3a']);
        $create = AccessAdministration::ASSIGNMENTS_CREATE;

        $this->assertNotSame([], GrantAuthority::problems($create, [], $target, 'registry'));
        $this->assertNotSame([], GrantAuthority::problems($create, [self::person('pedagogy.principal', ['organization' => self::ORG])], $target, 'registry'));
        $this->assertNotSame([], GrantAuthority::problems($create, [self::person('board.president', ['organization' => self::ORG])], $target, 'registry'));
        $this->assertSame([], GrantAuthority::problems($create, [self::person('org_admin', ['organization' => self::ORG])], $target, 'registry'));
        $this->assertSame([], GrantAuthority::problems(AccessAdministration::APPROVALS_APPROVE, [self::person('board.president', ['organization' => self::ORG])], $target, 'registry'));
    }

    /** R36: Eine Delegation gibt nie Rechte der Rechteverwaltung weiter. */
    public function test_delegation_gives_no_right(): void
    {
        $target = self::person('pedagogy.class_teacher', ['class' => 'class-3a']);
        $delegated = new Assignment('person', 'konto-1', self::ORG, 'org_admin', [], ['organization' => self::ORG],
            new DateTimeImmutable('2026-08-17T00:00:00Z'), new DateTimeImmutable('2027-01-01T00:00:00Z'), null, null, 'a-4');

        $this->assertNotSame([], GrantAuthority::problems(AccessAdministration::ASSIGNMENTS_CREATE, [$delegated], $target, 'registry'));
        $this->assertNotSame([], GrantAuthority::problems(AccessAdministration::ASSIGNMENTS_SUSPEND, [$delegated], $target, 'registry'));
    }

    /** R22, R26: Die Befugnis gilt nur in der eigenen Organisation und im eigenen Geltungsbereich. */
    public function test_authority_is_limited_to_organization_and_scope(): void
    {
        $create = AccessAdministration::ASSIGNMENTS_CREATE;
        $north = [self::person('org_admin', ['site' => 'site-nord'])];

        $this->assertNotSame([], GrantAuthority::problems($create, [self::person('org_admin', ['organization' => self::OTHER], self::OTHER)], self::person('pedagogy.teacher', ['site' => 'site-nord']), 'registry'));
        $this->assertSame([], GrantAuthority::problems($create, $north, self::person('pedagogy.teacher', ['site' => 'site-nord']), 'registry'));
        $this->assertSame([], GrantAuthority::problems($create, $north, self::person('pedagogy.class_teacher', ['site' => 'site-nord', 'class' => 'class-3a']), 'registry'));
        $this->assertNotSame([], GrantAuthority::problems($create, $north, self::person('pedagogy.teacher', ['site' => 'site-sued']), 'registry'));
        $this->assertNotSame([], GrantAuthority::problems($create, $north, self::person('pedagogy.class_teacher', ['class' => 'class-3a']), 'registry'));   // Lage der Klasse unbekannt
        $this->assertNotSame([], GrantAuthority::problems($create, $north, self::person('pedagogy.principal', ['organization' => self::ORG]), 'registry'));
    }

    /** E27: ADV und Applikationsverantwortliche handeln nur für ihr Modul. */
    public function test_module_scope_limits_to_own_module(): void
    {
        $approve = AccessAdministration::APPROVALS_APPROVE;
        $target = self::person('pedagogy.teacher', ['site' => 'site-nord']);

        $this->assertSame([], GrantAuthority::problems($approve, [self::person('governance.data_owner', ['module' => 'registry'])], $target, 'registry'));
        $this->assertNotSame([], GrantAuthority::problems($approve, [self::person('governance.data_owner', ['module' => 'glossary'])], $target, 'registry'));
        $this->assertNotSame([], GrantAuthority::problems($approve, [self::person('governance.data_owner', ['module' => 'registry'])], $target, ''));
    }

    /** E36: Ein Servicekonto erfasst nur die Systemadministration, und nur die ADV gibt es frei. */
    public function test_service_accounts_have_their_own_path(): void
    {
        $org = ['organization' => self::ORG];
        $create = AccessAdministration::ASSIGNMENTS_CREATE;
        $approve = AccessAdministration::APPROVALS_APPROVE;

        $this->assertNotSame([], GrantAuthority::problems($create, [self::person('org_admin', $org)], self::service(), 'registry'));
        $this->assertSame([], GrantAuthority::problems($create, [self::person('ict.system_admin', $org)], self::service(), 'registry'));
        $this->assertNotSame([], GrantAuthority::problems($approve, [self::person('org_admin', $org)], self::service(), 'registry'));
        $this->assertNotSame([], GrantAuthority::problems($approve, [self::person('ict.system_admin', $org)], self::service(), 'registry'));
        $this->assertSame([], GrantAuthority::problems($approve, [self::person('governance.data_owner', $org)], self::service(), 'registry'));
        $this->assertSame([], GrantAuthority::problems(AccessAdministration::ASSIGNMENTS_REVOKE, [self::person('org_admin', $org)], self::service(), 'registry'));
        // ein Servicekonto handelt nie selbst als Vergabestelle (E36)
        $this->assertNotSame([], GrantAuthority::problems($create, [self::service()], self::person('pedagogy.teacher', $org), 'registry'));
    }
}
