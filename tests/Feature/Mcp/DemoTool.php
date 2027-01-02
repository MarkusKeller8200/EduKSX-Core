<?php

namespace EduKSX\Core\Tests\Feature\Mcp;

use Closure;
use EduKSX\Core\Data\DataClass;
use EduKSX\Core\Mcp\ReadTool;
use Laravel\Mcp\Request;

/** Werkzeug eines Testmoduls, je Test eingestellt. */
class DemoTool extends ReadTool
{
    protected string $name = 'demo_list_terms';

    /** @var list<DataClass> */
    public static array $classes = [DataClass::Public];

    public static ?string $toolName = null;

    /** @var (Closure(Request): array<array-key, mixed>)|null */
    public static ?Closure $read = null;

    public function name(): string
    {
        return static::$toolName ?? parent::name();
    }

    public function dataClasses(): array
    {
        return static::$classes;
    }

    protected function read(Request $request): array
    {
        return self::$read !== null ? (self::$read)($request) : ['q' => $request->get('q'), 'organization' => $this->caller()?->organizationId];
    }
}
