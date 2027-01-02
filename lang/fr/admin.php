<?php

// Gemeinsame Administrationsseiten (Architektur KONZEPT-ADMINSEITEN, #600).

return [
    'groups' => [
        'administration' => 'Administration',
        'system' => 'Système',
        'developer' => 'Développement',
    ],
    'access' => 'Autorisations et rôles',
    'pages' => [
        'access' => 'Accès par page',
        'sitemap' => 'Plan du site',
        'accounts' => 'Utilisateurs et comptes',
        'role_requests' => 'Demandes de rôle',
        'service_accounts' => 'Comptes de service',
        'settings' => 'Paramètres',
        'system' => 'État du système',
        'backups' => 'Sauvegardes',
        'mail' => 'E-mail',
        'security_log' => 'Journal de sécurité',
        'queue' => 'File d\'attente',
        'environment' => 'Variables d\'environnement',
        'schema' => 'Schéma de la base de données',
        'api' => 'API',
        'runtime' => 'Exécution',
    ],
    'role_request_reasons' => [
        'deputy' => 'Suppléance',
        'new_function' => 'Nouvelle fonction',
        'entry' => 'Entrée en fonction',
        'handover' => 'Reprise d\'une tâche',
        'temporary' => 'Tâche temporaire',
    ],
    'not_possible' => 'Cette étape n\'est pas possible ici.',
    'reason_missing' => 'Veuillez choisir un motif dans la liste.',
    'done' => 'Effectué.',
    'mail_test_hint' => 'Utilisez uniquement vos propres adresses ou des adresses convenues. Le texte de l\'e-mail de test est fixe.',
    'mail_test_limit' => 'Trop d\'e-mails de test. Veuillez réessayer plus tard.',
    'job_not_repeatable' => 'Cette tâche ne peut pas être relancée.',
    'job_protected' => 'Cette tâche ne peut pas être écartée : elle supprime ou bloque quelque chose et doit aboutir.',
    'job_gone' => 'Cette tâche n\'existe plus.',
];
