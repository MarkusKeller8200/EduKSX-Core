<?php

namespace EduKSX\Core\Federation\Events;

use EduKSX\Core\Federation\EmergencyAccounts;

/**
 * Anmeldung eines Notfallkontos im Modus `federated` oder `mixed` (KONZEPT-ANMELDUNG §2): das Modul meldet sie den
 * Verantwortlichen, ausser es führt seine Notfallkonten über den Core ({@see EmergencyAccounts}): Dann meldet der
 * Core. Nur die interne Konto-ID.
 *
 * @experimental
 */
final class BreakGlassLogin
{
    public function __construct(public readonly string $accountId) {}
}
