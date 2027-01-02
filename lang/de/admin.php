<?php

// Gemeinsame Administrationsseiten (Architektur KONZEPT-ADMINSEITEN, #600).

return [
    'groups' => [
        'administration' => 'Administration',
        'system' => 'System',
        'developer' => 'Entwickler',
    ],
    'access' => 'Berechtigungen und Rollen',
    'pages' => [
        'access' => 'Zugriff je Seite',
        'sitemap' => 'Sitemap',
        'accounts' => 'Benutzer und Konten',
        'role_requests' => 'Rollenanträge',
        'service_accounts' => 'Servicekonten',
        'settings' => 'Einstellungen',
        'system' => 'Systemzustand',
        'backups' => 'Sicherungen',
        'mail' => 'Mail',
        'security_log' => 'Sicherheitsprotokoll',
        'queue' => 'Warteschlange',
        'environment' => 'Umgebungsvariablen',
        'schema' => 'Datenbankschema',
        'api' => 'API',
        'runtime' => 'Laufzeit',
    ],
    'role_request_reasons' => [
        'deputy' => 'Stellvertretung',
        'new_function' => 'Neue Funktion',
        'entry' => 'Eintritt',
        'handover' => 'Übernahme einer Aufgabe',
        'temporary' => 'Befristete Aufgabe',
    ],
    'not_possible' => 'Dieser Schritt ist hier nicht möglich.',
    'reason_missing' => 'Bitte einen Grund aus der Liste wählen.',
    'done' => 'Ausgeführt.',
    'mail_test_hint' => 'Bitte nur eigene oder abgesprochene Adressen verwenden. Die Testmail hat einen festen Text.',
    'mail_test_limit' => 'Zu viele Testmails. Bitte später nochmals versuchen.',
    'job_not_repeatable' => 'Dieser Auftrag lässt sich nicht wiederholen.',
    'job_protected' => 'Dieser Auftrag lässt sich nicht verwerfen: Er löscht oder sperrt etwas und muss zu Ende laufen.',
    'job_gone' => 'Dieser Auftrag ist nicht mehr da.',
];
