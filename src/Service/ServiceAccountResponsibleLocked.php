<?php

namespace EduKSX\Core\Service;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Die verantwortliche Person eines Servicekontos ist vorübergehend gesperrt (MX15 b und c, #560). Das Modul meldet es der
 * Rechteverwaltung. Kommt je Sperre einmal zu Beginn und einmal, wenn das Servicekonto deswegen ruht (`$rests`); ruht es
 * sofort, nur einmal. Nie ein Grund, keine Person: Die Meldung an die Rechteverwaltung nennt beides ebenfalls nicht.
 *
 * @experimental
 */
final class ServiceAccountResponsibleLocked
{
    use Dispatchable;

    public function __construct(
        public readonly string $serviceAccountId,
        public readonly ?string $organizationId,
        public readonly bool $rests,
    ) {}
}
