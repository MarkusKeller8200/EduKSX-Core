<?php

/**
 * Gewollte Brüche an stabilen Klassen seit dem letzten Release (#164, `php bin/schnittstelle.php check`).
 *
 * Schlüssel: Klasse (`EduKSX\Core\Data\Actor`) oder Mitglied (`EduKSX\Core\Data\Actor::system()`,
 * `…::NAME`, `…::$feld`, `…::case Wert`). Wert: Begründung mit Issue. Jeder Eintrag gehört zusätzlich als
 * «Übernahme nötig» in den CHANGELOG. Nach dem Release wird die Liste geleert.
 *
 * @return array<string, string>
 */
return [
    'EduKSX\\Core\\Security\\SecurityLog::step()' => 'Neue optionale Angabe $erasable am Ende (leerbare Angabe, DB-Standard A7a Regel 10, #372); bestehende Aufrufe laufen unverändert.',
    'EduKSX\\Core\\Auth\\LoginThrottle::hit()' => 'Neue optionale Angabe $accountId am Ende (Mail an die Person und Eintrag bei der Kontosperre, #385); bestehende Aufrufe laufen unverändert.',
    'EduKSX\\Core\\Data\\Masking::array()' => 'Neue optionale Angabe $exceptionText am Ende (Text von Ausnahmen nur bei befristetem Debug, #649); bestehende Aufrufe laufen unverändert.',
];
