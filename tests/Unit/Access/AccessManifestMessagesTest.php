<?php

namespace EduKSX\Core\Tests\Unit\Access;

use EduKSX\Core\Access\AccessManifest;
use PHPUnit\Framework\TestCase;

/** Wortlaut der Meldungen, Fingerabdruck und Hilfsabfragen des Manifests: exakte Texte (Core #377, Mutationstests). */
final class AccessManifestMessagesTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function ability(array $override = []): array
    {
        return [...[
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'class'],
            'label' => 'Lernende lesen',
        ], ...$override];
    }

    /** @return array<string, mixed> */
    private static function valid(): array
    {
        return [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => ['pupils.read' => self::ability()],
            'roles' => ['reader' => ['pupils.read']],
            'function_roles' => ['pedagogy.teacher' => ['reader']],
        ];
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return list<string>
     */
    private static function problemsOf(string $name, array $definition, string $mode = 'organization'): array
    {
        return AccessManifest::problems(['schema' => 2, 'mode' => $mode, 'abilities' => [$name => $definition]]);
    }

    public function test_schema_message_names_the_supported_version(): void
    {
        $this->assertSame(['access.schema: Unterstützt wird Version 2; ohne Angabe gilt das bisherige Modell (E32).'], AccessManifest::problems(['schema' => 3]));
        $this->assertSame(['access.schema: Unterstützt wird Version 2; ohne Angabe gilt das bisherige Modell (E32).'], AccessManifest::problems([]));
    }

    public function test_unknown_entry_and_mode_are_both_reported(): void
    {
        $this->assertSame(
            ['access.extra: unbekannte Angabe.', 'access.mode: organization, platform oder hybrid.'],
            AccessManifest::problems(['schema' => 2, 'mode' => 'global', 'extra' => 1]),
        );
        $this->assertSame(
            ['access.extra: unbekannte Angabe.', 'access.roles: Liste erwartet.'],
            AccessManifest::problems(['schema' => 2, 'mode' => 'organization', 'extra' => 1, 'roles' => 'x']),
        );
    }

    public function test_ability_enumerations_name_the_allowed_values(): void
    {
        $problems = self::problemsOf('pupils.read', self::ability(['protection' => 'secret', 'category' => 'business', 'actors' => ['robot']]));

        $this->assertContains('Recht «pupils.read»: «protection» muss normal, privileged, system sein (E34).', $problems);
        $this->assertContains('Recht «pupils.read»: «category» muss functional, technical, access, governance sein (E34).', $problems);
        $this->assertContains('Recht «pupils.read»: «actors» nennt mindestens einen Akteurstyp aus person, guest, service (E34).', $problems);
    }

    public function test_sensitive_ability_names_each_required_flag_value(): void
    {
        $problems = self::problemsOf('pupils.export_sensitive', self::ability([
            'sensitive' => true, 'protection' => 'privileged', 'approval' => false, 'audit' => false, 'inheritable' => true, 'delegable' => true,
            'scope_types' => ['organization'],
        ]));

        $this->assertContains('Recht «pupils.export_sensitive» ist besonders schützenswert: «approval» muss true sein (E43, R5).', $problems);
        $this->assertContains('Recht «pupils.export_sensitive» ist besonders schützenswert: «audit» muss true sein (E43, R5).', $problems);
        $this->assertContains('Recht «pupils.export_sensitive» ist besonders schützenswert: «inheritable» muss false sein (E43, R5).', $problems);
        $this->assertContains('Recht «pupils.export_sensitive» ist besonders schützenswert: «delegable» muss false sein (E43, R5).', $problems);
    }

    public function test_hybrid_mode_needs_a_valid_context_per_ability(): void
    {
        $message = 'Recht «pupils.read»: Im Modus hybrid nennt jedes Recht «context» (organization oder platform, R45).';

        $this->assertContains($message, self::problemsOf('pupils.read', self::ability(['context' => 'global']), 'hybrid'));
        $this->assertContains($message, self::problemsOf('pupils.read', self::ability(), 'hybrid'));
        $this->assertContains($message, self::problemsOf('pupils.read', self::ability(['context' => 7]), 'hybrid'));
        $this->assertNotContains($message, self::problemsOf('pupils.read', self::ability(['context' => 'organization']), 'hybrid'));
    }

    public function test_restricted_processing_names_the_fixed_combination(): void
    {
        $name = 'pupils.restrict_processing';
        $problems = self::problemsOf($name, self::ability(['elevated' => true]));

        $this->assertContains('Recht «'.$name.'»: Die eingeschränkte Bearbeitung verlangt «protection: "privileged"» (E84 b).', $problems);
        $this->assertContains('Recht «'.$name.'»: Die eingeschränkte Bearbeitung verlangt «step_up: true» (E84 b).', $problems);
        $this->assertContains('Recht «'.$name.'»: Die eingeschränkte Bearbeitung verlangt «inheritable: false» (E84 b).', $problems);
        $this->assertContains('Recht «'.$name.'»: Die eingeschränkte Bearbeitung verlangt «delegable: false» (E84 b).', $problems);
        $this->assertContains('Recht «'.$name.'»: Die eingeschränkte Bearbeitung ist kein Recht mit erhöhtem Schutz (E84 b).', $problems);
        $this->assertNotContains('Recht «'.$name.'»: Die eingeschränkte Bearbeitung verlangt «audit: true» (E84 b).', $problems);
    }

    public function test_elevated_ability_names_each_required_value(): void
    {
        $name = 'pupils.read_protected';
        $problems = self::problemsOf($name, self::ability(['elevated' => true, 'protection' => 'normal', 'audit' => false, 'sensitive' => true, 'inheritable' => true]));

        $this->assertContains("Recht «{$name}» hat erhöhten Schutz: «protection» muss 'privileged' sein (E77 c).", $problems);
        $this->assertContains("Recht «{$name}» hat erhöhten Schutz: «audit» muss true sein (E77 c).", $problems);
        $this->assertContains("Recht «{$name}» hat erhöhten Schutz: «sensitive» muss false sein (E77 c).", $problems);
        $this->assertContains("Recht «{$name}» hat erhöhten Schutz: «inheritable» muss false sein (E77 c).", $problems);
    }

    public function test_base_ability_messages(): void
    {
        $elevated = ['elevated' => true, 'protection' => 'privileged', 'step_up' => true, 'inheritable' => false, 'delegable' => false, 'scope_types' => ['organization']];
        $manifest = static fn (array $abilities): array => ['schema' => 2, 'mode' => 'organization', 'abilities' => $abilities];

        $missing = AccessManifest::problems($manifest(['pupils.read_protected' => self::ability($elevated)]));
        $this->assertContains('Recht «pupils.read_protected»: Das Grundrecht «pupils.read» fehlt im Manifest; ein Recht mit erhöhtem Schutz wirkt nur zusammen mit ihm (E77 h).', $missing);

        $other = AccessManifest::problems($manifest([
            'pupils.read' => self::ability(),
            'teachers.write_protected' => self::ability($elevated + ['base_ability' => 'pupils.read']),
        ]));
        $this->assertContains('Recht «teachers.write_protected»: Das Grundrecht «pupils.read» gehört zu einer anderen Ressource (E77 h).', $other);

        $same = AccessManifest::problems($manifest([
            'pupils.read' => self::ability(),
            'pupils.read_protected' => self::ability($elevated),
        ]));
        $this->assertNotContains('Recht «pupils.read_protected»: Das Grundrecht «pupils.read» gehört zu einer anderen Ressource (E77 h).', $same);

        $circle = AccessManifest::problems($manifest([
            'pupils.a_protected' => self::ability($elevated + ['base_ability' => 'pupils.b_protected']),
            'pupils.b_protected' => self::ability($elevated + ['base_ability' => 'pupils.a_protected']),
        ]));
        $this->assertContains('Recht «pupils.a_protected»: Die Kette der Grundrechte bildet einen Kreis (E77 h).', $circle);

        $chain = AccessManifest::problems($manifest([
            'pupils.read' => self::ability(),
            'pupils.read_protected' => self::ability($elevated),
            'pupils.export_protected' => self::ability($elevated),
        ]));
        $this->assertNotContains('Recht «pupils.export_protected»: Die Kette der Grundrechte bildet einen Kreis (E77 h).', $chain);
        $this->assertNotContains('Recht «pupils.read_protected»: Die Kette der Grundrechte bildet einen Kreis (E77 h).', $chain);
    }

    public function test_functional_platform_roles_must_be_a_list_of_unique_known_roles(): void
    {
        $manifest = self::valid();

        $this->assertSame(
            ['access.functional_platform_roles: Liste von Modulrollen erwartet (E87).'],
            AccessManifest::problems([...$manifest, 'functional_platform_roles' => 'reader']),
        );
        $this->assertSame(
            ['access.functional_platform_roles: jede Modulrolle nur einmal.', 'Fachliche Plattformrolle «ghost»: unbekannte oder leere Modulrolle (E87).'],
            AccessManifest::problems([...$manifest, 'functional_platform_roles' => ['ghost', 'ghost']]),
        );
    }

    public function test_functional_platform_role_with_a_system_ability_is_named(): void
    {
        $problems = AccessManifest::problems([
            'schema' => 2,
            'mode' => 'platform',
            'abilities' => ['ops.run' => self::ability(['protection' => 'system', 'step_up' => true, 'scope_types' => []])],
            'roles' => ['operator' => ['ops.run']],
            'functional_platform_roles' => ['operator'],
        ]);

        $this->assertContains('Fachliche Plattformrolle «operator»: Das Recht «ops.run» hat die Schutzklasse system; vergeben wird die Rolle nach E41 (FP2).', $problems);
    }

    public function test_functional_platform_roles_list_is_unique_and_reindexed(): void
    {
        $this->assertSame(['b', 'a'], AccessManifest::functionalPlatformRoles(['functional_platform_roles' => ['b', 'b', 'a']]));
        $this->assertSame([], AccessManifest::functionalPlatformRoles(['functional_platform_roles' => 'b']));
        $this->assertSame([], AccessManifest::functionalPlatformRoles([]));
    }

    public function test_fingerprint_ignores_order_and_keeps_unicode_and_slashes(): void
    {
        $this->assertSame(hash('sha256', '{"a":1,"b":"Lernende lesen/ä"}'), AccessManifest::fingerprint(['b' => 'Lernende lesen/ä', 'a' => 1]));
        $this->assertSame(hash('sha256', '{"x":["a","b"]}'), AccessManifest::fingerprint(['x' => ['b', 'a']]));
        $this->assertSame(hash('sha256', '{"x":[2,1]}'), AccessManifest::fingerprint(['x' => [2, 1]]), 'Listen mit Zahlen behalten ihre Reihenfolge');
        $this->assertSame(AccessManifest::fingerprint(self::valid()), AccessManifest::fingerprint(array_reverse(self::valid(), true)));
    }

    public function test_sensitive_elevated_and_context_lookups_default_to_the_safe_answer(): void
    {
        $manifest = ['mode' => 'organization', 'abilities' => ['pupils.read' => [], 'pupils.export' => ['sensitive' => true, 'elevated' => true]]];

        $this->assertFalse(AccessManifest::sensitive($manifest, 'pupils.read'));
        $this->assertFalse(AccessManifest::sensitive($manifest, 'unbekannt.read'));
        $this->assertTrue(AccessManifest::sensitive($manifest, 'pupils.export'));
        $this->assertFalse(AccessManifest::elevated($manifest, 'pupils.read'));
        $this->assertTrue(AccessManifest::elevated($manifest, 'pupils.export'));
        $this->assertSame('organization', AccessManifest::context($manifest, 'pupils.read'));
        $this->assertNull(AccessManifest::context(['mode' => 'global', 'abilities' => ['pupils.read' => []]], 'pupils.read'));
        $this->assertNull(AccessManifest::context(['mode' => 'organization', 'abilities' => ['pupils.read' => 'x']], 'pupils.read'));
        $this->assertNull(AccessManifest::context(['abilities' => ['pupils.read' => []]], 'pupils.read'));
    }
}
