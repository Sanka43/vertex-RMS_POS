<?php

namespace App\Core\Console;

use App\Core\Platform\LoginChallenge;
use App\Core\Platform\PlatformAccessToken;
use Illuminate\Console\Command;

/** docs/m9-spec.md "Open M8 security items": expired operator tokens and login challenges are already refused; this removes the rows. */
class PurgePlatformTokens extends Command
{
    protected $signature = 'rms:platform:tokens:purge';

    protected $description = 'Delete expired platform operator tokens and login challenges';

    public function handle(): int
    {
        LoginChallenge::query()->where('expires_at', '<', now())->delete();
        $this->info(PlatformAccessToken::query()->where('expires_at', '<', now())->delete().' purged');

        return self::SUCCESS;
    }
}
