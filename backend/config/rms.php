<?php

return [
    // Tenant databases and roles are named <prefix><32 hex chars of the tenant UUID>.
    'tenant_prefix' => env('RMS_TENANT_PREFIX', 'rms_t_'),
    'tenant_header' => 'X-Tenant',
    'default_plan' => env('RMS_DEFAULT_PLAN', 'standard'),
    'default_country' => 'LK',
    'default_currency' => 'LKR',
    'default_timezone' => 'Asia/Colombo',
    // Only used by rms:demo (local).
    'demo_password' => env('DEMO_PASSWORD'),
];
