<?php

// Validierungsmeldungen der Bausteine (#119). Nie den eingegebenen Wert einsetzen, nur das Feld (:attribute).

return [
    'social_security_number' => [
        'format' => 'Il campo :attribute non è un numero AVS. Atteso: 756.XXXX.XXXX.XX (13 cifre).',
        'check_digit' => 'La cifra di controllo del numero AVS nel campo :attribute non è corretta. Verificare il numero.',
    ],
];
