<?php

$pgsql = [
    'driver' => 'pgsql',
    'host' => env('DB_HOST', '127.0.0.1'),
    'port' => env('DB_PORT', '5432'),
    'database' => env('DB_DATABASE', 'rms_control'),
    'username' => env('DB_USERNAME', 'rms_admin'),
    'password' => env('DB_PASSWORD', ''),
    'charset' => 'utf8',
    'prefix' => '',
    'prefix_indexes' => true,
    'search_path' => 'public',
    'sslmode' => env('DB_SSLMODE', 'prefer'),
    'timezone' => 'UTC',
];

return [

    'default' => env('DB_CONNECTION', 'control'),

    'connections' => [
        // Platform records only. Restaurant data never goes here.
        'control' => $pgsql,

        // Same credentials, separate session: CREATE DATABASE / ROLE cannot run in a transaction.
        'provisioner' => $pgsql,

        // Filled in at runtime by TenantManager. Empty on purpose so a missing tenant fails loudly.
        'tenant' => array_merge($pgsql, ['database' => null, 'username' => null, 'password' => null]),

        // Admin credentials pointed at one tenant database, for migrations and grants only.
        'tenant_admin' => array_merge($pgsql, ['database' => null]),
    ],

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    'redis' => [
        'client' => env('REDIS_CLIENT', 'phpredis'),
        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', 'rms-'),
        ],
        'default' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],
        'cache' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
        ],
    ],

];
