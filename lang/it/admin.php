<?php

// Gemeinsame Administrationsseiten (Architektur KONZEPT-ADMINSEITEN, #600).

return [
    'groups' => [
        'administration' => 'Amministrazione',
        'system' => 'Sistema',
        'developer' => 'Sviluppo',
    ],
    'access' => 'Autorizzazioni e ruoli',
    'pages' => [
        'access' => 'Accesso per pagina',
        'sitemap' => 'Mappa del sito',
        'accounts' => 'Utenti e account',
        'role_requests' => 'Richieste di ruolo',
        'service_accounts' => 'Account di servizio',
        'settings' => 'Impostazioni',
        'system' => 'Stato del sistema',
        'backups' => 'Backup',
        'mail' => 'E-mail',
        'security_log' => 'Registro di sicurezza',
        'queue' => 'Coda',
        'environment' => 'Variabili d\'ambiente',
        'schema' => 'Schema della banca dati',
        'api' => 'API',
        'runtime' => 'Esecuzione',
    ],
    'role_request_reasons' => [
        'deputy' => 'Supplenza',
        'new_function' => 'Nuova funzione',
        'entry' => 'Entrata in servizio',
        'handover' => 'Assunzione di un compito',
        'temporary' => 'Compito temporaneo',
    ],
    'not_possible' => 'Questo passaggio non è possibile qui.',
    'reason_missing' => 'Scegliere un motivo dall\'elenco.',
    'done' => 'Eseguito.',
    'mail_test_hint' => 'Utilizzare solo indirizzi propri o concordati. Il testo dell\'e-mail di prova è fisso.',
    'mail_test_limit' => 'Troppe e-mail di prova. Riprovare più tardi.',
    'job_not_repeatable' => 'Questa operazione non può essere ripetuta.',
    'job_protected' => 'Questa operazione non può essere scartata: elimina o blocca qualcosa e deve concludersi.',
    'job_gone' => 'Questa operazione non esiste più.',
];
