<?php

namespace EduKSX\Core\Tests\Unit\Access;

use EduKSX\Core\Access\CustomRole;
use EduKSX\Core\Access\RoleMapping;
use PHPUnit\Framework\TestCase;

/**
 * Eigene Rollen der Schule (docs/KONZEPT-ROLLEN.md «Anpassung durch die Schule»). Jeder Test nennt die Regel, die
 * er belegt (R35).
 */
final class CustomRoleTest extends TestCase
{
    private const HEAD = 'org.pedagogy.cycle3_head';

    /** R4: Die Elternkette führt über eigene Rollen zu genau einer Grundrolle und von dort zur Wurzel. */
    public function test_chain_ends_at_one_base_role(): void
    {
        $parents = [self::HEAD => 'pedagogy.teacher', 'org.pedagogy.cycle3_deputy' => self::HEAD];

        $this->assertSame([self::HEAD, 'pedagogy.teacher', 'pedagogy', 'staff', 'person'], CustomRole::sources(self::HEAD, $parents));
        $this->assertSame('pedagogy.teacher', CustomRole::base('org.pedagogy.cycle3_deputy', $parents));
        $this->assertSame(['org.pedagogy.cycle3_deputy'], CustomRole::descendants(self::HEAD, $parents));
        $this->assertSame(['pedagogy.teacher', 'pedagogy', 'staff', 'person'], CustomRole::sources('pedagogy.teacher', $parents));
    }

    /** R4: Eine eigene Rolle, die die Organisation nicht führt oder deren Kette nicht bei einer Grundrolle endet, erbt nichts. */
    public function test_unknown_or_broken_chain_inherits_nothing(): void
    {
        $this->assertSame([self::HEAD], CustomRole::sources(self::HEAD, []));
        $this->assertNull(CustomRole::base(self::HEAD, []));
        $loop = ['org.pedagogy.a' => 'org.pedagogy.b', 'org.pedagogy.b' => 'org.pedagogy.a'];
        $this->assertSame(['org.pedagogy.a'], CustomRole::sources('org.pedagogy.a', $loop));
        $this->assertSame(['org.pedagogy.x'], CustomRole::sources('org.pedagogy.x', ['org.pedagogy.x' => 'pedagogy']));   // Bereich ist keine Rolle
    }

    /** R4, R20: Zulässig ist eine eigene Rolle mit Präfix, im Bereich ihrer Grundrolle, mit zuweisbarer Elternrolle. */
    public function test_valid_role_has_no_problems(): void
    {
        $this->assertSame([], CustomRole::problems(self::HEAD, 'pedagogy.teacher', 'Stufenleitung Zyklus 3', []));
        $this->assertSame([], CustomRole::problems('org.pedagogy.cycle3_deputy', self::HEAD, 'Stellvertretung', [self::HEAD => 'pedagogy.teacher']));
    }

    /** R4, R20: Abgewiesen werden falsche Schlüssel, fremde Bereiche, unbekannte Elternrollen, `org_admin` und leere Namen. */
    public function test_invalid_roles_are_refused(): void
    {
        $this->assertNotSame([], CustomRole::problems('pedagogy.cycle3_head', 'pedagogy.teacher', 'Name', []));
        $this->assertNotSame([], CustomRole::problems('org.ict.cycle3_head', 'pedagogy.teacher', 'Name', []));
        $this->assertNotSame([], CustomRole::problems(self::HEAD, 'org.pedagogy.unknown', 'Name', []));
        $this->assertNotSame([], CustomRole::problems(self::HEAD, 'pedagogy', 'Name', []));
        $this->assertNotSame([], CustomRole::problems('org.governance.second_admin', 'org_admin', 'Name', []));
        $this->assertNotSame([], CustomRole::problems(self::HEAD, 'pedagogy.teacher', ' ', []));
        $this->assertNotSame([], CustomRole::problems(self::HEAD, 'pedagogy.teacher', 'anna.muster@example.org', []));
    }

    /** R4: Unter einer Grundrolle gibt es höchstens drei eigene Ebenen. */
    public function test_at_most_three_levels(): void
    {
        $parents = ['org.pedagogy.a' => 'pedagogy.teacher', 'org.pedagogy.b' => 'org.pedagogy.a', 'org.pedagogy.c' => 'org.pedagogy.b'];

        $this->assertSame([], CustomRole::problems('org.pedagogy.c2', 'org.pedagogy.b', 'Dritte Ebene', $parents));
        $this->assertNotSame([], CustomRole::problems('org.pedagogy.d', 'org.pedagogy.c', 'Vierte Ebene', $parents));
    }

    /** R4, R2: Ohne eigene Zuordnung hat die eigene Rolle nur die vererbbaren Rechte ihrer Elternkette; eine Zuordnung gibt dazu. */
    public function test_rights_come_from_the_chain_and_the_mapping(): void
    {
        $ability = fn (bool $inheritable): array => ['inheritable' => $inheritable, 'delegable' => false, 'protection' => 'normal', 'sensitive' => false, 'approval' => false];
        $manifest = [
            'schema' => 2,
            'abilities' => ['pupils.read' => $ability(true), 'pupils.contact' => $ability(false), 'plans.update' => $ability(false)],
            'roles' => ['reader' => ['pupils.read'], 'contact' => ['pupils.contact'], 'planner' => ['plans.update']],
            'function_roles' => ['pedagogy.teacher' => ['reader', 'contact']],
            CustomRole::MANIFEST_KEY => [self::HEAD => 'pedagogy.teacher'],
        ];

        $this->assertSame(['pupils.read'], RoleMapping::abilities($manifest, RoleMapping::effective($manifest, []), self::HEAD));
        $custom = [self::HEAD => ['planner']];
        $this->assertSame([], RoleMapping::problems($manifest, $custom));
        $this->assertSame(['plans.update', 'pupils.read'], RoleMapping::abilities($manifest, RoleMapping::effective($manifest, $custom), self::HEAD));
        $this->assertSame([self::HEAD => ['gained' => ['plans.update'], 'lost' => []]], RoleMapping::impact($manifest, [], $custom)['roles']);
        $this->assertNotSame([], RoleMapping::problems($manifest, ['org.pedagogy.unknown' => ['planner']]));   // führt die Organisation nicht
    }
}
