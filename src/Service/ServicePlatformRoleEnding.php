<?php

namespace EduKSX\Core\Service;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Die lokale Plattformrolle eines Servicekontos ruht mit dem Anschluss an Ident, und seine bisherigen Tokens werden dann
 * widerrufen (Architektur KONZEPT-ROLLEN §8p PE6; #563). Das Modul meldet es der verantwortlichen Person, damit sie dem Dienst
 * rechtzeitig ein Token von Ident gibt. Kommt einmal je Anschluss, mindestens 14 Tage vorher. Nur IDs, keine Namen.
 *
 * @experimental
 */
final class ServicePlatformRoleEnding
{
    use Dispatchable;

    /** @param  string  $until  spätestens dann enden die Tokens (`Y-m-d\TH:i:s\Z`); ein Wechsel des Anmeldemodus kann früher sein */
    public function __construct(
        public readonly string $serviceAccountId,
        public readonly ?string $organizationId,
        public readonly string $until,
    ) {}
}
