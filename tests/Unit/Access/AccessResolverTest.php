<?php

namespace EduKSX\Core\Tests\Unit\Access;

use DateTimeImmutable;
use EduKSX\Core\Access\AccessDecision;
use EduKSX\Core\Access\AccessManifest;
use EduKSX\Core\Access\AccessRequest;
use EduKSX\Core\Access\AccessResolver;
use EduKSX\Core\Access\ClaimEntry;
use PHPUnit\Framework\TestCase;

/**
 * Einheitliche Prüfung (docs/KONZEPT-ROLLEN.md «Einheitliche serverseitige Prüfung»; #148). Jeder Test nennt die
 * Regel, die er belegt (R35).
 */
final class AccessResolverTest extends TestCase
{
    private const ORG = '0193a1b2-0000-7000-8000-00000000a001';

    private const OTHER = '0193a1b2-0000-7000-8000-00000000a002';

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function ability(array $override = []): array
    {
        return [...[
            'inheritable' => true, 'delegable' => true, 'protection' => 'normal', 'category' => 'functional',
            'actors' => ['person'], 'sensitive' => false, 'approval' => false, 'step_up' => false,
            'expiry_required' => false, 'audit' => true, 'scope_types' => ['organization', 'site', 'level', 'class'],
            'label' => 'Lernende lesen',
        ], ...$override];
    }

    /**
     * @param  array<string, mixed>  $read  Abweichungen am Recht `pupils.read`
     * @return array<string, mixed>
     */
    private static function manifest(array $read = []): array
    {
        return [
            'schema' => 2,
            'mode' => 'organization',
            'abilities' => [
                'pupils.read' => self::ability($read),
                'pupils.export_sensitive' => self::ability([
                    'inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'sensitive' => true,
                    'approval' => true, 'step_up' => true, 'expiry_required' => true, 'scope_types' => ['organization'],
                    'label' => 'Lernende mit besonders schützenswerten Daten exportieren',
                ]),
            ],
            'roles' => ['reader' => ['pupils.read'], 'sensitive_exporter' => ['pupils.export_sensitive']],
            'function_roles' => ['pedagogy.teacher' => ['reader']],
        ];
    }

    /**
     * @param  array<string, string>  $scopes
     */
    private static function entry(array $scopes = ['class' => 'class-3a'], string $assignment = 'a-17', string $role = 'reader', bool $inherited = false, bool $delegated = false, ?string $until = null): ClaimEntry
    {
        return new ClaimEntry($role, $scopes, $inherited, $assignment, 'pedagogy.teacher', $until === null ? null : new DateTimeImmutable($until), $delegated, $delegated ? 'a-99' : null);
    }

    /**
     * @param  array<string, list<string>>  $scopes
     */
    private static function request(array $scopes = ['class' => ['class-3a'], 'site' => ['site-nord'], 'level' => ['cycle-3']], string $ability = 'pupils.read', string $organization = self::ORG): AccessRequest
    {
        return new AccessRequest($ability, $organization, $scopes);
    }

    /**
     * @param  list<ClaimEntry>  $entries
     * @param  array<string, mixed>|null  $manifest
     */
    private static function decide(array $entries, ?AccessRequest $request = null, ?array $manifest = null, bool $stale = false, bool $stepUp = false, string $actor = 'person'): AccessDecision
    {
        return AccessResolver::decide($manifest ?? self::manifest(), $entries, $request ?? self::request(), $actor, $stale, $stepUp);
    }

    public function test_manifests_of_these_tests_are_valid(): void
    {
        $this->assertSame([], AccessManifest::problems(self::manifest()));
    }

    /** R19, R27: Erlaubt ist ein Zugriff über einen vollständigen Weg; die Erklärung nennt seine Herkunft. */
    public function test_allows_a_complete_path_and_explains_its_origin(): void
    {
        $decision = self::decide([self::entry(inherited: true)]);

        $this->assertTrue($decision->allowed);
        $this->assertSame(AccessDecision::ALLOWED, $decision->reason);
        $this->assertSame([[
            'assignment' => 'a-17', 'role' => 'reader', 'source_role' => 'pedagogy.teacher', 'inherited' => true,
            'delegated' => false, 'scopes' => ['class' => 'class-3a'],
        ]], $decision->paths);
        $this->assertSame([], $decision->rejected);
        $this->assertSame(['allowed', 'reason', 'ability', 'paths', 'rejected'], array_keys($decision->explain()));
    }

    /** R14, R34: Ohne Einträge, ohne passende Modulrolle oder mit einer Rolle, die das Manifest nicht kennt: verweigert. */
    public function test_denies_without_a_role_that_holds_the_ability(): void
    {
        foreach ([[], [self::entry(role: 'sensitive_exporter')], [self::entry(role: 'unknown')]] as $entries) {
            $decision = self::decide($entries);
            $this->assertFalse($decision->allowed);
            $this->assertSame(AccessDecision::NO_PATH, $decision->reason);
            $this->assertSame([], $decision->rejected);
        }
    }

    /** R34: Ein ungültiges Manifest oder ein Recht, das nicht darin steht, gibt nichts frei. */
    public function test_denies_with_invalid_manifest_or_unknown_ability(): void
    {
        $this->assertSame(AccessDecision::MANIFEST_INVALID, self::decide([self::entry()], manifest: [])->reason);
        $this->assertSame(AccessDecision::MANIFEST_INVALID, self::decide([self::entry()], manifest: ['schema' => 3] + self::manifest())->reason);
        $this->assertSame(AccessDecision::UNKNOWN_ABILITY, self::decide([self::entry()], self::request(ability: 'pupils.delete'))->reason);
    }

    /** R27: Ein nicht vererbbares Recht gilt nicht, wenn die Modulrolle über eine Elternrolle kommt. */
    public function test_inherited_entry_does_not_carry_a_non_inheritable_ability(): void
    {
        $manifest = self::manifest(['inheritable' => false]);

        $decision = self::decide([self::entry(inherited: true)], manifest: $manifest);
        $this->assertFalse($decision->allowed);
        $this->assertSame([['assignment' => 'a-17', 'role' => 'reader', 'reason' => AccessDecision::NOT_INHERITABLE]], $decision->rejected);

        $this->assertTrue(self::decide([self::entry(inherited: false)], manifest: $manifest)->allowed);
    }

    /** E38: Ein nicht delegierbares Recht gilt nicht über eine Delegation. */
    public function test_delegated_entry_does_not_carry_a_non_delegable_ability(): void
    {
        $manifest = self::manifest(['delegable' => false]);

        $decision = self::decide([self::entry(delegated: true)], manifest: $manifest);
        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessDecision::NOT_DELEGABLE, $decision->rejected[0]['reason']);

        $this->assertTrue(self::decide([self::entry(delegated: true)])->allowed);
    }

    /** R16: Verlangt das Recht eine Befristung, gilt es nur über eine befristete Zuweisung. */
    public function test_expiry_required_needs_a_limited_assignment(): void
    {
        $manifest = self::manifest(['expiry_required' => true]);

        $this->assertSame(AccessDecision::EXPIRY_REQUIRED, self::decide([self::entry()], manifest: $manifest)->rejected[0]['reason']);
        $this->assertTrue(self::decide([self::entry(until: '2027-07-31T22:00:00Z')], manifest: $manifest)->allowed);
    }

    /** R16: Eine Zuweisung mit einem Geltungsbereich, den das Recht nicht zulässt, gibt dieses Recht nicht. */
    public function test_scope_type_must_be_allowed_for_the_ability(): void
    {
        $manifest = self::manifest(['scope_types' => ['organization', 'site']]);

        $decision = self::decide([self::entry(['class' => 'class-3a'])], manifest: $manifest);
        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessDecision::SCOPE_TYPE, $decision->rejected[0]['reason']);

        $this->assertSame(AccessDecision::SCOPE_TYPE, self::decide([self::entry([])])->rejected[0]['reason'], 'ohne Geltungsbereich kein Weg');
        $this->assertTrue(self::decide([self::entry(['site' => 'site-nord'])], manifest: $manifest)->allowed);
    }

    /** R17, R21: Alle Geltungsbereiche einer Zuweisung müssen das Objekt treffen; ein Bereich schränkt nur ein. */
    public function test_all_scopes_of_an_assignment_must_match(): void
    {
        $entry = self::entry(['site' => 'site-nord', 'level' => 'cycle-3'], 'a-23');

        $this->assertTrue(self::decide([$entry])->allowed);
        $this->assertSame(AccessDecision::OUT_OF_SCOPE, self::decide([$entry], self::request(['site' => ['site-nord'], 'level' => ['cycle-2']]))->rejected[0]['reason']);
        $this->assertSame(AccessDecision::OUT_OF_SCOPE, self::decide([$entry], self::request(['site' => ['site-sued'], 'level' => ['cycle-3']]))->rejected[0]['reason']);
        $this->assertTrue(self::decide([$entry], self::request(['site' => ['site-sued', 'site-nord'], 'level' => ['cycle-3']]))->allowed, 'das Objekt darf in mehreren Bereichen eines Typs liegen');
    }

    /** R34: Nennt das Modul einen Geltungsbereich der Zuweisung für das Objekt nicht, wird verweigert. */
    public function test_denies_when_a_scope_is_not_resolved(): void
    {
        $decision = self::decide([self::entry(['site' => 'site-nord', 'level' => 'cycle-3'])], self::request(['site' => ['site-nord']]));

        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessDecision::SCOPE_UNRESOLVED, $decision->rejected[0]['reason']);
        $this->assertSame(AccessDecision::OUT_OF_SCOPE, self::decide([self::entry()], self::request(['class' => []]))->rejected[0]['reason']);
    }

    /** R17: Zwei Zuweisungen weiten einander nicht aus; jede wird für sich geprüft. */
    public function test_paths_do_not_widen_each_other(): void
    {
        $entries = [self::entry(['site' => 'site-nord', 'level' => 'cycle-2'], 'a-1'), self::entry(['site' => 'site-sued', 'level' => 'cycle-3'], 'a-2')];

        $decision = self::decide($entries, self::request(['site' => ['site-nord'], 'level' => ['cycle-3']]));
        $this->assertFalse($decision->allowed, 'Standort aus a-1 und Stufe aus a-2 ergeben keinen Weg');
        $this->assertCount(2, $decision->rejected);

        $decision = self::decide($entries, self::request(['site' => ['site-sued'], 'level' => ['cycle-3']]));
        $this->assertTrue($decision->allowed);
        $this->assertSame(['a-2'], array_column($decision->paths, 'assignment'));
        $this->assertSame(['a-1'], array_column($decision->rejected, 'assignment'));
    }

    /** R22: Der Geltungsbereich `organization` gilt nur für die Zielorganisation, dann aber für jedes Objekt darin. */
    public function test_organization_scope_covers_only_its_organization(): void
    {
        $entry = self::entry(['organization' => strtoupper(self::ORG)]);

        $this->assertTrue(self::decide([$entry], self::request([]))->allowed);
        $this->assertSame(AccessDecision::OUT_OF_SCOPE, self::decide([$entry], self::request([], organization: self::OTHER))->rejected[0]['reason']);
    }

    /** R8: Rechte der Schutzklasse `system` gibt es nie über eine Zuweisung. */
    public function test_system_abilities_are_never_granted(): void
    {
        $this->assertSame([], AccessManifest::problems(self::systemManifest()));
        $decision = AccessResolver::decide(self::systemManifest(), [self::entry(['organization' => self::ORG])], self::request([], 'pupils.purge'), 'person', false, true);

        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessDecision::SYSTEM, $decision->reason);
    }

    /** R45: Rechte im Plattformkontext prüft diese Auflösung nicht; verweigert. */
    public function test_platform_context_is_denied(): void
    {
        $manifest = ['mode' => 'platform', 'abilities' => ['pupils.read' => self::ability(['scope_types' => [], 'protection' => 'privileged', 'step_up' => true])], 'function_roles' => []] + self::manifest();
        $manifest['roles'] = ['reader' => ['pupils.read']];

        $this->assertSame([], AccessManifest::problems($manifest));
        $this->assertSame(AccessDecision::PLATFORM, self::decide([self::entry()], manifest: $manifest)->reason);
    }

    /** R16: Nur die Arten von Akteuren, die das Recht nennt. */
    public function test_actor_must_be_allowed(): void
    {
        $this->assertSame(AccessDecision::ACTOR, self::decide([self::entry()], actor: 'guest')->reason);
        $this->assertSame(AccessDecision::ACTOR, self::decide([self::entry()], actor: 'service')->reason);
        $this->assertTrue(self::decide([self::entry()], manifest: self::manifest(['actors' => ['person', 'guest']]), actor: 'guest')->allowed);
        // auch wenn das Manifest es fälschlich zulässt (R13, E44; #630)
        foreach ([['protection' => 'privileged'], ['sensitive' => true], ['elevated' => true]] as $guarded) {
            $this->assertFalse(self::decide([self::entry()], manifest: self::manifest(['actors' => ['person', 'guest'], ...$guarded]), actor: 'guest')->allowed);
        }
    }

    /** R38: Ist der Sperrstand veraltet, gelten nur normale, nicht besonders schützenswerte Rechte weiter. */
    public function test_stale_state_denies_privileged_and_sensitive_abilities(): void
    {
        $exporter = self::entry(['organization' => self::ORG], role: 'sensitive_exporter', until: '2027-07-31T22:00:00Z');
        $request = self::request([], 'pupils.export_sensitive');

        $this->assertTrue(self::decide([$exporter], $request, stepUp: true)->allowed);
        $this->assertSame(AccessDecision::STALE, self::decide([$exporter], $request, stale: true, stepUp: true)->reason);
        $this->assertTrue(self::decide([self::entry()], stale: true)->allowed, 'normale Rechte gelten weiter');
        $this->assertSame(AccessDecision::STALE, self::decide([self::entry()], manifest: self::manifest(['protection' => 'privileged']), stale: true)->reason);
        $this->assertSame(AccessDecision::STALE, self::decide([self::entry(['organization' => self::ORG], until: '2027-07-31T22:00:00Z')], manifest: self::manifest(['sensitive' => true, 'approval' => true, 'inheritable' => false, 'delegable' => false]), stale: true)->reason, 'besonders schützenswert bei Schutzklasse normal');
    }

    /** R16: Step-up – ohne frische Bestätigung des zweiten Faktors verweigert. */
    public function test_step_up_is_required(): void
    {
        $exporter = self::entry(['organization' => self::ORG], role: 'sensitive_exporter', until: '2027-07-31T22:00:00Z');

        $this->assertSame(AccessDecision::STEP_UP, self::decide([$exporter], self::request([], 'pupils.export_sensitive'))->reason);
        $this->assertTrue(self::decide([$exporter], self::request([], 'pupils.export_sensitive'), stepUp: true)->allowed);
    }

    /** R21, R27: Die Einschränkung von Abfragen nennt dieselben Wege wie die Einzelprüfung. */
    public function test_scopes_match_the_decision(): void
    {
        $entries = [
            self::entry(['class' => 'class-3a'], 'a-17', inherited: true),
            self::entry(['site' => 'site-nord', 'level' => 'cycle-3'], 'a-23'),
            self::entry(['class' => 'class-3a'], 'a-30'),
            self::entry(['organization' => self::OTHER], 'a-31'),
            self::entry(['class' => 'class-1b'], 'a-32', role: 'sensitive_exporter'),
        ];

        $types = ['class', 'site', 'level'];
        $list = fn (array $manifest, AccessRequest $request, array $types, bool $stale = false, bool $stepUp = false, string $actor = 'person'): array => AccessResolver::scopes($manifest, $entries, $request, $types, $actor, $stale, $stepUp);

        $this->assertSame([['class' => 'class-3a'], ['site' => 'site-nord', 'level' => 'cycle-3']], $list(self::manifest(), self::request([]), $types));
        $this->assertSame([['site' => 'site-nord', 'level' => 'cycle-3'], ['class' => 'class-3a']], $list(self::manifest(['inheritable' => false]), self::request([]), $types));
        $this->assertSame([], $list(self::manifest(), self::request([]), $types, actor: 'guest'));
        $this->assertSame([], $list([], self::request([]), $types));
        $this->assertSame([], $list(self::manifest(), self::request([], 'pupils.export_sensitive'), $types, true, true));
        $this->assertSame([], $list(self::manifest(), self::request([], 'pupils.export_sensitive'), $types), 'ohne Step-up nichts');

        foreach ($list(self::manifest(), self::request([]), $types) as $scopes) {
            $object = array_map(fn (string $id): array => [$id], $scopes);
            $this->assertTrue(self::decide($entries, self::request($object))->allowed);
        }
        $this->assertFalse(self::decide($entries, self::request(['class' => ['class-1b'], 'site' => ['site-sued'], 'level' => ['cycle-3']]))->allowed, 'ausserhalb der Liste verweigert auch die Einzelprüfung');
    }

    /** R21, R34: Ein Weg mit einem Typ, den das Modul nicht in die Abfrage übersetzt, entfällt ganz. */
    public function test_scopes_drop_paths_the_module_cannot_translate(): void
    {
        $entries = [self::entry(['class' => 'class-3a'], 'a-17'), self::entry(['site' => 'site-nord', 'level' => 'cycle-3'], 'a-23'), self::entry(['organization' => self::ORG], 'a-40')];
        $request = self::request([]);

        $this->assertSame([['class' => 'class-3a'], ['organization' => self::ORG]], AccessResolver::scopes(self::manifest(), $entries, $request, ['class', 'site'], 'person', false, false));
        $this->assertSame([['organization' => self::ORG]], AccessResolver::scopes(self::manifest(), $entries, $request, [], 'person', false, false));
        $this->assertSame(AccessDecision::SCOPE_UNRESOLVED, self::decide([$entries[1]], self::request(['class' => ['class-3a'], 'site' => ['site-nord']]))->rejected[0]['reason'], 'wie die Einzelprüfung');
    }

    /** R21: IDs werden zeichengenau unterschieden (E58), gleiche Wege nur einmal genannt. */
    public function test_scopes_keep_ids_apart(): void
    {
        $entries = [self::entry(['class' => '10'], 'a-1'), self::entry(['class' => '1e1'], 'a-2'), self::entry(['class' => '10'], 'a-3')];

        $this->assertSame([['class' => '10'], ['class' => '1e1']], AccessResolver::scopes(self::manifest(), $entries, self::request([]), ['class'], 'person', false, false));
    }

    /** Datenminimierung: Als JSON geht nur der Entscheid hinaus; das Protokoll erhält keine verworfenen Wege. */
    public function test_decision_does_not_leak_its_explanation(): void
    {
        $decision = self::decide([self::entry(), self::entry(['class' => 'class-1b'], 'a-50')]);

        $this->assertSame('{"allowed":true}', json_encode($decision));
        $this->assertSame(['ability' => 'pupils.read', 'allowed' => true, 'reason' => AccessDecision::ALLOWED, 'assignments' => ['a-17']], $decision->forLog());
        $this->assertCount(1, $decision->rejected);
    }

    /** @return array<string, mixed> */
    private static function systemManifest(): array
    {
        $manifest = self::manifest();
        $manifest['abilities']['pupils.purge'] = self::ability(['protection' => 'system', 'category' => 'technical', 'scope_types' => ['organization']]);

        return $manifest;
    }

    /**
     * Manifest mit erhöhtem Schutz (E77): `pupils.read_protected` in der Modulrolle `protected_reader`,
     * `pupils.write_protected` in `protected_editor`.
     *
     * @param  array<string, mixed>  $override  Abweichungen an `pupils.read_protected`
     * @return array<string, mixed>
     */
    private static function elevatedManifest(array $override = []): array
    {
        $manifest = self::manifest();
        $elevated = self::ability(['inheritable' => false, 'delegable' => false, 'protection' => 'privileged', 'elevated' => true, 'label' => 'Felder mit erhöhtem Schutz']);
        $manifest['abilities']['pupils.read_protected'] = [...$elevated, ...$override];
        $manifest['abilities']['pupils.write_protected'] = $elevated;
        $manifest['roles']['protected_reader'] = ['pupils.read_protected'];
        $manifest['roles']['protected_editor'] = ['pupils.write_protected'];

        return $manifest;
    }

    /** E77 d, R16: Ein Recht mit erhöhtem Schutz verlangt die Anmeldung mit zweitem Faktor; frisches Step-up genügt auch. */
    public function test_elevated_needs_a_second_factor(): void
    {
        $entries = [self::entry(), self::entry(role: 'protected_reader')];
        $request = self::request(ability: 'pupils.read_protected');
        $manifest = self::elevatedManifest();
        $this->assertSame([], AccessManifest::problems($manifest));

        $this->assertSame(AccessDecision::SECOND_FACTOR, AccessResolver::decide($manifest, $entries, $request, 'person', false, false)->reason);
        $this->assertTrue(AccessResolver::decide($manifest, $entries, $request, 'person', false, false, true)->allowed);
        $this->assertTrue(AccessResolver::decide($manifest, $entries, $request, 'person', false, true)->allowed);
        $this->assertSame([], AccessResolver::scopes($manifest, $entries, $request, ['class'], 'person', false, false));
        // das Grundrecht selbst bleibt ohne zweiten Faktor erreichbar
        $this->assertTrue(AccessResolver::decide($manifest, $entries, self::request(), 'person', false, false)->allowed);
        // Servicekonten nur, wenn das Manifest sie zulässt; sie haben keinen zweiten Faktor
        $service = self::elevatedManifest(['actors' => ['person', 'service'], 'expiry_required' => true]);
        $service['abilities']['pupils.read']['actors'] = ['person', 'service'];
        $serviceEntries = [self::entry(), self::entry(role: 'protected_reader', until: '2027-01-31T00:00:00Z')];
        $this->assertSame(AccessDecision::ACTOR, AccessResolver::decide($manifest, $entries, $request, 'service', false, false)->reason);
        $this->assertTrue(AccessResolver::decide($service, $serviceEntries, $request, 'service', false, false)->allowed);
    }

    /** E77 h, R21: Erhöhter Schutz wirkt nur dort, wo im selben Geltungsbereich das Grundrecht wirkt; schreiben nur mit lesen. */
    public function test_elevated_needs_its_base_in_the_same_scope(): void
    {
        $manifest = self::elevatedManifest();
        $request = self::request(ability: 'pupils.read_protected');

        $alone = AccessResolver::decide($manifest, [self::entry(role: 'protected_reader')], $request, 'person', false, false, true);
        $this->assertFalse($alone->allowed);
        $this->assertSame(AccessDecision::BASE_MISSING, $alone->reason);
        $this->assertSame([], $alone->paths);

        // Leserecht nur für eine andere Klasse: kein Zugriff auf die Felder der Klasse 3a
        $elsewhere = [self::entry(['class' => 'class-4b']), self::entry(role: 'protected_reader', assignment: 'a-18')];
        $this->assertSame(AccessDecision::BASE_MISSING, AccessResolver::decide($manifest, $elsewhere, $request, 'person', false, false, true)->reason);

        // write_protected braucht read_protected, das wiederum das Leserecht
        $write = self::request(ability: 'pupils.write_protected');
        $this->assertSame(AccessDecision::BASE_MISSING, AccessResolver::decide($manifest, [self::entry(), self::entry(role: 'protected_editor')], $write, 'person', false, false, true)->reason);
        $this->assertTrue(AccessResolver::decide($manifest, [self::entry(), self::entry(role: 'protected_reader'), self::entry(role: 'protected_editor')], $write, 'person', false, false, true)->allowed);
    }

    /** Auch die Übersicht nennt erhöhten Schutz nur, wo im selben Geltungsbereich das Grundrecht wirkt. */
    public function test_rights_name_elevated_only_with_its_base(): void
    {
        $manifest = self::elevatedManifest();
        $rights = fn (ClaimEntry ...$entries): array => array_column(AccessResolver::rights($manifest, array_values($entries), 'person', false), 1);

        $this->assertSame([[]], $rights(self::entry(role: 'protected_reader')));
        $this->assertSame([['pupils.read'], []], $rights(self::entry(['class' => 'class-4b']), self::entry(role: 'protected_reader')));
        $this->assertSame([['pupils.read'], ['pupils.read_protected']], $rights(self::entry(), self::entry(role: 'protected_reader')));
        $this->assertSame([['pupils.read'], []], $rights(self::entry(), self::entry(role: 'protected_editor')));
        $this->assertSame([['pupils.read'], ['pupils.read_protected'], ['pupils.write_protected']], $rights(self::entry(), self::entry(role: 'protected_reader'), self::entry(role: 'protected_editor')));
    }

    /** E77 e, E77 f, R27, E38: nie vererbt; Delegation nur, wenn das Modul sie zulässt, und immer befristet. */
    public function test_elevated_is_never_inherited_and_delegated_only_with_an_end(): void
    {
        $request = self::request(ability: 'pupils.read_protected');
        $inherited = AccessResolver::decide(self::elevatedManifest(), [self::entry(), self::entry(role: 'protected_reader', inherited: true)], $request, 'person', false, false, true);
        $this->assertFalse($inherited->allowed);
        $this->assertSame(AccessDecision::NOT_INHERITABLE, $inherited->rejected[0]['reason']);

        $delegated = [self::entry(), self::entry(role: 'protected_reader', delegated: true)];
        $this->assertSame(AccessDecision::NOT_DELEGABLE, AccessResolver::decide(self::elevatedManifest(), $delegated, $request, 'person', false, false, true)->rejected[0]['reason']);
        $delegable = self::elevatedManifest(['delegable' => true]);
        $this->assertSame(AccessDecision::EXPIRY_REQUIRED, AccessResolver::decide($delegable, $delegated, $request, 'person', false, false, true)->rejected[0]['reason']);
        $limited = [self::entry(), self::entry(role: 'protected_reader', delegated: true, until: '2027-01-31T00:00:00Z')];
        $this->assertTrue(AccessResolver::decide($delegable, $limited, $request, 'person', false, false, true)->allowed);
    }

    /** E77 h, R21, R34: In der Abfrage ist nur sichtbar, was zugleich ein Weg des Grundrechts erreicht. */
    public function test_elevated_query_is_limited_to_the_base(): void
    {
        $manifest = self::elevatedManifest();
        $request = self::request([], 'pupils.read_protected');
        $entries = [self::entry(['class' => 'class-3a']), self::entry(['organization' => self::ORG], 'a-30', 'protected_reader')];

        $paths = AccessResolver::scopePaths($manifest, $entries, $request, ['class'], 'person', false, false, true);
        $this->assertSame([['class' => 'class-3a', 'organization' => self::ORG]], $paths['scopes']);
        $this->assertSame(['a-30', 'a-17'], $paths['assignments']);

        // ohne Grundrecht nichts; widersprüchliche Wege entfallen
        $this->assertSame([], AccessResolver::scopes($manifest, [self::entry(role: 'protected_reader')], $request, ['class'], 'person', false, false, true));
        $this->assertSame([], AccessResolver::scopes($manifest, [self::entry(['class' => 'class-4b']), self::entry(['class' => 'class-3a'], 'a-30', 'protected_reader')], $request, ['class'], 'person', false, false, true));
    }
}
