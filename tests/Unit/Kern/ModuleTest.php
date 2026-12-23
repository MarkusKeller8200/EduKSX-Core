<?php

namespace EduKSX\Core\Tests\Unit\Kern;

use EduKSX\Core\Backup\BackupWriter;
use EduKSX\Core\Module;
use EduKSX\Core\System\SystemOverview;
use EduKSX\Core\Tests\TestCase;
use InvalidArgumentException;

final class ModuleTest extends TestCase
{
    public function test_prefixes_use_module_key(): void
    {
        $this->assertSame('demo', Module::key());
        $this->assertSame('demo_sa_', Module::tokenPrefix('sa'));
        $this->assertSame('demo.term.published', Module::event('term', 'published'));
    }

    public function test_invalid_keys_are_rejected(): void
    {
        foreach (['Glossary', 'time-table', 'a', 'stunden_plan', ''] as $key) {
            try {
                Module::assertValid($key);
                $this->fail("«{$key}» hätte abgelehnt werden müssen.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** #463: `production` und `prod` gelten gleich; im Zweifel gilt Betrieb. */
    public function test_production_is_recognised_in_both_spellings(): void
    {
        foreach (['production' => true, 'prod' => true, 'staging' => false, 'test' => false, 'local' => false] as $name => $expected) {
            $this->app?->detectEnvironment(fn (): string => $name);
            config(['app.env' => $name]);
            $this->assertSame($expected, Module::isProduction(), $name);
            $this->assertSame($expected, SystemOverview::stage() === 'prod', $name);
            $this->assertSame($expected, BackupWriter::stage() === 'prod', $name);
        }
        config(['app.env' => 'prod']);
        $this->assertTrue(Module::isProduction());
        $this->app?->detectEnvironment(fn (): string => 'testing');
        config(['app.env' => 'testing']);
    }
}
