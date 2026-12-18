<?php

namespace EduKSX\Core\Access;

use Carbon\CarbonImmutable;

/**
 * Laufende Sitzung eines Zugangs ohne Konto ({@see GuestAccess}). `id` ist die Sitzungs-ID, die als `sid` im Claim
 * eines Gastes steht (E56); `functionRole` und `scopes` sind die Rechtegrundlage wie bei einer Zuweisung (E38).
 *
 * @experimental
 */
final readonly class GuestSession
{
    /** @param  array<string, string>  $scopes  Typ → ID */
    public function __construct(
        public string $id,
        public string $accessId,
        public string $organizationId,
        public string $purpose,
        public ?string $functionRole,
        public array $scopes,
        public CarbonImmutable $startedAt,
        public CarbonImmutable $expiresAt,
    ) {}
}
