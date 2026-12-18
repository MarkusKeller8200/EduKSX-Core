<?php

namespace EduKSX\Core\Backup;

use Carbon\CarbonImmutable;

/**
 * Eine Sicherung in der Liste (KONZEPT-DATENSICHERUNG §2, SI7, SI8; #277): Datum, Grösse, Herkunft und Zustand. Nach
 * aussen ({@see toPublicArray()}) nie mit Dateiname oder Pfad.
 *
 * @experimental
 */
final class BackupEntry
{
    /** Herkunft: Baustein des Core bzw. Ordner des Betriebs (nur lesend). */
    public const CORE = 'core';

    public const OPERATION = 'operation';

    /** Zustand: vorhanden, versandt (#280), gelöscht (Manifest bleibt 1 Jahr, SI14), leer (Datei des Betriebs mit 0 Byte). */
    public const PRESENT = 'present';

    public const SENT = 'sent';

    public const DELETED = 'deleted';

    public const EMPTY = 'empty';

    public function __construct(
        public readonly ?string $id,
        public readonly CarbonImmutable $createdAt,
        public readonly int $size,
        public readonly string $origin,
        public readonly string $state,
        public readonly ?string $trigger = null,
        public readonly ?CarbonImmutable $expiresAt = null,
    ) {}

    /** @return array{id: string|null, created_at: string, size: int, origin: string, state: string, trigger: string|null, expires_at: string|null} */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'created_at' => $this->createdAt->utc()->toIso8601ZuluString(),
            'size' => $this->size,
            'origin' => $this->origin,
            'state' => $this->state,
            'trigger' => $this->trigger,
            'expires_at' => $this->expiresAt?->utc()->toIso8601ZuluString(),
        ];
    }
}
