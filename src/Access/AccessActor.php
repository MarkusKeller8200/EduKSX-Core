<?php

namespace EduKSX\Core\Access;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Wer handelt in welcher Organisation (GV1)? Beides kommt aus der Anmeldung, nie aus einer Eingabe der Seite.
 *
 * @experimental
 */
final readonly class AccessActor
{
    public string $organizationId;

    /** @param  string  $account  Stabile Referenz des Kontos: kein Name, keine Adresse, nicht das System */
    public function __construct(string $organizationId, public string $account)
    {
        if (! Str::isUuid($organizationId)) {
            throw new InvalidArgumentException('Die Organisation fehlt.');
        }
        if ($account === '' || $account === 'system' || strlen($account) > 255 || preg_match('/[@\s]/', $account) === 1
            || (Str::isUuid($account) && $account !== strtolower($account))) {
            throw new InvalidArgumentException('Das handelnde Konto braucht eine stabile Referenz ohne Leerzeichen und ohne «@».');
        }
        $this->organizationId = strtolower($organizationId);
    }
}
