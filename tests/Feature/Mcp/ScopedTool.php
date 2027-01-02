<?php

namespace EduKSX\Core\Tests\Feature\Mcp;

/** Werkzeug mit Scope. */
final class ScopedTool extends DemoTool
{
    protected string $name = 'demo_list_drafts';

    public static string $needs = 'demo:terms.read';

    public function name(): string
    {
        return $this->name;
    }

    public function scope(): string
    {
        return self::$needs;
    }
}
