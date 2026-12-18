<?php

/*
| Nachweis «jede Regel hat einen Test» (docs/KONZEPT-ROLLEN.md R35, #148): Regel → Etappe, in der sie durchgesetzt
| und mit Tests belegt wird. tests/Unit/Access/RegelnachweisTest.php prüft, dass
|   - jede Regel des Konzepts hier steht (eine neue Regel braucht eine Zuordnung),
|   - jede Regel einer Etappe aus `umgesetzt` mindestens einen Test hat, der sie im Kommentar nennt.
| Ist eine Etappe fertig, kommt sie in `umgesetzt`; dann müssen ihre Regeln belegt sein. Eine Regel, die mehrere
| Etappen betrifft, steht bei der ersten, in der der Core sie durchsetzt.
*/

return [
    'umgesetzt' => ['2a', '2b', '2c', '9'],

    'regeln' => [
        // 2a Katalog, Manifest, Claim, Sperrstand, Prüfung (#148, #159)
        'R1' => '2a', 'R5' => '2a', 'R8' => '2a', 'R14' => '2a', 'R16' => '2a', 'R17' => '2a', 'R18' => '2a', 'R19' => '2a',
        'R20' => '2a', 'R21' => '2a', 'R22' => '2a', 'R27' => '2a', 'R30' => '2a', 'R33' => '2a', 'R34' => '2a', 'R35' => '2a',
        'R38' => '2a', 'R44' => '2a', 'R45' => '2a',

        // 2b lokale Zuweisungen, Vergabe, Sperren (#156)
        'R3' => '2b', 'R6' => '2b', 'R7' => '2b', 'R9' => '2b', 'R12' => '2b', 'R25' => '2b', 'R26' => '2b', 'R32' => '2b',
        'R36' => '2b', 'R37' => '2b',

        // 2c anpassbare Zuordnung, Veröffentlichung, Audit (#157)
        'R2' => '2c', 'R4' => '2c', 'R10' => '2c', 'R11' => '2c', 'R15' => '2c', 'R28' => '2c', 'R29' => '2c', 'R31' => '2c',
        'R39' => '2c', 'R40' => '2c', 'R43' => '2c',

        // 4 Externe Schulgemeinden (Ident #37), 5 Zugang ohne Konto (#149), 6 Module umstellen (Registry #322)
        'R42' => '4', 'R13' => '5', 'R41' => '6',

        // 9 Lebenszyklus und Funktionstrennung (#153)
        'R23' => '9', 'R24' => '9',
    ],
];
