<?php

namespace App\Core\Console;

use App\Core\Tenant\OwnerSetup;
use App\Core\Tenant\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateOwner extends Command
{
    protected $signature = 'rms:tenant:owner {slug} {email} {--name=Owner}';

    protected $description = 'Create the first owner account (plus first business and branch) for a tenant';

    public function handle(OwnerSetup $setup): int
    {
        $tenant = Tenant::query()->where('slug', $this->argument('slug'))->first();

        if (! $tenant) {
            $this->error('Unknown tenant.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('Password (min 10 characters)');
        $check = Validator::make(['email' => $this->argument('email'), 'password' => $password], ['email' => ['required', 'email'], 'password' => ['required', Password::min(10)]]);

        if ($check->fails()) {
            $this->error($check->errors()->first());

            return self::FAILURE;
        }

        $user = $setup->run($tenant, $this->option('name'), $this->argument('email'), $password);
        $this->info("Owner {$user->email} created for {$tenant->slug}.");

        return self::SUCCESS;
    }
}
