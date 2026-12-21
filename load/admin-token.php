<?php
// Issues one Owner token for the `load` tenant into load/.admin-token.json (git-ignored).
// Same token name as rms:load:seed, so `rms:load:seed --cleanup` deletes it too.
// Usage (from backend/): php ../load/admin-token.php
require __DIR__.'/../backend/vendor/autoload.php';
$app = require __DIR__.'/../backend/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$tenant = App\Core\Tenant\Tenant::query()->where('slug', 'load')->firstOrFail();
$out = app(App\Core\Tenant\TenantManager::class)->run($tenant, function () {
    $role = App\Modules\Users\Role::query()->where('name', 'Owner')->firstOrFail();
    $assignment = DB::connection('tenant')->table('user_roles')->where('role_id', $role->id)->first();
    $user = App\Modules\Users\User::findOrFail($assignment->user_id);
    $branches = DB::connection('tenant')->table('branches')->orderBy('name')->pluck('id')->all();

    return ['email' => $user->email, 'branches' => $branches, 'token' => $user->createToken('load-test')->plainTextToken];
});
file_put_contents(__DIR__.'/.admin-token.json', json_encode($out, JSON_PRETTY_PRINT));
echo "Owner token for {$out['email']} written to load/.admin-token.json\n";
