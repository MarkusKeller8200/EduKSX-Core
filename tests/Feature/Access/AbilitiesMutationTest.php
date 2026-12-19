<?php

namespace EduKSX\Core\Tests\Feature\Access;

use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Tests\TestCase;
use InvalidArgumentException;
use LogicException;

/** Rechte und Rollen im bisherigen Modell: Werte, Typen, Meldungen (Core #377, Mutationstests). Nur erfundene Rechte. */
final class AbilitiesMutationTest extends TestCase
{
    /** @param  array<string, mixed>  $access */
    private function access(array $access): void
    {
        config(['eduksx.access' => $access]);
    }

    public function test_all_normalises_types_and_defaults(): void
    {
        $this->access(['abilities' => [
            'terms.read' => ['scope_action' => 'read'],
            'terms.manage' => ['scope_action' => 'admin', 'label' => 12345, 'sensitive' => 1],
            'terms.sys' => ['scope_action' => 'write', 'class' => 'system', 'label' => 'System', 'sensitive' => 0],
        ]]);

        $this->assertSame([
            'terms.read' => ['scope_action' => 'read', 'label' => 'terms.read', 'class' => 'normal', 'sensitive' => false],
            'terms.manage' => ['scope_action' => 'admin', 'label' => '12345', 'class' => 'privileged', 'sensitive' => true],
            'terms.sys' => ['scope_action' => 'write', 'label' => 'System', 'class' => 'system', 'sensitive' => false],
        ], Abilities::all());
    }

    public function test_all_names_the_faulty_ability(): void
    {
        $this->access(['abilities' => ['Bad' => ['scope_action' => 'read']]]);
        try {
            Abilities::all();
            $this->fail('nicht abgewiesen');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Recht «Bad»: Schema <ressource>.<aktion> (RO2).', $e->getMessage());
        }

        $this->access(['abilities' => ['terms.read' => ['scope_action' => 'list']]]);
        try {
            Abilities::all();
            $this->fail('nicht abgewiesen');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Recht «terms.read»: scope_action muss read, write, delete oder admin sein.', $e->getMessage());
        }

        $this->access(['abilities' => ['terms.read' => ['scope_action' => 'read', 'class' => 'secret']]]);
        try {
            Abilities::all();
            $this->fail('nicht abgewiesen');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Recht «terms.read»: Schutzklasse normal, privileged oder system.', $e->getMessage());
        }
    }

    public function test_schema_two_is_not_enforced_yet(): void
    {
        $this->access(['schema' => 2]);

        try {
            Abilities::all();
            $this->fail('nicht abgewiesen');
        } catch (LogicException $e) {
            $this->assertStringStartsWith('eduksx.access.schema ist gesetzt: Das Berechtigungsmanifest nach Schema 2 wird noch nicht durchgesetzt', $e->getMessage());
        }
    }

    public function test_problems_with_schema_two_list_every_manifest_problem_and_the_notice(): void
    {
        $this->access(['schema' => 2, 'mode' => 'bogus', 'extra' => 1]);

        $this->assertSame([
            'access.extra: unbekannte Angabe.',
            'access.mode: organization, platform oder hybrid.',
            'access.schema: Schema 2 wird noch nicht durchgesetzt (Etappe 2a, #148); produktiv ohne «schema» arbeiten (E32).',
        ], Abilities::problems());
    }

    public function test_roles_resolve_nested_roles_sorted_and_unique(): void
    {
        $this->access(['roles' => [
            'reader' => ['terms.read'],
            'editor' => ['terms.write', 'reader', 'terms.read'],
            'admin' => ['terms.publish', 'editor'],
        ]]);

        $this->assertSame([
            'reader' => ['terms.read'],
            'editor' => ['terms.read', 'terms.write'],
            'admin' => ['terms.publish', 'terms.read', 'terms.write'],
        ], Abilities::roles());
        $this->assertSame(['terms.publish', 'terms.read', 'terms.write'], Abilities::forRoles(['admin', 'reader', 'unbekannt']));
        $this->assertSame([], Abilities::forRoles([]));
    }

    public function test_roles_that_refer_to_each_other_name_the_circle(): void
    {
        $this->access(['roles' => ['alpha' => ['beta'], 'beta' => ['gamma'], 'gamma' => ['alpha']]]);

        try {
            Abilities::roles();
            $this->fail('nicht abgewiesen');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Rollen verweisen im Kreis: alpha → beta → gamma → alpha.', $e->getMessage());
        }
    }

    public function test_scope_of_an_unknown_ability_is_refused_by_name(): void
    {
        $this->access(['abilities' => ['terms.write' => ['scope_action' => 'write']]]);

        $this->assertSame('demo:terms.write', Abilities::scopeFor('terms.write'));
        try {
            Abilities::scopeFor('terms.gibtsnicht');
            $this->fail('nicht abgewiesen');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Unbekanntes Recht «terms.gibtsnicht».', $e->getMessage());
        }
    }

    public function test_hierarchy_of_the_standard_roles_and_the_read_rule_are_checked(): void
    {
        $this->access([
            'abilities' => [
                'terms.read' => ['scope_action' => 'read'],
                'terms.write' => ['scope_action' => 'write'],
                'people.read_sensitive' => ['scope_action' => 'read', 'sensitive' => true],
            ],
            'roles' => [
                'reader' => ['people.read_sensitive'],
                'editor' => ['terms.write'],
                'admin' => [],
            ],
        ]);

        $this->assertSame([
            'Rolle «editor» hat nicht alle Rechte von «reader» (RO1).',
            'Rolle «admin» hat nicht alle Rechte von «editor» (RO1).',
            'Rolle «reader» fehlt «terms.read» (RO1: alle *.read ausser besonders schützenswerten).',
            '«people.read_sensitive» ist besonders schützenswert: nicht in reader oder editor (RO3).',
        ], Abilities::problems());
    }

    public function test_missing_standard_roles_are_named_and_a_complete_setup_is_clean(): void
    {
        $this->access([
            'abilities' => ['terms.read' => ['scope_action' => 'read']],
            'roles' => ['reader' => ['terms.read']],
        ]);
        $this->assertSame(['Standardrolle «editor» fehlt (RO1).', 'Standardrolle «admin» fehlt (RO1).'], Abilities::problems());

        $this->access([
            'abilities' => ['terms.read' => ['scope_action' => 'read']],
            'roles' => ['reader' => ['terms.read'], 'editor' => ['reader'], 'admin' => ['editor']],
        ]);
        $this->assertSame([], Abilities::problems());
    }

    public function test_unknown_system_and_misnamed_entries_are_reported_per_role(): void
    {
        $this->access([
            'abilities' => ['sys.admin' => ['scope_action' => 'admin', 'class' => 'system'], 'terms.read' => ['scope_action' => 'read']],
            'roles' => [
                'reader' => ['terms.read', 'ghost.read', 'sys.admin'],
                'editor' => ['reader'],
                'admin' => ['editor'],
                'Bad Role' => ['terms.read'],
            ],
        ]);

        $problems = Abilities::problems();

        $this->assertContains('Rolle «Bad Role»: Name nach Steckbrief-Schema (Kleinbuchstaben, Ziffern, _).', $problems);
        $this->assertContains('Rolle «reader»: unbekanntes Recht «ghost.read».', $problems);
        $this->assertContains('Rolle «reader»: Recht «sys.admin» ist «system» und gehört nur dem Super-Admin.', $problems);
    }

    public function test_a_sensitive_system_ability_is_reported(): void
    {
        $this->access([
            'abilities' => ['sys.export' => ['scope_action' => 'write', 'class' => 'system', 'sensitive' => true]],
            'roles' => ['reader' => [], 'editor' => [], 'admin' => []],
        ]);

        $this->assertContains('«sys.export» ist besonders schützenswert und kann nicht «system» sein: der Super-Admin hat es nicht (#52).', Abilities::problems());
    }

    public function test_an_invalid_ability_is_returned_as_the_only_problem(): void
    {
        $this->access(['abilities' => ['Bad' => ['scope_action' => 'read']], 'roles' => ['reader' => []]]);

        $this->assertSame(['Recht «Bad»: Schema <ressource>.<aktion> (RO2).'], Abilities::problems());
    }
}
