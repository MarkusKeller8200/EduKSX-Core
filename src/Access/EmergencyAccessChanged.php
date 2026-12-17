<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Ereignis zum Notfallzugriff (#66): `started`, `ended`, `expired`. Das Modul meldet damit den Admins der Organisation
 * (Entscheid 06.12.2026); Mails gehören dem Modul. `reason` nur bei started/ended, maskiert im Sicherheitsprotokoll.
 *
 * @experimental
 */
final class EmergencyAccessChanged
{
    use Dispatchable;

    public function __construct(
        public readonly string $userId,
        public readonly string $organizationId,
        public readonly string $kind,
        public readonly ?CarbonImmutable $until,
        public readonly ?string $reason,
    ) {}
}
