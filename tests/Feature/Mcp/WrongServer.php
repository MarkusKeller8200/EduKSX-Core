<?php

namespace EduKSX\Core\Tests\Feature\Mcp;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Tool;

/** Server mit einem Werkzeug, das nicht von ReadTool erbt. */
final class WrongServer extends Server
{
    protected array $tools = [DemoTool::class, Tool::class];
}
