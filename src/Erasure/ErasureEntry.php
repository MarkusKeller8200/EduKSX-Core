<?php

namespace EduKSX\Core\Erasure;

use Carbon\CarbonImmutable;

/**
 * Ein Eintrag im Löschregister (DB-Standard B3 Regel 1): nur Art, ID, Zeitpunkt und Grund – keine Personendaten.
 *
 * @experimental
 */
final class ErasureEntry
{
    public function __construct(
        public readonly string $kind,
        public readonly string $id,
        public readonly CarbonImmutable $at,
        public readonly string $reason,
    ) {}

    /** @return array{kind: string, id: string, at: string, reason: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'id' => $this->id, 'at' => $this->at->utc()->toIso8601ZuluString(), 'reason' => $this->reason];
    }
}
