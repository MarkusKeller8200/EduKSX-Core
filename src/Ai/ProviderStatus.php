<?php

namespace EduKSX\Core\Ai;

use RuntimeException;

/**
 * HTTP-Status eines Anbieters, ohne dessen Fehlertext.
 *
 * @internal für {@see ModelCall}
 */
final class ProviderStatus extends RuntimeException
{
    public function __construct(public readonly int $status)
    {
        parent::__construct('Anbieter antwortet mit Status '.$status);
    }
}
