<?php

namespace EduKSX\Core\Federation;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * Optionale Ergänzung zum `AccountResolver` (#415): Was das Modul zusätzlich beendet, wenn der Anbieter eine Abmeldung
 * meldet. Die Sitzung selbst beendet Core ({@see FederatedSessions}); nötig ist diese Ergänzung nur für eigene Spuren
 * ausserhalb der Sitzung, z. B. «Angemeldet bleiben», eigene Sitzungstabellen oder offene Verbindungen.
 *
 * @experimental
 */
interface EndsFederatedSessions
{
    /**
     * Diese eine Sitzung endet: Aufruf bei ihrer nächsten Anfrage, noch vor dem Abmelden im Guard.
     */
    public function endingSession(Request $request, Authenticatable $account): void;

    /**
     * Der Anbieter meldet das Konto überall ab (Token ohne `sid`): Aufruf sofort beim Eingang, ohne Anfrage der Person.
     * Idempotent halten. Wirft die Methode, gilt die Abmeldung als gescheitert, und der Anbieter erhält 400.
     */
    public function endingAllSessions(string $accountId): void;
}
