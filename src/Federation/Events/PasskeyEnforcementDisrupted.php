<?php

namespace EduKSX\Core\Federation\Events;

/**
 * Anmeldungen über Ident sind gestört (KONZEPT-ANMELDUNG §3d PM3, PM7; #396): Bei eingeschalteter Durchsetzung fehlt das
 * Merkmal im ID-Token (`claim_missing`), oder die Anerkennung des Faktors ist ausgeschaltet (`recognition_off`).
 * Ausgelöst höchstens einmal je Stunde, sobald die Schwelle erreicht ist. Pflicht des Moduls: Meldung an die
 * Funktionsadresse des Betriebs. Ohne Angabe zu Konten.
 *
 * @experimental
 */
final class PasskeyEnforcementDisrupted
{
    public function __construct(public readonly string $provider, public readonly string $reason, public readonly int $count) {}
}
