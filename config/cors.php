<?php

/*
 * Le front appelle l'API sur le même domaine (/api) : aucun autre site n'a
 * besoin de l'appeler depuis un navigateur. Par défaut seule l'adresse du
 * front (FRONT_URL) est acceptée ; CORS_ORIGINES (liste séparée par des
 * virgules) permet d'en ajouter si besoin. Avant : « * » (tout site).
 */
$origines = env('CORS_ORIGINES', env('FRONT_URL', 'http://localhost:4201'));

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_values(array_filter(array_map(fn ($o) => rtrim(trim($o), '/'), explode(',', (string) $origines)))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
