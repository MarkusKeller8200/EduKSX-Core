<?php

namespace EduKSX\Core\Tests\Feature\Mcp;

use EduKSX\Core\Mcp\UntrustedContent;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Demo')]
#[Version('1.0.0')]
#[Instructions('Begriffe des Testmoduls. '.UntrustedContent::RULE)]
final class DemoServer extends Server
{
    protected array $tools = [DemoTool::class, ScopedTool::class];
}
