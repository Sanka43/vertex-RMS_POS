<?php

return [
    // Tenant databases and roles are named <prefix><32 hex chars of the tenant UUID>.
    'tenant_prefix' => env('RMS_TENANT_PREFIX', 'rms_t_'),
    'tenant_header' => 'X-Tenant',
    'default_plan' => env('RMS_DEFAULT_PLAN', 'standard'),
    'default_country' => 'LK',
    'default_currency' => 'LKR',
    'default_timezone' => 'Asia/Colombo',
    'tax' => [
        // D7: service charge is part of the tax base. Default only; an accountant must confirm.
        'service_charge_taxable' => (bool) env('RMS_SERVICE_CHARGE_TAXABLE', true),
    ],
    'pos' => [
        // D8: discounts above this percent of the subtotal need pos.discount.approve.
        'discount_approval_percent' => 10,
        // §3: voiding another user's line older than this needs orders.cancel.
        'line_void_grace_minutes' => 5,
    ],
    // M5 kitchen display (docs/m5-spec.md D5, D17).
    'kds' => [
        'recall_minutes' => 30,
        'warn_minutes' => 10,
        'late_minutes' => 20,
    ],
    // Only used by rms:demo (local).
    'demo_password' => env('DEMO_PASSWORD'),
];
