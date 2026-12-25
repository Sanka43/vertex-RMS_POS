<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('rms:idempotency:purge')->hourly()->withoutOverlapping();

// M9 (docs/m9-spec.md area 1 "Automatic schedule"). The minutes given to withoutOverlapping are how long a lock survives
// a killed run: longer than the longest run, but short enough that a crash does not stop backups for a day.
// Nobody watches the scheduler's output, so a failure also goes to the log.
$logFailure = fn (string $job) => fn () => Log::error('Scheduled job failed', ['job' => $job]);
$hours = max(1, min(24, config('rms.backup.every_hours')));

Schedule::command('rms:backup:run --kind=scheduled')->cron($hours === 24 ? '0 0 * * *' : "0 */{$hours} * * *")
    ->withoutOverlapping(180)->onFailure($logFailure('rms:backup:run'));
Schedule::command('rms:backup:prune')->dailyAt('20:30') // UTC: 02:00 in Sri Lanka, between two backups
    ->withoutOverlapping(120)->onFailure($logFailure('rms:backup:prune'));
Schedule::command('rms:platform:tokens:purge')->dailyAt('20:45')
    ->withoutOverlapping(30)->onFailure($logFailure('rms:platform:tokens:purge'));

// M10b: pending QR lines expire after 30 minutes (docs/m10b-ui.md §6).
Schedule::command('rms:qr:expire')->everyMinute()->withoutOverlapping(5)->onFailure($logFailure('rms:qr:expire'));

// M13c decision 4: unpaid kiosk orders auto-cancel after the branch timeout (default 30 minutes).
Schedule::command('rms:kiosk:expire')->everyMinute()->withoutOverlapping(5)->onFailure($logFailure('rms:kiosk:expire'));
