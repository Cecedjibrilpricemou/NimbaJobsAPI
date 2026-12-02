<?php

/*
 * Surveillance des erreurs de l'API (Sentry).
 * Désactivée tant que SENTRY_LARAVEL_DSN est vide.
 * Données personnelles : rien n'est envoyé (ni IP, ni utilisateur, ni corps des
 * requêtes — qui peuvent contenir mots de passe ou codes —, ni valeurs SQL).
 */
return [
    'dsn' => env('SENTRY_LARAVEL_DSN'),

    'environment' => env('APP_ENV', 'production'),

    'release' => env('SENTRY_RELEASE'),

    'send_default_pii' => false,

    'max_request_body_size' => 'never',

    // Suivi des performances : désactivé par défaut (0), ex. 0.1 pour 10 % des requêtes
    'traces_sample_rate' => (float) env('SENTRY_TRACES_SAMPLE_RATE', 0),

    'breadcrumbs' => [
        'logs' => true,
        'cache' => false,
        'livewire' => false,
        'sql_queries' => true,
        'sql_bindings' => false, // les valeurs des requêtes SQL ne sont jamais envoyées
        'queue_info' => true,
        'command_info' => true,
        'http_client_requests' => true,
        'notifications' => false,
    ],

    'tracing' => [
        'queue_job_transactions' => false,
        'sql_queries' => true,
        'sql_bindings' => false,
        'views' => false,
        'http_client_requests' => true,
        'default_integrations' => true,
    ],
];
