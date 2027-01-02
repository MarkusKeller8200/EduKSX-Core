<?php

namespace EduKSX\Core\Tests\Fixtures\Admin;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class DeleteThing implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $thing = '') {}

    public function handle(): void {}
}
