<?php

namespace EduKSX\Core\Tests\Feature\Disclosure;

use EduKSX\Core\Access\Assignment;
use EduKSX\Core\Disclosure\CoreSections;
use EduKSX\Core\Disclosure\DisclosureSection;
use EduKSX\Core\Disclosure\PersonalData;
use EduKSX\Core\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Auskunft über alle Tabellen des Core (#658): alles über die Person und nichts von anderen. Alle Daten erfunden. */
final class CoreSectionsTest extends TestCase
{
    use RefreshDatabase;

    private const ME = '0f1e2d3c-0000-4000-8000-0000000000c1';

    private const OTHER = '0f1e2d3c-0000-4000-8000-0000000000c2';

    private const A = '0f1e2d3c-0000-4000-8000-00000000000a';

    private const B = '0f1e2d3c-0000-4000-8000-00000000000b';

    private int $number = 0;

    protected function defineDatabaseMigrations(): void
    {
        foreach (glob(__DIR__.'/../../../database/migrations/*', GLOB_ONLYDIR) ?: [] as $group) {
            $this->loadMigrationsFrom($group);
        }
    }

    protected function tearDown(): void
    {
        PersonalData::reset();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['eduksx.disclosure.assessed_on' => '2026-12-31']);
    }

    public function test_every_core_table_with_personal_reference_is_covered(): void
    {
        $tables = array_column(Schema::getTables(), 'name');

        $this->assertSame([], PersonalData::problems($tables));
        foreach ([...array_column(CoreSections::all(), 'table'), ...array_keys(CoreSections::exempt())] as $table) {
            $this->assertContains($table, $tables, 'Abschnitt oder Ausnahme ohne Tabelle');
        }
    }

    public function test_contains_everything_about_the_person_and_nothing_about_others(): void
    {
        $this->withoutConstraints();
        foreach (CoreSections::all() as $section) {
            $this->row($section, self::ME, self::A, 'ich');
            $this->row($section, self::OTHER, self::B, 'fremd');
        }
        $export = PersonalData::forPerson(new GenericUser(['id' => self::ME]));
        $sections = array_column($export['sections'], null, 'key');

        foreach (CoreSections::all() as $key => $section) {
            $this->assertNotSame([], $sections[$key]['rows'], "«{$key}» fehlt");
            foreach ($sections[$key]['rows'] as $row) {
                $this->assertSame([], array_diff(array_keys($row), $section->visible(false)), $key);
            }
            $omitted = array_column($sections[$key]['omitted'], 'field');
            $this->assertSame(array_keys($section->missing(false)), $omitted);
            $this->assertSame([], array_intersect(array_keys($section->concealed), [...$omitted, ...array_keys($sections[$key]['fields'])]), $key);
        }
        $json = (string) json_encode($export, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(self::OTHER, $json);
        $this->assertStringNotContainsString('fremd', $json);
        $this->assertStringContainsString(PersonalData::OTHER, $json);

        $this->assertSame(['class' => 'ich', 'pupil' => '*'], ['class' => substr((string) $sections['role_assignments']['rows'][0]['scopes']['class'], 0, 3)] + $sections['role_assignments']['rows'][0]['scopes']);
        $this->assertSame(['approved_by_id'], $sections['changes_about']['rows'][0]['changes']);

        // Ist offen, wem das Konto gehört, kann die Identität die einer anderen Person sein (VK11)
        DB::table('identity_link_blocks')->where('account_id', self::ME)->update(['unclear_since' => '2026-12-31 08:00:00']);
        $export = PersonalData::forPerson(new GenericUser(['id' => self::ME]));
        $this->assertSame([], $export['sections']);
        $this->assertStringContainsString('offen, wem dieses Konto gehört', $export['hints'][0]);
        PersonalData::authorizeUsing(fn (): bool => true);
        $export = PersonalData::forAdministration(self::A, self::ME, new GenericUser(['id' => self::OTHER]), 'AUS-2027-0007');
        $this->assertSame([], array_column($export['sections'], null, 'key')['identities']['rows']);
        $this->assertStringContainsString('mehreren Identitäten', implode(' ', $export['hints']));
    }

    public function test_administration_sees_only_its_organization(): void
    {
        $this->withoutConstraints();
        foreach (CoreSections::all() as $section) {
            $this->row($section, self::ME, self::A, 'ich');
            $this->row($section, self::ME, self::B, 'woanders');
        }
        PersonalData::authorizeUsing(fn (): bool => true);
        $export = PersonalData::forAdministration(self::A, self::ME, new GenericUser(['id' => self::OTHER]), 'AUS-2027-0007');

        foreach ($export['sections'] as $section) {
            foreach ($section['rows'] as $row) {
                $this->assertContains($row['organization_id'] ?? self::A, [self::A], $section['key']);
            }
        }
        $sections = array_column($export['sections'], null, 'key');
        $this->assertArrayNotHasKey('platform_roles', $sections);
        $this->assertContains('Plattformrollen', array_column($export['not_included'], 'label'));
        $this->assertSame([], $sections['sign_in_environments']['rows']);
        $this->assertArrayNotHasKey('last_used_on', $sections['passkeys']['rows'][0]);
        $this->assertSame(['linked_at'], array_keys($sections['identities']['rows'][0]));   // der Anbieter verriete die andere Schule
    }

    /** Die Zeilen sind aus Platzhaltern gebaut; Wertelisten und Fremdschlüssel gälten sonst dagegen. */
    private function withoutConstraints(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('pragma ignore_check_constraints = on');
            DB::statement('pragma foreign_keys = off');

            return;
        }
        foreach (DB::select("select conrelid::regclass::text as t, conname as c from pg_constraint where contype in ('c', 'f') and connamespace = current_schema()::regnamespace") as $constraint) {
            DB::statement("alter table {$constraint->t} drop constraint if exists \"{$constraint->c}\"");
        }
    }

    private function row(DisclosureSection $section, string $account, string $organization, string $marker): void
    {
        $marker .= ++$this->number;
        $row = [];
        $fixed = ['organization_id' => $organization];
        if ($section->key === 'role_assignments') {
            $fixed['scopes'] = (string) json_encode(['class' => $marker, 'pupil' => self::OTHER]);
        }
        foreach ($section->person === [] ? ['account_id', 'subject', 'entry_id'] : $section->person as $column) {
            $fixed[$column] = $account;
        }
        if ($section->key === 'identities') {
            $fixed['subject'] = $marker.'-sub';
        }
        if (in_array($section->table, ['access_assignments', 'access_platform_assignments'], true)) {
            $fixed['actor'] = Assignment::PERSON;
        }
        if ($section->key === 'changes_about') {
            $fixed = ['subject_id' => $account, 'changes' => (string) json_encode(['approved_by_id' => ['old' => null, 'new' => self::OTHER]])] + $fixed;
        }
        if ($section->key === 'identity_blocks') {
            $fixed['unclear_since'] = null;   // sonst wäre offen, wem das Konto gehört
        }
        if ($section->key === 'account_locks') {
            $fixed['kind'] = 'account';
        }
        foreach (Schema::getColumns($section->table) as $column) {
            $name = $column['name'];
            $type = strtolower($column['type_name']);
            if ($column['auto_increment'] || ($column['generation'] ?? null) !== null) {
                continue;
            }
            $value = match (true) {
                array_key_exists($name, $fixed) => $fixed[$name],
                // in der eigenen Zeile steht an jeder Stelle für eine andere Person diese andere Person
                $name !== 'id' && preg_match(PersonalData::REFERENCE.'', $name) === 1, in_array($name, ['target_id', 'released_to_id', 'substitute_for', 'responsible_proposed_id'], true) => self::OTHER,
                $type === 'uuid' || $name === 'id' && ! str_contains($type, 'int') => (string) Str::uuid7(),
                str_ends_with($name, '_ids') => json_encode([self::OTHER]),
                str_contains($type, 'json') => json_encode([$marker]),
                str_contains($type, 'bool') => true,
                str_contains($type, 'int') => random_int(1, 999),
                $type === 'date' => '2026-12-31',
                str_contains($type, 'time') => '2026-12-31 08:00:00',
                str_ends_with($name, '_at') || str_ends_with($name, '_on') => '2026-12-31 08:00:00',
                default => $marker.'-'.$name,
            };
            if (is_string($value) && preg_match('/\((\d+)\)/', $column['type'], $length) === 1 && ! str_contains($type, 'time')) {
                $value = substr($value, 0, (int) $length[1]);
            }
            $row[$name] = $value;
        }
        DB::table($section->table)->insertOrIgnore($row);   // manche Tabellen führen je Konto nur eine Zeile
    }
}
