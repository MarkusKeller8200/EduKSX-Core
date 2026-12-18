<?php

// Anmeldung (KONZEPT-ANMELDUNG §3): Texte bleiben generisch und verraten nicht, ob ein Konto existiert.

return [
    'domain_not_allowed' => 'Questo dominio e-mail non è consentito. Consentiti: :domains.',
    'password_blocked' => "Questa password è troppo comune. Sceglierne un'altra.",
    'session_expired' => "La sessione è scaduta. Effettuare di nuovo l'accesso.",
    'step_up_required' => "Confermare questa azione con il codice dell'app di autenticazione e poi ripeterla.",
    'step_up_title' => "Confermare l'azione",
    'step_up_hint' => "Inserire il codice dell'app di autenticazione. La conferma vale :minutes minuti.",
    'step_up_code' => 'Codice',
    'step_up_submit' => 'Confermare',
    'step_up_wrong_code' => 'Il codice non è corretto.',
    'step_up_locked' => 'Troppi tentativi. Riprovare tra :seconds secondi.',
    'step_up_confirmed' => "Confermato. Ora è possibile eseguire l'azione.",
    'federation_failed' => 'L\'accesso tramite il fornitore non è riuscito. Riprovare o accedere in un altro modo.',
];
