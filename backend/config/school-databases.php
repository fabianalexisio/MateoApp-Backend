<?php

return [
    /*
    |--------------------------------------------------------------------------
    | School database connection policy
    |--------------------------------------------------------------------------
    |
    | Credentials are encrypted in the Catalog and never belong in .env. This
    | file contains only non-secret, application-wide connection policy.
    |
    */
    'allowed_drivers' => ['mariadb', 'mysql'],
    'allowed_hosts' => ['127.0.0.1', 'localhost'],
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
];
