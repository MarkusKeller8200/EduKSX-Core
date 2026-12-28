<?php

namespace EduKSX\Core\Tests\Unit\Access;

use EduKSX\Core\Access\RoleMapping;
use PHPUnit\Framework\TestCase;

/**
 * Anpassbare Zuordnung Funktionsrolle → Modulrollen (docs/KONZEPT-ROLLEN.md «Anpassung durch die Schule», «Zustände
 * der Zuordnung»). Jeder Test nennt die Regel, die er belegt (R35).
 */
final class RoleMappingTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $flags
     * @return array<string, mixed>
     */
    private static function ability(array $flags = []): array
    {
        return [...['inheritable' => false, 'delegable' => false, 'protection' => 'normal', 'sensitive' => false, 'approval' => false], ...$flags];
    }

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        return [
            'schema' => 2,
            'abilities' => [
                'pupils.read' => self::ability(['inheritable' => true]),
                'pupils.contact' => self::ability(),
                'reports.read' => self::ability(['sensitive' => true]),
                'settings.update' => self::ability(['protection' => 'privileged']),
                'system.repair' => self::ability(['protection' => 'system']),
            ],
            'roles' => [
                'reader' => ['pupils.read'], 'contact' => ['pupils.contact'], 'counsellor' => ['reports.read'],
                'manager' => ['settings.update'], 'operator' => ['system.repair'],
            ],
            'function_roles' => [
                'pedagogy.teacher' => ['reader', 'contact'], 'pedagogy.principal' => ['counsellor'], 'ict.system_admin' => ['operator'],
            ],
        ];
    }

    /** Zustände der Zuordnung: ohne Eintrag Standard, mit Modulrollen Individuell, mit leerer Liste Keine Zuordnung. */
    public function test_three_states(): void
    {
        $custom = ['pedagogy.teacher' => ['reader'], 'pedagogy.principal' => []];

        $this->assertSame(RoleMapping::INDIVIDUAL, RoleMapping::state($custom, 'pedagogy.teacher'));
        $this->assertSame(RoleMapping::NONE, RoleMapping::state($custom, 'pedagogy.principal'));
        $this->assertSame(RoleMapping::STANDARD, RoleMapping::state($custom, 'pedagogy.intern'));
    }

    /** Die Vorlage bleibt unverändert; eine leere Zuordnung aktiviert sie nicht wieder, Zurücksetzen (Eintrag entfernen) schon. */
    public function test_custom_mapping_overrides_the_template(): void
    {
        $manifest = self::manifest();
        $custom = ['pedagogy.teacher' => ['reader'], 'pedagogy.principal' => [], 'pedagogy.intern' => ['reader']];

        $effective = RoleMapping::effective($manifest, $custom);

        $this->assertSame(['reader'], $effective['pedagogy.teacher']);
        $this->assertSame([], $effective['pedagogy.principal']);
        $this->assertSame(['reader'], $effective['pedagogy.intern']);
        $this->assertSame(['operator'], $effective['ict.system_admin']);
        $this->assertSame(self::manifest(), $manifest);
        $this->assertSame(['counsellor'], RoleMapping::effective($manifest, [])['pedagogy.principal']);
    }

    /** R2, R4: Vererbung ist nur additiv – geerbte vererbbare Rechte bleiben in allen drei Zuständen, nur die direkte Zuordnung fällt weg. */
    public function test_inherited_rights_stay_in_every_state(): void
    {
        $manifest = self::manifest();

        $standard = RoleMapping::abilities($manifest, RoleMapping::effective($manifest, []), 'pedagogy.class_teacher');
        $none = RoleMapping::abilities($manifest, RoleMapping::effective($manifest, ['pedagogy.class_teacher' => []]), 'pedagogy.class_teacher');
        $own = RoleMapping::abilities($manifest, RoleMapping::effective($manifest, ['pedagogy.class_teacher' => ['counsellor']]), 'pedagogy.class_teacher');

        $this->assertSame(['pupils.read'], $standard);   // von pedagogy.teacher nur das vererbbare Recht
        $this->assertSame(['pupils.read'], $none);
        $this->assertSame(['pupils.read', 'reports.read'], $own);
        $this->assertSame(['pupils.contact', 'pupils.read'], RoleMapping::abilities($manifest, RoleMapping::effective($manifest, []), 'pedagogy.teacher'));
    }

    /** R34: Angepasst werden nur zuweisbare Rollen des Katalogs mit Modulrollen des Manifests; `system` vergibt die Schule nie neu. */
    public function test_only_known_roles_and_no_system_rights(): void
    {
        $manifest = self::manifest();

        $this->assertSame([], RoleMapping::problems($manifest, ['pedagogy.teacher' => ['reader', 'counsellor'], 'pedagogy.intern' => []]));
        $this->assertSame([], RoleMapping::problems($manifest, ['ict.system_admin' => ['operator', 'reader']]));   // steht schon in der Vorlage
        foreach ([
            ['pedagogy' => ['reader']],                       // Bereich, nicht zuweisbar
            ['gibt.es.nicht' => ['reader']],
            ['pedagogy.teacher' => ['unbekannt']],
            ['pedagogy.teacher' => ['reader', 'reader']],
            ['pedagogy.teacher' => 'reader'],
            ['pedagogy.teacher' => ['a' => 'reader']],
            ['pedagogy.teacher' => ['operator']],             // Schutzklasse system
            [0 => ['reader']],
        ] as $custom) {
            $this->assertNotSame([], RoleMapping::problems($manifest, $custom), (string) json_encode($custom));
        }
    }

    /** R31: Die Wirkungsanalyse nennt je Rolle, was sie gewinnt und verliert – auch für die Rollen darunter. */
    public function test_impact_lists_gained_and_lost_rights(): void
    {
        $manifest = self::manifest();

        $impact = RoleMapping::impact($manifest, [], ['pedagogy.teacher' => ['contact']]);

        $this->assertSame(['gained' => [], 'lost' => ['pupils.read']], $impact['roles']['pedagogy.teacher']);
        $this->assertSame(['gained' => [], 'lost' => ['pupils.read']], $impact['roles']['pedagogy.class_teacher']);
        $this->assertFalse(isset($impact['roles']['pedagogy.principal']));
        $this->assertFalse($impact['widening']);
        $this->assertFalse($impact['approval']);
        $this->assertSame(['roles' => [], 'widening' => false, 'approval' => false], RoleMapping::impact($manifest, [], ['pedagogy.teacher' => ['contact', 'reader']]));
    }

    /** R15: Gewinnt eine Rolle ein privilegiertes, besonders schützenswertes oder freigabepflichtiges Recht, bestätigt eine zweite Person. */
    public function test_widening_with_protected_rights_needs_a_second_person(): void
    {
        $manifest = self::manifest();

        $normal = RoleMapping::impact($manifest, [], ['pedagogy.intern' => ['reader']]);
        $this->assertTrue($normal['widening']);
        $this->assertFalse($normal['approval']);
        $this->assertSame(['gained' => ['pupils.read'], 'lost' => []], $normal['roles']['pedagogy.intern']);

        $this->assertTrue(RoleMapping::impact($manifest, [], ['pedagogy.intern' => ['counsellor']])['approval']);
        $this->assertTrue(RoleMapping::impact($manifest, [], ['pedagogy.intern' => ['manager']])['approval']);
        $this->assertFalse(RoleMapping::impact($manifest, ['pedagogy.intern' => ['manager']], [])['approval']);   // wegnehmen braucht keine zweite Person
        // zurück auf die Vorlage ist auch eine Änderung mit Wirkung
        $this->assertTrue(RoleMapping::impact($manifest, ['pedagogy.principal' => []], [])['approval']);
    }

    /** R40: Der Fingerabdruck bindet eine Freigabe an den Inhalt, unabhängig von der Reihenfolge. */
    public function test_fingerprint_is_bound_to_the_content(): void
    {
        $a = RoleMapping::fingerprint(['pedagogy.teacher' => ['reader', 'contact'], 'pedagogy.intern' => []]);

        $this->assertSame($a, RoleMapping::fingerprint(['pedagogy.intern' => [], 'pedagogy.teacher' => ['contact', 'reader']]));
        $this->assertNotSame($a, RoleMapping::fingerprint(['pedagogy.teacher' => ['reader', 'contact']]));
        $this->assertNotSame($a, RoleMapping::fingerprint(['pedagogy.teacher' => ['reader'], 'pedagogy.intern' => []]));
        $this->assertSame(64, strlen($a));
    }

    /** E84 f, E47: Organisations-Admin und Systemadministration erhalten das Recht der eingeschränkten Bearbeitung nie, auch nicht angepasst. */
    public function test_restriction_never_for_administrators(): void
    {
        $manifest = self::manifest();
        $manifest['abilities']['pupils.restrict_processing'] = self::ability(['protection' => 'privileged']);
        $manifest['roles']['restrictor'] = ['pupils.restrict_processing'];

        $this->assertSame([], RoleMapping::problems($manifest, ['administration.clerk' => ['restrictor']]));
        foreach (['org_admin', 'ict.system_admin'] as $role) {
            $problems = RoleMapping::problems($manifest, [$role => ['restrictor']]);
            $this->assertNotSame([], array_filter($problems, fn (string $p): bool => str_contains($p, 'E84 f')), $role.': '.implode(' | ', $problems));
        }
    }

    /** E84 f, E47, F126: Der Ausschluss gilt auch für eigene Rollen unter der Systemadministration, für andere eigene Rollen nicht. */
    public function test_restriction_never_for_custom_roles_below_administrators(): void
    {
        $manifest = self::manifest();
        $manifest['abilities']['pupils.restrict_processing'] = self::ability(['protection' => 'privileged']);
        $manifest['roles']['restrictor'] = ['pupils.restrict_processing'];
        $manifest['custom_roles'] = ['org.ict.server_team' => 'ict.system_admin', 'org.ict.server_deputy' => 'org.ict.server_team', 'org.administration.registry' => 'administration.clerk'];

        foreach (['org.ict.server_team', 'org.ict.server_deputy'] as $role) {
            $problems = RoleMapping::problems($manifest, [$role => ['restrictor']]);
            $this->assertNotSame([], array_filter($problems, fn (string $p): bool => str_contains($p, 'E84 f')), $role);
            $this->assertSame([], RoleMapping::problems($manifest, [$role => ['reader']]), $role);
        }
        $this->assertSame([], RoleMapping::problems($manifest, ['org.administration.registry' => ['restrictor']]));
        $this->assertSame(['org.ict.server_deputy', 'org_admin'], RoleMapping::restrictors($manifest, [
            'org.ict.server_deputy' => ['reader', 'restrictor'], 'org.ict.server_team' => ['reader'], 'org.administration.registry' => ['restrictor'], 'org_admin' => ['restrictor'],
        ]));
    }
}
