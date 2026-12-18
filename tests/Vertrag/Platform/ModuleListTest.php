<?php

namespace EduKSX\Core\Tests\Vertrag\Platform;

use EduKSX\Core\Platform\ModuleList;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\Tests\TestCase;

/** Modulliste für die Kopfzeile, Stufe 1 aus der Konfiguration (Plattform S7, #185). */
final class ModuleListTest extends TestCase
{
    /** @param  list<mixed>  $modules */
    private function configure(array $modules): void
    {
        config(['eduksx.modules' => $modules]);
    }

    public function test_empty_without_configuration(): void
    {
        $this->configure([]);

        $this->assertSame([], ModuleList::build());
        $this->assertSame([], ModuleList::forSwitcher());
        $this->assertSame([], ModuleList::problems());
    }

    public function test_sorted_by_name_and_valid_against_schema(): void
    {
        $this->configure([
            ['module' => 'registry', 'name' => 'Registry', 'url' => 'https://registry.example.ch', 'icon' => 'https://registry.example.ch/icon.svg'],
            ['module' => 'glossary', 'name' => 'glossary', 'url' => 'https://glossary.example.ch'],
        ]);

        $list = ModuleList::build();

        $this->assertSame(['glossary', 'registry'], array_column($list, 'module'));
        $this->assertArrayNotHasKey('icon', $list[0]);
        $this->assertSame([], Schemas::errors('me-modules', [
            'organization' => '018f0000-0000-7000-8000-000000000001',
            'modules' => $list,
        ]));
    }

    public function test_switcher_uses_key_instead_of_module(): void
    {
        $this->configure([['module' => 'glossary', 'name' => 'Glossary', 'url' => 'https://glossary.example.ch', 'icon' => 'https://glossary.example.ch/i.svg']]);

        $this->assertSame(
            [['key' => 'glossary', 'name' => 'Glossary', 'url' => 'https://glossary.example.ch', 'icon' => 'https://glossary.example.ch/i.svg']],
            ModuleList::forSwitcher(),
        );
    }

    public function test_invalid_and_duplicate_entries_are_dropped_and_reported(): void
    {
        $this->configure([
            ['module' => 'glossary', 'name' => 'Glossary', 'url' => 'https://glossary.example.ch'],
            ['module' => 'glossary', 'name' => 'Doppelt', 'url' => 'https://other.example.ch'],
            ['module' => 'Bad Key', 'name' => 'X', 'url' => 'https://x.example.ch'],
            ['module' => 'plain', 'name' => 'Ohne https', 'url' => 'http://plain.example.ch'],
            ['module' => 'noname', 'name' => '', 'url' => 'https://noname.example.ch'],
            ['module' => 'icons', 'name' => 'Symbol', 'url' => 'https://icons.example.ch', 'icon' => 'javascript:alert(1)'],
            'kein Eintrag',
        ]);

        $this->assertSame(['glossary'], array_column(ModuleList::build(), 'module'));
        $this->assertCount(5, ModuleList::problems());
    }

    public function test_roles_and_other_fields_are_not_passed_on(): void
    {
        $this->configure([['module' => 'glossary', 'name' => 'Glossary', 'url' => 'https://glossary.example.ch', 'roles' => ['admin'], 'user' => 'x']]);

        $this->assertSame(['module', 'name', 'url'], array_keys(ModuleList::build()[0]));
    }
}
