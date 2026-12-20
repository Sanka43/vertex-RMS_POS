<?php

namespace App\Core\Console;

use App\Core\Platform\PlatformAccessToken;
use App\Core\Platform\PlatformUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Create or update a platform operator (docs/m8-spec.md). The password is prompted, never printed. */
class CreatePlatformUser extends Command
{
    protected $signature = 'rms:platform:user {email} {--name=} {--role= : Replaces the current role; a new operator defaults to Platform Admin}';

    protected $description = 'Create a platform operator and give them a platform role';

    public function handle(): int
    {
        $email = Str::lower($this->argument('email'));
        $existing = PlatformUser::query()->where('email', $email)->first();
        // A password reset without --role must not change what the operator may do.
        $role = $this->option('role') ?: ($existing ? null : 'Platform Admin');
        $roleId = $role ? DB::connection('control')->table('platform_roles')->where('name', $role)->value('id') : null;

        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ($role && ! $roleId)) {
            $this->error(! $role || $roleId ? 'Invalid email.' : 'Unknown role. Use "Platform Admin" or "Platform Support" (run db:seed first).');

            return self::INVALID;
        }

        $password = (string) $this->secret('Password (min 12 characters)');
        if (strlen($password) < 12) {
            $this->error('Password must be at least 12 characters.');

            return self::INVALID;
        }

        DB::connection('control')->transaction(function () use ($email, $existing, $password, $roleId) {
            $user = PlatformUser::query()->updateOrCreate(['email' => $email], [
                'name' => $this->option('name') ?: ($existing?->name ?? Str::before($email, '@')),
                'password_hash' => Hash::make($password),
                'status' => 'active',
            ]);
            if ($roleId) {
                $roles = DB::connection('control')->table('platform_user_roles');
                (clone $roles)->where('user_id', $user->id)->delete();
                $roles->insert(['user_id' => $user->id, 'role_id' => $roleId]);
            }
            // A new password ends every open session, e.g. after a leaked one.
            PlatformAccessToken::query()->where('tokenable_id', $user->id)->delete();
        });
        $this->info("Platform user {$email} ready with ".($role ? "role {$role}." : 'their current role.'));

        return self::SUCCESS;
    }
}
