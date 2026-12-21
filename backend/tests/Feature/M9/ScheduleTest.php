<?php

use App\Core\Platform\PlatformAccessToken;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;

require_once __DIR__.'/../M8/PlatformSetup.php';

/** The scheduled event for one command. $hours re-reads routes/console.php with that backup interval. */
function scheduled(string $command, ?int $hours = null): Event
{
    if ($hours !== null) {
        config(['rms.backup.every_hours' => $hours]);
        app()->forgetInstance(Schedule::class);
        Illuminate\Support\Facades\Schedule::clearResolvedInstance(Schedule::class);
        require base_path('routes/console.php');
    } else {
        test()->artisan('schedule:list')->assertExitCode(0); // loads the console routes
    }
    $found = array_values(array_filter(app(Schedule::class)->events(), fn (Event $e) => str_contains((string) $e->command, $command)));
    expect($found)->toHaveCount(1);

    return $found[0];
}

it('schedules backups, pruning and token purge with locks that expire', function () {
    foreach ([
        ['rms:idempotency:purge', '0 * * * *', 1440],
        ['rms:backup:run --kind=scheduled', '0 */4 * * *', 180],
        ['rms:backup:prune', '30 20 * * *', 120],
        ['rms:platform:tokens:purge', '45 20 * * *', 30],
    ] as [$command, $cron, $minutes]) {
        $event = scheduled($command);
        expect($event->expression)->toBe($cron)->and($event->withoutOverlapping)->toBeTrue()->and($event->expiresAt)->toBe($minutes);
    }
});

it('takes the backup interval from config and keeps it within a day', function (int $hours, string $cron) {
    expect(scheduled('rms:backup:run', $hours)->expression)->toBe($cron);
})->with([[6, '0 */6 * * *'], [1, '0 */1 * * *'], [24, '0 0 * * *'], [0, '0 */1 * * *'], [99, '0 0 * * *']]);

it('logs a scheduled backup that fails', function () {
    $event = scheduled('rms:backup:run');
    Log::spy();
    $event->finish(app(), 1);
    Log::shouldHaveReceived('error')->once()->with('Scheduled job failed', ['job' => 'rms:backup:run']);
});

it('purges only expired platform tokens', function () {
    platformSetup($this);
    $old = ($this->operator)('old@platform.test');
    $live = ($this->operator)('live@platform.test');
    PlatformAccessToken::query()->whereKey((int) $old)->update(['expires_at' => now()->subMinute()]);

    $this->artisan('rms:platform:tokens:purge')->expectsOutput('1 purged')->assertExitCode(0);
    expect(PlatformAccessToken::query()->pluck('id')->all())->toBe([(int) $live]);
    ($this->p)($live, 'GET', '/auth/me')->assertOk();
});
