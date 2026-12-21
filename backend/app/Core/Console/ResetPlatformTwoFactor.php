<?php

namespace App\Core\Console;

use App\Core\Platform\PlatformUser;
use App\Core\Platform\TwoFactor;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Lost device (docs/m9-2fa.md). Check who is asking first: afterwards the password alone is enough to enrol. */
class ResetPlatformTwoFactor extends Command
{
    protected $signature = 'rms:platform:2fa-reset {email}';

    protected $description = "Remove a platform operator's 2FA and end their sessions, so they enrol again at the next login";

    public function handle(): int
    {
        $user = PlatformUser::query()->where('email', Str::lower($this->argument('email')))->first();
        if (! $user) {
            $this->error('No platform operator has this email.');

            return self::FAILURE;
        }

        $had = TwoFactor::reset($user);
        $this->info($had ? "2FA is removed and {$user->email} is signed out everywhere." : "2FA was not on. {$user->email} is signed out everywhere.");
        $this->warn('They must enrol now: until then the password alone is enough. If others may know it, run rms:platform:user first.');

        return self::SUCCESS;
    }
}
