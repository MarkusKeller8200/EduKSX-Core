<?php

namespace EduKSX\Core\Tests\Unit\Access;

use EduKSX\Core\Access\AccessManifest;
use PHPUnit\Framework\TestCase;

/** Berechtigungsmanifest nach Schema 2 (docs/KONZEPT-ROLLEN.md «Berechtigungsmanifest»; #148). Je Test die Regel. */
final class AccessManifestTest extends TestCase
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
    private static function sensitive(): array
    {
        return self::ability([
            'inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'sensitive' => true,
            'approval' => true, 'step_up' => true, 'expiry_required' => true, 'scope_types' => ['organization'],
            'label' => 'Lernende mit besonders schützenswerten Daten exportieren',
        ]);
    }

    /**
     * Das Beispiel aus dem Konzept.
     *
     * @return array<string, mixed>
     */
    private static function manifest(): array
    {
        return [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => ['pupils.read' => self::ability(), 'pupils.export_sensitive' => self::sensitive()],
            'roles' => ['reader' => ['pupils.read'], 'sensitive_exporter' => ['pupils.export_sensitive']],
            'function_roles' => ['pedagogy.teacher' => ['reader']],
        ];
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function assertProblem(string $needle, array $manifest): void
    {
        $problems = AccessManifest::problems($manifest);
        $this->assertNotSame([], array_filter($problems, fn (string $p): bool => str_contains($p, $needle)), "«{$needle}» fehlt in: ".implode(' | ', $problems));
    }

    public function test_example_of_the_concept_is_valid(): void
    {
        $this->assertSame([], AccessManifest::problems(self::manifest()));
        $this->assertTrue(AccessManifest::isValid(self::manifest()));
    }

    /** E32: Ohne `schema` gilt das bisherige Modell; Schema 2 ist dafür nicht zuständig. Andere Versionen: abgewiesen. */
    public function test_schema_version(): void
    {
        $this->assertSame(1, AccessManifest::schema(['abilities' => []]));
        $this->assertSame(1, AccessManifest::schema(['schema' => null]));
        $this->assertSame(2, AccessManifest::schema(self::manifest()));
        $this->assertSame(0, AccessManifest::schema(['schema' => '2']));

        foreach ([['abilities' => []], ['schema' => 3] + self::manifest(), ['schema' => '2'] + self::manifest()] as $manifest) {
            $this->assertProblem('access.schema', $manifest);
            $this->assertFalse(AccessManifest::isValid($manifest));
        }
    }

    /** R45: Der Modus ist Pflicht und einer von drei Werten. */
    public function test_mode_is_required(): void
    {
        $manifest = self::manifest();
        unset($manifest['mode']);
        $this->assertProblem('access.mode', $manifest);
        $this->assertProblem('access.mode', ['mode' => 'global'] + self::manifest());
        $this->assertProblem('access.abilities', ['abilities' => 'x'] + self::manifest());
        $this->assertProblem('access.extra: unbekannte Angabe', self::manifest() + ['extra' => true]);
    }

    /** R16: Jede Eigenschaft ist Pflicht; ein fehlender oder falsch getypter Wert wird abgewiesen. */
    public function test_every_property_is_required(): void
    {
        foreach ([...AccessManifest::FLAGS, 'protection', 'category', 'actors', 'scope_types', 'label'] as $field) {
            $manifest = self::manifest();
            unset($manifest['abilities']['pupils.read'][$field]);
            $this->assertProblem("«{$field}»", $manifest);
        }
        foreach (AccessManifest::FLAGS as $flag) {
            $manifest = self::manifest();
            $manifest['abilities']['pupils.read'][$flag] = 1;
            $this->assertProblem("«{$flag}»", $manifest);
        }
        $manifest = self::manifest();
        $manifest['abilities']['pupils.read']['label'] = ' ';
        $this->assertProblem('«label»', $manifest);
        $manifest['abilities']['pupils.read'] = 'read';
        $this->assertProblem('Eigenschaften fehlen', $manifest);
        $manifest['abilities'] = ['Pupils' => self::ability()];
        $this->assertProblem('Schema <ressource>.<aktion>', $manifest);
    }

    /** E34: Unbekannte Werte in `category`, `actors`, `protection` und `scope_types` sowie unbekannte Felder. */
    public function test_unknown_values_are_rejected(): void
    {
        foreach ([
            'category' => ['«category»', 'business'],
            'protection' => ['«protection»', 'secret'],
            'actors' => ['«actors»', ['person', 'robot']],
            'scope_types' => ['unbekannter Geltungsbereich «campus»', ['campus']],
            'scope_action' => ['scope_action', 'list'],
            'class' => ['unbekannte Eigenschaft «class»', 'privileged'],
        ] as $field => [$needle, $value]) {
            $manifest = self::manifest();
            $manifest['abilities']['pupils.read'][$field] = $value;
            $this->assertProblem($needle, $manifest);
        }
        foreach ([[], 'person', ['person' => true], [1]] as $actors) {
            $manifest = self::manifest();
            $manifest['abilities']['pupils.read']['actors'] = $actors;
            $this->assertProblem('«actors»', $manifest);
        }
        $manifest = self::manifest();
        $manifest['abilities']['pupils.read']['scope_action'] = 'read';
        $this->assertSame([], AccessManifest::problems($manifest));
    }

    /** E43, R5: `sensitive` erzwingt `approval` und `audit` und schliesst Vererbung und Delegation aus. */
    public function test_sensitive_abilities_are_never_inheritable_or_delegable(): void
    {
        foreach (['inheritable' => true, 'delegable' => true, 'approval' => false, 'audit' => false] as $flag => $wrong) {
            $manifest = self::manifest();
            $manifest['abilities']['pupils.export_sensitive'][$flag] = $wrong;
            $this->assertProblem("besonders schützenswert: «{$flag}»", $manifest);
        }
        $manifest = self::manifest();
        $manifest['abilities']['pupils.export_sensitive']['protection'] = 'system';
        $manifest['roles']['sensitive_exporter'] = [];
        $this->assertProblem('kann nicht «system» sein', $manifest);
    }

    /** E44, R13: Privilegierte und besonders schützenswerte Rechte lassen den Akteurstyp `guest` nicht zu. */
    public function test_guests_never_get_privileged_or_sensitive_abilities(): void
    {
        $manifest = self::manifest();
        $manifest['abilities']['pupils.read']['actors'] = ['person', 'guest'];
        $this->assertSame([], AccessManifest::problems($manifest), 'Ein normales Recht darf Gäste zulassen.');

        $manifest['abilities']['pupils.read']['protection'] = 'privileged';
        $this->assertProblem('«guest» nicht zu', $manifest);

        $manifest = self::manifest();
        $manifest['abilities']['pupils.export_sensitive']['actors'] = ['guest'];
        $this->assertProblem('«guest» nicht zu', $manifest);
    }

    /** R34: Ein organisationsbezogenes Recht nennt mindestens einen Geltungsbereich; leer heisst nie «ganze Organisation». */
    public function test_organization_abilities_need_a_scope_type(): void
    {
        $manifest = self::manifest();
        $manifest['abilities']['pupils.read']['scope_types'] = [];
        $this->assertProblem('mindestens ein Geltungsbereich', $manifest);
    }

    /** E21, R6: Eine Modulrolle mischt Fachrechte nicht mit technischen Rechten oder Rechten der Rechteverwaltung. */
    public function test_module_roles_do_not_mix_functional_with_technical_or_access_abilities(): void
    {
        foreach (['technical', 'access'] as $category) {
            $manifest = self::manifest();
            $manifest['abilities']['settings.update'] = self::ability(['category' => $category, 'scope_types' => ['organization'], 'label' => 'Einstellungen']);
            $manifest['roles']['manager'] = ['settings.update'];
            $this->assertSame([], AccessManifest::problems($manifest));

            $manifest['roles']['manager'] = ['pupils.read', 'settings.update'];
            $this->assertProblem('Modulrolle «manager» mischt Fachrechte («pupils.read») mit technischen Rechten oder Rechten der Rechteverwaltung («settings.update»)', $manifest);
        }
        $manifest = self::manifest();
        $manifest['abilities']['audit.read'] = self::ability(['category' => 'governance', 'scope_types' => ['organization'], 'label' => 'Protokoll lesen']);
        $manifest['roles']['inspector'] = ['audit.read'];
        $this->assertSame([], AccessManifest::problems($manifest));
    }

    /** R1, R8: Modulrollen nennen nur bekannte Rechte, nie solche der Schutzklasse `system`, und keine anderen Rollen. */
    public function test_module_roles_reference_known_abilities_only(): void
    {
        $manifest = self::manifest();
        $manifest['roles']['editor'] = ['reader', 'pupils.read'];
        $this->assertProblem('Modulrolle «editor»: unbekanntes Recht «reader»', $manifest);

        $manifest = self::manifest();
        $manifest['roles']['Editor'] = ['pupils.read'];
        $manifest['roles']['broken'] = 'pupils.read';
        $manifest['roles']['odd'] = [7];
        $this->assertProblem('Modulrolle «Editor»: Kleinbuchstaben', $manifest);
        $this->assertProblem('Modulrolle «broken»: Liste von Rechten', $manifest);
        $this->assertProblem('Modulrolle «odd»: unbekanntes Recht «?»', $manifest);

        $manifest = self::manifest();
        $manifest['abilities']['system.admin'] = self::ability(['protection' => 'system', 'category' => 'technical', 'scope_types' => ['organization'], 'label' => 'System']);
        $this->assertSame([], AccessManifest::problems($manifest), 'Das Recht darf bestehen, aber in keiner Modulrolle stehen.');
        $manifest['roles']['operator'] = ['system.admin'];
        $this->assertProblem('Schutzklasse system', $manifest);
    }

    /** S2: Die Vorlage nennt nur zuweisbare Grundrollen – keine Wurzel, Gruppe, Bereiche oder eigenen Rollen. */
    public function test_function_roles_are_assignable_base_roles(): void
    {
        foreach (['person', 'staff', 'pedagogy', 'org.pedagogy.cycle3_head', 'pedagogy.unknown'] as $key) {
            $manifest = self::manifest();
            $manifest['function_roles'][$key] = ['reader'];
            $this->assertProblem("function_roles «{$key}»: nur zuweisbare Grundrollen", $manifest);
        }
        $manifest = self::manifest();
        $manifest['function_roles']['pedagogy.teacher'] = ['writer'];
        $this->assertProblem('unbekannte Modulrolle «writer»', $manifest);
        $manifest['function_roles']['pedagogy.teacher'] = 'reader';
        $this->assertProblem('Liste von Modulrollen', $manifest);
        $manifest['function_roles'] = ['org_admin' => [], 'pedagogy.principal' => ['reader', 'sensitive_exporter']];
        $this->assertSame([], AccessManifest::problems($manifest));
    }

    /** R45: Im Hybridmodul nennt jedes Recht seinen Kontext; Plattform- und Organisationsrechte bleiben getrennt. */
    public function test_hybrid_modules_separate_platform_and_organization(): void
    {
        $manifest = ['mode' => 'hybrid'] + self::manifest();
        $this->assertProblem('Im Modus hybrid nennt jedes Recht «context»', $manifest);

        $manifest['abilities']['pupils.read']['context'] = 'organization';
        $manifest['abilities']['pupils.export_sensitive']['context'] = 'organization';
        $manifest['abilities']['terms.publish'] = self::ability(['context' => 'platform', 'scope_types' => [], 'protection' => 'privileged', 'step_up' => true, 'label' => 'Begriffe global veröffentlichen']);
        $manifest['roles']['global_editor'] = ['terms.publish'];
        $this->assertSame([], AccessManifest::problems($manifest));

        $mixed = $manifest;
        $mixed['roles']['global_editor'] = ['terms.publish', 'pupils.read'];
        $this->assertProblem('mischt Plattform- und Organisationsrechte', $mixed);

        $mapped = $manifest;
        $mapped['function_roles']['pedagogy.teacher'] = ['global_editor'];
        $this->assertProblem('ist eine Plattformrolle', $mapped);

        $scoped = $manifest;
        $scoped['abilities']['terms.publish']['scope_types'] = ['organization'];
        $this->assertProblem('Ein Plattformrecht hat keine Geltungsbereiche', $scoped);
    }

    /** E64, E65: Ein Plattformrecht ist mindestens privilegiert und verlangt Step-up; Gäste sind nie Akteur. */
    public function test_platform_abilities_are_privileged_with_step_up(): void
    {
        $manifest = [
            'schema' => 2,
            'mode' => 'platform',
            'abilities' => ['terms.publish' => self::ability(['scope_types' => [], 'protection' => 'privileged', 'step_up' => true, 'label' => 'Veröffentlichen'])],
            'roles' => ['global_editor' => ['terms.publish']],
        ];
        $this->assertSame([], AccessManifest::problems($manifest));

        $normal = $manifest;
        $normal['abilities']['terms.publish']['protection'] = 'normal';
        $this->assertProblem('mindestens «privileged»', $normal);

        $noStepUp = $manifest;
        $noStepUp['abilities']['terms.publish']['step_up'] = false;
        $this->assertProblem('verlangt «step_up» (E65)', $noStepUp);

        $guest = $manifest;
        $guest['abilities']['terms.publish']['actors'] = ['person', 'guest'];
        $this->assertProblem('lässt «guest» nicht zu', $guest);

        $service = $manifest;
        $service['abilities']['terms.publish']['actors'] = ['person', 'service'];
        $this->assertSame([], AccessManifest::problems($service));
    }

    /** R45: Ein Plattformmodul hat keine Funktionsrollen; `context` darf dem Modus nicht widersprechen. */
    public function test_platform_modules_have_no_function_roles(): void
    {
        $manifest = [
            'schema' => 2,
            'mode' => 'platform',
            'abilities' => ['terms.publish' => self::ability(['scope_types' => [], 'protection' => 'privileged', 'step_up' => true, 'label' => 'Veröffentlichen'])],
            'roles' => ['global_editor' => ['terms.publish']],
        ];
        $this->assertSame([], AccessManifest::problems($manifest));

        $manifest['function_roles'] = ['pedagogy.teacher' => ['global_editor']];
        $this->assertProblem('Ein Plattformmodul hat keine Zuordnung', $manifest);
        $this->assertProblem('ist eine Plattformrolle', $manifest);

        $manifest = self::manifest();
        $manifest['abilities']['pupils.read']['context'] = 'platform';
        $this->assertProblem('widerspricht dem Modus «organization»', $manifest);
        $manifest['abilities']['pupils.read']['context'] = 'organization';
        $this->assertSame([], AccessManifest::problems($manifest));
    }

    /** E24, R30: Die Version des Manifests hängt am Inhalt, nicht an der Reihenfolge. */
    public function test_fingerprint_follows_content_not_order(): void
    {
        $manifest = self::manifest();
        $reordered = array_reverse($manifest, true);
        $reordered['abilities'] = array_reverse($manifest['abilities'], true);
        $reordered['abilities']['pupils.read']['scope_types'] = ['class', 'site', 'organization'];
        $this->assertSame(AccessManifest::fingerprint($manifest), AccessManifest::fingerprint($reordered));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', AccessManifest::fingerprint($manifest));

        $changed = $manifest;
        $changed['abilities']['pupils.read']['delegable'] = false;
        $this->assertNotSame(AccessManifest::fingerprint($manifest), AccessManifest::fingerprint($changed));
        $extended = $manifest;
        $extended['roles']['reader'][] = 'pupils.export_sensitive';
        $this->assertNotSame(AccessManifest::fingerprint($manifest), AccessManifest::fingerprint($extended));
    }

    /**
     * Recht mit erhöhtem Schutz, passend zum Konzept (E77).
     *
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function elevated(array $override = []): array
    {
        return self::ability([
            'inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'elevated' => true,
            'label' => 'Lernende: Felder mit erhöhtem Schutz lesen', ...$override,
        ]);
    }

    /**
     * @param  array<string, array<string, mixed>>  $abilities  zusätzliche Rechte
     * @return array<string, mixed>
     */
    private static function withElevated(array $abilities): array
    {
        $manifest = self::manifest();
        $manifest['abilities'] = [...$manifest['abilities'], ...$abilities];

        return $manifest;
    }

    /** E77 o, R16: `elevated` ist freiwillig; das Beispiel des Konzepts mit `read_protected` und `write_protected` ist gültig. */
    public function test_elevated_example_is_valid_and_optional(): void
    {
        $manifest = self::withElevated([
            'pupils.read_protected' => self::elevated(),
            'pupils.write_protected' => self::elevated(['scope_types' => ['organization', 'class'], 'label' => 'Lernende: Felder mit erhöhtem Schutz ändern']),
            'pupils.export_protected' => self::elevated(['export' => true, 'step_up' => true, 'scope_types' => ['organization'], 'label' => 'Lernende: Felder mit erhöhtem Schutz exportieren']),
        ]);
        $this->assertSame([], AccessManifest::problems($manifest));
        $this->assertTrue(AccessManifest::elevated($manifest, 'pupils.read_protected'));
        $this->assertFalse(AccessManifest::elevated($manifest, 'pupils.read'));
        $this->assertSame('pupils.read', AccessManifest::baseOf('pupils.read_protected', $manifest['abilities']));
        $this->assertSame('pupils.read_protected', AccessManifest::baseOf('pupils.write_protected', $manifest['abilities']));
        $this->assertNull(AccessManifest::baseOf('pupils.read', $manifest['abilities']));

        $plain = self::manifest();
        $plain['abilities']['pupils.read']['elevated'] = false;
        $this->assertSame([], AccessManifest::problems($plain));
        $plain['abilities']['pupils.read']['elevated'] = 'ja';
        $this->assertProblem('«elevated» ist true oder false', $plain);
    }

    /** E77 c, E43, E44, R16: feste Kombination – privileged, audit, nie sensitive, nie vererbbar; Gäste ausgeschlossen. */
    public function test_elevated_rejects_contradicting_properties(): void
    {
        $cases = [
            '«protection» muss \'privileged\'' => ['protection' => 'normal'],
            '«audit» muss true' => ['audit' => false],
            '«sensitive» muss false' => ['sensitive' => true, 'approval' => true],
            '«inheritable» muss false' => ['inheritable' => true],
            'lässt «guest» nicht zu' => ['actors' => ['person', 'guest']],
            '«expiry_required» muss true' => ['actors' => ['person', 'service']],
        ];
        foreach ($cases as $needle => $override) {
            $this->assertProblem($needle, self::withElevated(['pupils.read_protected' => self::elevated($override)]));
        }
        // ein Modul darf strenger sein: Vier-Augen-Antrag und Befristung sind erlaubt
        $this->assertSame([], AccessManifest::problems(self::withElevated(['pupils.read_protected' => self::elevated(['approval' => true, 'expiry_required' => true, 'actors' => ['person', 'service']])])));
    }

    /** E77 b, E77 d: Schlüssel und Eigenschaft passen zusammen; ein Export verlangt Step-up. */
    public function test_elevated_key_and_export(): void
    {
        $this->assertProblem('Ein Recht auf «_protected» trägt «elevated: true»', self::withElevated(['pupils.read_protected' => self::elevated(['elevated' => false])]));
        $this->assertProblem('Ein Recht auf «_protected» trägt «elevated: true»', self::withElevated(['pupils.read_protected' => self::ability(['inheritable' => false])]));
        $this->assertProblem('heisst <ressource>.<aktion>_protected', self::withElevated(['pupils.notes' => self::elevated()]));
        $this->assertProblem('«step_up» muss true', self::withElevated([
            'pupils.read_protected' => self::elevated(),
            'pupils.export_protected' => self::elevated(['export' => true, 'scope_types' => ['organization']]),
        ]));
        $this->assertProblem('«base_ability» gibt es nur zusammen mit «elevated»', self::withElevated(['pupils.list' => self::ability(['base_ability' => 'pupils.read'])]));
    }

    /** F128, #296: Ob ein Recht mit erhöhtem Schutz Felder bekannt gibt, steht im Manifest und hängt nicht am Namen. */
    public function test_elevated_ability_declares_whether_it_exports(): void
    {
        $with = fn (string $name, array $override): array => self::withElevated(['pupils.read_protected' => self::elevated(), $name => self::elevated($override)]);

        // abweichender Name: ohne Angabe abgewiesen und bis dahin wie ein Export behandelt
        $manifest = $with('pupils.download_protected', ['step_up' => true]);
        $this->assertProblem('«pupils.download_protected» hat erhöhten Schutz: «export» fehlt', $manifest);
        $this->assertTrue(AccessManifest::exports($manifest, 'pupils.download_protected'));
        $this->assertProblem('«export» fehlt oder ist nicht true/false', $with('pupils.download_protected', ['step_up' => true, 'export' => 'ja']));
        $this->assertProblem('«pupils.download_protected» exportiert Felder mit erhöhtem Schutz: «step_up» muss true', $with('pupils.download_protected', ['export' => true]));

        $manifest = $with('pupils.download_protected', ['step_up' => true, 'export' => true]);
        $this->assertSame([], AccessManifest::problems($manifest));
        $this->assertTrue(AccessManifest::exports($manifest, 'pupils.download_protected'));

        // gibt nichts bekannt: kein Step-up nötig
        $manifest = $with('pupils.delete_protected', ['export' => false]);
        $this->assertSame([], AccessManifest::problems($manifest));
        $this->assertFalse(AccessManifest::exports($manifest, 'pupils.delete_protected'));
        $this->assertFalse(AccessManifest::exports($manifest, 'pupils.read_protected'));
        $this->assertFalse(AccessManifest::exports($manifest, 'pupils.read'));
        $this->assertFalse(AccessManifest::exports($manifest, 'pupils.unknown'));

        // der Name «export…» lässt sich nicht abwählen
        $manifest = $with('pupils.export_protected', ['step_up' => true, 'export' => false]);
        $this->assertProblem('heisst Export: «export» muss true sein', $manifest);
        $this->assertTrue(AccessManifest::exports($manifest, 'pupils.export_protected'));

        // Lesen, Schreiben und Rechte ohne erhöhten Schutz tragen die Angabe nie
        foreach (['read_protected', 'write_protected'] as $action) {
            $this->assertProblem('«export» gibt es nur bei', $with('pupils.'.$action, ['export' => true]));
        }
        $this->assertProblem('«export» gibt es nur bei', self::withElevated(['pupils.export' => self::ability(['export' => true])]));
    }

    /** E77 h: Grundrecht vorhanden, gleicher Kontext, kein Kreis; Geltungsbereiche nie weiter als beim Leserecht. */
    public function test_elevated_needs_its_base_with_wider_scopes(): void
    {
        $this->assertProblem('Geltungsbereiche nie weiter als beim Grundrecht «pupils.read»', self::withElevated(['pupils.read_protected' => self::elevated(['scope_types' => ['organization', 'level']])]));
        $this->assertProblem('Das Grundrecht «persons.read» fehlt', self::withElevated(['persons.read_protected' => self::elevated()]));
        $this->assertProblem('Das Grundrecht «pupils.read_protected» fehlt', self::withElevated(['pupils.write_protected' => self::elevated()]));

        // anderes Leserecht über base_ability
        $manifest = self::withElevated(['pupils.view' => self::ability(['scope_types' => ['organization', 'class']]), 'pupils.read_protected' => self::elevated(['base_ability' => 'pupils.view', 'scope_types' => ['organization', 'class']])]);
        $this->assertSame([], AccessManifest::problems($manifest));
        $this->assertSame('pupils.view', AccessManifest::baseOf('pupils.read_protected', $manifest['abilities']));
        $manifest['abilities']['pupils.read_protected']['scope_types'][] = 'site';
        $this->assertProblem('Geltungsbereiche nie weiter als beim Grundrecht «pupils.view»', $manifest);

        $this->assertProblem('gehört zu einer anderen Ressource', self::withElevated(['persons.read' => self::ability(), 'pupils.read_protected' => self::elevated(['base_ability' => 'persons.read'])]));
        $this->assertProblem('«base_ability» nennt ein Recht', self::withElevated(['pupils.read_protected' => self::elevated(['base_ability' => 'Lesen'])]));
        $this->assertProblem('bildet einen Kreis', self::withElevated([
            'pupils.read_protected' => self::elevated(['base_ability' => 'pupils.write_protected']),
            'pupils.write_protected' => self::elevated(),
        ]));

        $hybrid = self::withElevated(['pupils.read_protected' => self::elevated(['context' => 'organization'])]);
        $hybrid['mode'] = 'hybrid';
        foreach ($hybrid['abilities'] as $name => $definition) {
            $hybrid['abilities'][$name]['context'] = 'organization';
        }
        $this->assertSame([], AccessManifest::problems($hybrid));
        $hybrid['abilities']['pupils.read'] = self::ability(['context' => 'platform', 'scope_types' => [], 'protection' => 'privileged', 'step_up' => true, 'inheritable' => false]);
        $this->assertProblem('hat einen anderen Kontext', $hybrid);
    }

    /** @return array<string, mixed> */
    private static function restriction(array $override = []): array
    {
        return self::ability([...[
            'inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'step_up' => true,
            'label' => 'Bearbeitung einschränken',
        ], ...$override]);
    }

    /** E84 a, b: Das Recht der eingeschränkten Bearbeitung hat eine feste Kombination und das Leserecht daneben. */
    public function test_restriction_has_a_fixed_combination(): void
    {
        $manifest = self::manifest();
        $manifest['abilities']['pupils.restrict_processing'] = self::restriction();
        $manifest['roles']['restrictor'] = ['pupils.restrict_processing', 'pupils.read'];
        $manifest['function_roles']['governance.subject_access'] = ['restrictor'];
        $this->assertSame([], AccessManifest::problems($manifest));
        $this->assertTrue(AccessManifest::restrictsProcessing('pupils.restrict_processing'));
        $this->assertFalse(AccessManifest::restrictsProcessing('pupils.read'));
        $this->assertSame('pupils', AccessManifest::resourceOf('pupils.restrict_processing'));

        foreach ([
            ['step_up' => false], ['protection' => 'normal'], ['audit' => false], ['inheritable' => true],
            ['delegable' => true], ['sensitive' => true, 'approval' => true, 'expiry_required' => true],
        ] as $override) {
            $changed = $manifest;
            $changed['abilities']['pupils.restrict_processing'] = self::restriction($override);
            $this->assertProblem('eingeschränkte Bearbeitung verlangt', $changed);
        }

        $guest = $manifest;
        $guest['abilities']['pupils.restrict_processing'] = self::restriction(['actors' => ['person', 'service']]);
        $this->assertProblem('nur Personen', $guest);

        $wider = $manifest;
        $wider['abilities']['pupils.restrict_processing'] = self::restriction(['scope_types' => ['organization', 'site', 'class', 'level']]);
        $this->assertProblem('gehen nie weiter', $wider);

        $noRead = $manifest;
        $noRead['abilities']['reports.restrict_processing'] = self::restriction();
        $noRead['roles']['restrictor'][] = 'reports.restrict_processing';
        $this->assertProblem('«reports.read» fehlt', $noRead);
    }

    /** E84 f: Ab Werk erhält das Recht nur `governance.subject_access`. */
    public function test_restriction_only_for_subject_access_by_default(): void
    {
        $manifest = self::manifest();
        $manifest['abilities']['pupils.restrict_processing'] = self::restriction();
        $manifest['roles']['restrictor'] = ['pupils.restrict_processing'];
        $manifest['function_roles']['governance.subject_access'] = ['restrictor'];
        $manifest['function_roles']['pedagogy.principal'] = ['restrictor'];

        $this->assertProblem('ab Werk erhält es nur «governance.subject_access»', $manifest);
    }
}
