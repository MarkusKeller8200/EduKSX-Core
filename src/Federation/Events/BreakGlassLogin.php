<?php

namespace EduKSX\Core\Federation\Events;

/**
 * Anmeldung eines Notfallkontos im Modus `federated` oder `mixed` (KONZEPT-ANMELDUNG §2): das Modul meldet sie den
 * Verantwortlichen. Nur die interne Konto-ID.
 *
 * @experimental
 */
final class BreakGlassLogin
{
    public function __construct(public readonly string $accountId) {}
}
