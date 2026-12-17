<?php

namespace EduKSX\Core\Tests\Feature\Access;

use EduKSX\Core\Access\Abilities;
use EduKSX\Core\Tests\TestCase;
use LogicException;

/** Übergang zum Manifest nach Schema 2 (docs/KONZEPT-ROLLEN.md E32, R34; #148). */
final class AccessSchemaTest extends TestCase
{
    /** E32: Ohne `schema` arbeitet das bisherige Modell unverändert. */
    public function test_without_schema_the_previous_model_applies(): void
    {
        config(['eduksx.access' => [
            'abilities' => ['terms.read' => ['scope_action' => 'read', 'label' => 'Begriffe lesen']],
            'roles' => ['reader' => ['terms.read'], 'editor' => ['reader'], 'admin' => ['editor']],
        ]]);

        $this->assertSame(['terms.read'], array_keys(Abilities::all()));
        $this->assertSame([], Abilities::problems());
    }

    /** R34: Mit `schema` registriert Core keine Gates nach dem alten Modell, solange Schema 2 nicht durchgesetzt wird. */
    public function test_schema_two_is_validated_but_not_enforced_yet(): void
    {
        config(['eduksx.access' => [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => ['terms.read' => ['scope_action' => 'read', 'label' => 'Begriffe lesen']],
            'roles' => ['reader' => ['terms.read']],
        ]]);

        $problems = Abilities::problems();
        $this->assertStringContainsString('«inheritable»', implode(' ', $problems));
        $this->assertStringContainsString('noch nicht durchgesetzt', (string) end($problems));

        try {
            Abilities::registerGates(fn (): array => ['reader']);
            $this->fail('Gates dürfen mit Schema 2 noch nicht entstehen.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('Schema 2', $e->getMessage());
        }
    }
}
