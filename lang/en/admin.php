<?php

// Gemeinsame Administrationsseiten (Architektur KONZEPT-ADMINSEITEN, #600).

return [
    'groups' => [
        'administration' => 'Administration',
        'system' => 'System',
        'developer' => 'Developers',
    ],
    'access' => 'Permissions and roles',
    'pages' => [
        'access' => 'Access per page',
        'sitemap' => 'Sitemap',
        'accounts' => 'Users and accounts',
        'role_requests' => 'Role requests',
        'service_accounts' => 'Service accounts',
        'settings' => 'Settings',
        'system' => 'System status',
        'backups' => 'Backups',
        'mail' => 'Mail',
        'security_log' => 'Security log',
        'queue' => 'Queue',
        'environment' => 'Environment variables',
        'schema' => 'Database schema',
        'api' => 'API',
        'runtime' => 'Runtime',
    ],
    'role_request_reasons' => [
        'deputy' => 'Deputy',
        'new_function' => 'New function',
        'entry' => 'New member of staff',
        'handover' => 'Taking over a task',
        'temporary' => 'Temporary task',
    ],
    'not_possible' => 'This step is not possible here.',
    'reason_missing' => 'Please choose a reason from the list.',
    'done' => 'Done.',
    'mail_test_hint' => 'Please use only your own or agreed addresses. The test mail has a fixed text.',
    'mail_test_limit' => 'Too many test mails. Please try again later.',
    'job_not_repeatable' => 'This job cannot be retried.',
    'job_protected' => 'This job cannot be discarded: it deletes or locks something and has to finish.',
    'job_gone' => 'This job no longer exists.',
];
