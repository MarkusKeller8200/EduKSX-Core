<?php

// Validierungsmeldungen der Bausteine (#119). Nie den eingegebenen Wert einsetzen, nur das Feld (:attribute).

return [
    'social_security_number' => [
        'format' => 'Le champ :attribute n’est pas un numéro AVS. Attendu : 756.XXXX.XXXX.XX (13 chiffres).',
        'check_digit' => 'Le chiffre de contrôle du numéro AVS dans le champ :attribute est incorrect. Veuillez vérifier le numéro.',
    ],
];
