<?php

namespace EduKSX\Core\Tests\Unit\Access;

use EduKSX\Core\Access\RoleCatalog;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Katalog der Funktionsrollen (docs/KONZEPT-ROLLEN.md «Schlüssel», «Rollenkatalog»; #148). Je Test die geprüfte Regel. */
final class RoleCatalogTest extends TestCase
{
    /** Rollenkatalog: 101 Einträge, 15 Bereiche, 84 zuweisbare Grundrollen, 30 optional. */
    public function test_catalog_has_the_counts_of_the_concept(): void
    {
        $all = RoleCatalog::all();

        $this->assertCount(101, $all);
        $this->assertCount(15, RoleCatalog::areas());
        $this->assertCount(84, RoleCatalog::assignable());
        $this->assertCount(30, array_filter($all, fn (array $entry): bool => $entry['optional']));
        $this->assertSame(['key' => 'person', 'label' => 'Person mit Zugang', 'parent' => null, 'kind' => 'root', 'area' => null, 'assignable' => false, 'optional' => false, 'basis_required' => false], $all['person']);
    }

    /** R3: Jeder Eintrag hat höchstens eine Elternrolle; jede Kette endet ohne Kreis bei der Wurzel. */
    public function test_every_entry_leads_to_the_root(): void
    {
        foreach (RoleCatalog::all() as $key => $entry) {
            if ($key === 'person') {
                $this->assertSame([], RoleCatalog::ancestors($key));

                continue;
            }
            $chain = RoleCatalog::ancestors($key);
            $this->assertSame($entry['parent'], $chain[0], $key);
            $this->assertSame('person', end($chain), $key);
            $this->assertSame($chain, array_values(array_unique($chain)), $key);
        }
        $this->assertSame(['pedagogy.teacher', 'pedagogy', 'staff', 'person'], RoleCatalog::ancestors('pedagogy.class_teacher'));
        $this->assertSame(['care.carer', 'care', 'staff', 'person'], RoleCatalog::ancestors('care.head'));
    }

    /** S1–S4, S9: Die Grundrollen halten das eigene Schema ein; `org_admin` ist die einzige Rolle ohne Bereich. */
    public function test_base_roles_follow_the_key_schema(): void
    {
        foreach (RoleCatalog::assignable() as $key) {
            $this->assertSame([], RoleCatalog::keyProblems($key), $key);
            if ($key === 'org_admin') {
                $this->assertNull(RoleCatalog::area($key));

                continue;
            }
            [$area, $role] = explode('.', $key);
            $this->assertSame($area, RoleCatalog::area($key), $key);
            $this->assertMatchesRegularExpression(RoleCatalog::SEGMENT_PATTERN, $role, $key);
            $this->assertFalse($role === $area || str_starts_with($role, $area.'_'), "{$key} wiederholt den Bereich (S4)");
        }
    }

    /** E31, S7: Mitglieder von Gremien enden auf `_member`. */
    public function test_committee_members_end_with_member(): void
    {
        foreach (['pedagogy.school_conference_member', 'pupil.class_council_member', 'pupil.school_parliament_member', 'parent.council_member', 'board.member'] as $key) {
            $this->assertTrue(RoleCatalog::isAssignable($key), $key);
        }
        $this->assertFalse(RoleCatalog::has('pupil.class_council'));
    }

    /** S2, R20: Wurzel, Gruppe und Bereiche sind nie zuweisbar; Unbekanntes auch nicht (R34). */
    public function test_nodes_and_unknown_keys_are_not_assignable(): void
    {
        foreach (['person', 'staff', 'pedagogy', 'administration', 'transition'] as $key) {
            $this->assertFalse(RoleCatalog::isAssignable($key), $key);
            $this->assertNotSame([], RoleCatalog::keyProblems($key), $key);
        }
        foreach (['', 'teacher', 'pedagogy.unknown', 'pedagogy.teacher.extra', 'Pedagogy.teacher'] as $key) {
            $this->assertFalse(RoleCatalog::isAssignable($key), $key);
            $this->assertNotSame([], RoleCatalog::keyProblems($key), $key);
        }
        $this->expectException(InvalidArgumentException::class);
        RoleCatalog::assertKey('administration');
    }

    /** S10, R20: Eigene Rollen der Schule heissen `org.<bereich>.<rolle>`; ohne `org.` wird abgelehnt. */
    public function test_custom_roles_need_the_org_prefix_and_a_known_area(): void
    {
        $this->assertSame([], RoleCatalog::keyProblems('org.pedagogy.cycle3_head'));
        $this->assertTrue(RoleCatalog::isCustomKey('org.pedagogy.cycle3_head'));
        $this->assertFalse(RoleCatalog::isAssignable('org.pedagogy.cycle3_head'), 'Der Katalog kennt nur Grundrollen.');

        $this->assertStringContainsString('S10', RoleCatalog::keyProblems('pedagogy.cycle3_head')[0]);
        foreach (['org.pedagogy', 'org.unknown.head', 'org.staff.head', 'org.pedagogy.Head', 'org.pedagogy.pedagogy_head', 'org.pedagogy.a.b', 'org..head', 'org.pedagogy.'] as $key) {
            $this->assertNotSame([], RoleCatalog::keyProblems($key), $key);
        }
        RoleCatalog::assertKey('org.care.night_carer');
    }

    /** E49: Bereiche `provider`, `external`, `partner` und `transition` verlangen die Grundlage, auch für eigene Rollen. */
    public function test_basis_is_required_in_four_areas(): void
    {
        foreach (RoleCatalog::all() as $key => $entry) {
            $this->assertSame(in_array($entry['area'], ['provider', 'external', 'partner', 'transition'], true), $entry['basis_required'], $key);
        }
        $this->assertTrue(RoleCatalog::basisRequired('transition.teacher'));
        $this->assertTrue(RoleCatalog::basisRequired('org.provider.cleaning_company'));
        $this->assertFalse(RoleCatalog::basisRequired('pedagogy.teacher'));
        $this->assertFalse(RoleCatalog::basisRequired('org.pedagogy.cycle3_head'));
    }

    /** Leitungen erben nicht von den Personen, die sie führen – ausser wo der Katalog es festlegt (`care.head`). */
    public function test_heads_inherit_only_as_the_catalog_says(): void
    {
        $this->assertSame('pedagogy', RoleCatalog::get('pedagogy.principal')['parent']);
        $this->assertSame('pedagogy', RoleCatalog::get('pedagogy.principal_assistant')['parent']);
        $this->assertSame('administration', RoleCatalog::get('administration.head')['parent']);
        $this->assertSame('board.member', RoleCatalog::get('board.president')['parent']);
        $this->assertSame('care.carer', RoleCatalog::get('care.head')['parent']);
        $this->assertSame('person', RoleCatalog::get('org_admin')['parent']);
    }

    /** R11: Die maschinenlesbare Liste in resources/ entspricht dem Katalog im Code. */
    public function test_exported_file_matches_the_catalog(): void
    {
        $file = dirname(__DIR__, 3).'/resources/access/function-roles.json';

        $this->assertSame(RoleCatalog::export(), json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(RoleCatalog::VERSION, RoleCatalog::export()['version']);
    }

    public function test_unknown_key_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RoleCatalog::get('pedagogy.unknown');
    }

    public function test_unknown_key_has_no_ancestors_or_area(): void
    {
        foreach ([fn () => RoleCatalog::ancestors('nope'), fn () => RoleCatalog::area('nope'), fn () => RoleCatalog::basisRequired('nope')] as $call) {
            try {
                $call();
                $this->fail('Unbekannter Schlüssel hätte abgelehnt werden müssen.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
