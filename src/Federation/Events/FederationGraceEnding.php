<?php

namespace EduKSX\Core\Federation\Events;

use Carbon\CarbonImmutable;

/**
 * Die Übergangsfrist endet in 7 Tagen (Entscheid 18.12.2026): das Modul erinnert die Personen mit nicht verknüpftem
 * Konto. Nur interne IDs.
 *
 * @experimental
 */
final class FederationGraceEnding
{
    /** @param  list<string>  $accountIds */
    public function __construct(public readonly CarbonImmutable $endsAt, public readonly array $accountIds) {}
}
