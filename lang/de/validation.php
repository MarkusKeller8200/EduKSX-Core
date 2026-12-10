<?php

// Validierungsmeldungen der Bausteine (#119). Nie den eingegebenen Wert einsetzen, nur das Feld (:attribute).

return [
    'social_security_number' => [
        'format' => 'Das Feld :attribute ist keine AHV-Nummer. Erwartet: 756.XXXX.XXXX.XX (13 Ziffern).',
        'check_digit' => 'Die Prüfziffer der AHV-Nummer im Feld :attribute stimmt nicht. Bitte die Nummer kontrollieren.',
    ],
];
