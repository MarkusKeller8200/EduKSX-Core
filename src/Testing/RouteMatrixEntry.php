<?php

namespace EduKSX\Core\Testing;

use Closure;

/**
 * Eine Zeile der {@see RouteMatrix}.
 *
 * @internal
 */
final readonly class RouteMatrixEntry
{
    /**
     * @param  list<string>  $tooLow
     * @param  list<string>  $foreign
     * @param  Closure(): array<string, mixed>|null  $parameters
     * @param  Closure(): array<string, mixed>|null  $data
     * @param  Closure(): mixed|null  $unchanged
     */
    public function __construct(
        public bool $public,
        public string $as = '',
        public array $tooLow = [],
        public array $foreign = [],
        public ?Closure $parameters = null,
        public ?Closure $data = null,
        public bool $json = false,
        public ?Closure $unchanged = null,
    ) {}
}
