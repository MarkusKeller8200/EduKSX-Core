<?php

namespace EduKSX\Core\Tests\Vertrag\Platform;

use EduKSX\Core\Platform\ModuleList;
use EduKSX\Core\Spec\Schemas;
use EduKSX\Core\System\SystemCheck;
use EduKSX\Core\System\SystemChecks;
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
        $this->assertCount(6, ModuleList::problems());
    }

    /** #522: Die Umgebung setzt die Liste; gesetzt gilt nur sie. */
    public function test_environment_replaces_the_configured_list(): void
    {
        $this->configure([['module' => 'registry', 'name' => 'Registry', 'url' => 'https://registry.example.ch']]);
        config(['eduksx.modules_env' => '[{"module":"glossary","name":"Glossary","url":"https://glossary.example.ch"},{"module":"ai","name":"KI","url":"http://localhost:8080/start"}]']);

        $this->assertSame(['glossary', 'ai'], array_column(ModuleList::build(), 'module'));
        $this->assertSame([], ModuleList::problems());

        foreach ([null, '', '  '] as $unset) {
            config(['eduksx.modules_env' => $unset]);
            $this->assertSame(['registry'], array_column(ModuleList::build(), 'module'));
        }
    }

    /** #522: Ungültiges fällt weg und wird der Administration gemeldet; die Anwendung läuft weiter. */
    public function test_invalid_environment_is_reported(): void
    {
        config(['eduksx.system.checks' => ['modules']]);
        $this->assertSame([], SystemChecks::run());

        foreach (['kein json', '{"module":"glossary"}', '"text"', '7'] as $broken) {
            config(['eduksx.modules_env' => $broken]);
            $this->assertSame([], ModuleList::build(), $broken);
            $this->assertStringStartsWith('EDUKSX_MODULES: kein gültiges JSON', ModuleList::problems()[0], $broken);
        }

        config(['eduksx.modules_env' => '[{"module":"glossary","name":"Glossary","url":"https://glossary.example.ch"},{"module":"time","name":"Zeit","url":"http://time.example.ch"},"text"]']);
        $this->assertSame(['glossary'], array_column(ModuleList::build(), 'module'));
        $checks = SystemChecks::run();
        $this->assertSame([SystemCheck::WARNING, SystemCheck::WARNING], array_column($checks, 'status'));
        $this->assertSame('EDUKSX_MODULES.1: url muss eine https-Adresse sein (http nur für localhost)', $checks[0]->hint);
    }

    /** #522: http nur für genau `localhost`, nie für die Liste aus Ident. */
    public function test_http_only_for_localhost(): void
    {
        $entry = fn (string $url): array => [['module' => 'demo', 'name' => 'Demo', 'url' => $url]];
        foreach (['http://localhost', 'http://localhost:8000/x', 'https://demo.example.ch'] as $url) {
            $this->configure($entry($url));
            $this->assertCount(1, ModuleList::build(), $url);
        }
        foreach (['http://localhost.example.ch', 'http://localhost@example.ch', 'http://127.0.0.1', 'https://user:pass@example.ch', 'ftp://localhost', '//localhost'] as $url) {
            $this->configure($entry($url));
            $this->assertSame([], ModuleList::build(), $url);
        }
        $this->assertSame([], ModuleList::sanitize($entry('http://localhost')));
    }

    public function test_roles_and_other_fields_are_not_passed_on(): void
    {
        $this->configure([['module' => 'glossary', 'name' => 'Glossary', 'url' => 'https://glossary.example.ch', 'roles' => ['admin'], 'user' => 'x']]);

        $this->assertSame(['module', 'name', 'url'], array_keys(ModuleList::build()[0]));
    }
}
