<?php

return [
    // Tenant databases and roles are named <prefix><32 hex chars of the tenant UUID>.
    'tenant_prefix' => env('RMS_TENANT_PREFIX', 'rms_t_'),
    'tenant_header' => 'X-Tenant',
    // M10b: extra origins allowed on public QR writes besides APP_URL and verified tenant domains (comma-separated).
    'qr_allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('QR_ALLOWED_ORIGINS', ''))))),
    'default_plan' => env('RMS_DEFAULT_PLAN', 'standard'),
    'default_country' => 'LK',
    'default_currency' => 'LKR',
    'default_timezone' => 'Asia/Colombo',
    // M14b: SMS driver; only `log` exists (records to the integration log, sends nothing).
    'sms_driver' => env('RMS_SMS_DRIVER', 'log'),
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
    // M9 backup and restore (docs/m9-spec.md area 1, docs/backup-restore.md). Schedule and ages are working defaults.
    'backup' => [
        'path' => env('RMS_BACKUP_PATH'), // folder outside the repo; backups do not run without it
        'copy_path' => env('RMS_BACKUP_COPY_PATH'), // second location, on another machine in production
        'public_key' => env('RMS_BACKUP_PUBLIC_KEY'), // from rms:backup:keygen; the private key never goes on the server
        'pg_bin' => env('RMS_PG_BIN'), // folder of pg_dump and pg_restore 17; empty = PATH (Windows: the default install)
        'every_hours' => (int) env('RMS_BACKUP_EVERY_HOURS', 4),
        'late_after_minutes' => (int) env('RMS_BACKUP_LATE_AFTER_MINUTES', 300),
        'keep_all_days' => (int) env('RMS_BACKUP_KEEP_ALL_DAYS', 7),
        'keep_daily_days' => (int) env('RMS_BACKUP_KEEP_DAILY_DAYS', 30),
        'keep_weekly_weeks' => (int) env('RMS_BACKUP_KEEP_WEEKLY_WEEKS', 12),
        'keep_min' => 3, // newest good backups of a database that are never pruned
        'lock_wait_seconds' => (int) env('RMS_BACKUP_LOCK_WAIT_SECONDS', 30),
        'session_wait_seconds' => (int) env('RMS_RESTORE_SESSION_WAIT_SECONDS', 60),
    ],
    // M12b staff (docs/m12-spec.md section b): timesheet and payroll rules, PIN clock-in lockout.
    'staff' => [
        'overtime_multiplier' => env('RMS_STAFF_OVERTIME_MULTIPLIER', '1.5'), // string: used as a decimal, never a float
        'late_grace_minutes' => (int) env('RMS_STAFF_LATE_GRACE_MINUTES', 5),
        'pin_max_attempts' => (int) env('RMS_STAFF_PIN_MAX_ATTEMPTS', 5), // wrong PINs per employee code per branch per minute
        'pin_device_max_attempts' => (int) env('RMS_STAFF_PIN_DEVICE_MAX_ATTEMPTS', 20), // M13a decision 7: wrong PINs per tenant+branch+IP per 10 minutes
    ],
    // M12c finance (docs/m12-spec.md section c): sales journal residual booked to the rounding account; more is export_unbalanced.
    'finance' => [
        'rounding_tolerance' => env('RMS_FINANCE_ROUNDING_TOLERANCE', '1.00'), // string decimal
    ],
    // Only used by rms:demo (local).
    'demo_password' => env('DEMO_PASSWORD'),
];
