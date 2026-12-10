<?php

// Validierungsmeldungen der Bausteine (#119). Nie den eingegebenen Wert einsetzen, nur das Feld (:attribute).

return [
    'social_security_number' => [
        'format' => 'The :attribute field is not an AHV number. Expected: 756.XXXX.XXXX.XX (13 digits).',
        'check_digit' => 'The check digit of the AHV number in the :attribute field is wrong. Please check the number.',
    ],
];
