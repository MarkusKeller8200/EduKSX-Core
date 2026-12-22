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
    'session_ended_by_provider' => 'Il servizio di accesso ha chiuso la sessione. Accedere di nuovo.',
    'federation_step_up_failed' => 'La conferma tramite il fornitore non è riuscita. Confermare con il proprio secondo fattore.',
    'federation_link_title' => 'Collegare l\'account',
    'federation_link_hint' => 'Accedete per la prima volta tramite questo fornitore. Confermate una sola volta con l\'accesso abituale quale account vi appartiene.',
    'federation_link_dormant' => 'Collegando il conto, i ruoli che avete localmente in questo modulo vengono sospesi. In seguito valgono i ruoli dell’accesso tramite EduKSX-Ident.',
    'federation_link_login' => 'Accesso abituale (indirizzo e-mail o nome utente)',
    'federation_link_password' => 'Password abituale',
    'federation_link_code' => 'Codice dell\'app di autenticazione',
    'federation_link_code_hint' => 'Necessario solo se l\'account ha diritti di amministrazione.',
    'federation_link_submit' => 'Confermare e collegare',
    'federation_link_failed' => 'I dati non corrispondono. Verificare e riprovare.',
    'passkey_failed' => 'L’accesso con la passkey non è riuscito. Riprovare o accedere in un altro modo.',
    'passkey_label_hint' => 'Nome breve del dispositivo, p. es. «Portatile» (al massimo 40 caratteri). Niente nomi né altri dati personali.',
    'passkey_biometrics_hint' => 'L’impronta o il volto vengono verificati solo sul suo dispositivo; l’applicazione non riceve dati biometrici. Le passkey sincronizzate sono conservate dal fornitore del dispositivo (p. es. Apple, Google o Microsoft).',
    'passkey_last_factor' => 'L’ultimo fattore non può essere rimosso. Configurarne prima un altro.',
];
