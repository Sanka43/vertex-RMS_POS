<?php

namespace App\Providers;

use App\Core\Tenant\TenantManager;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped, so each request or queued job starts with no tenant.
        $this->app->scoped(TenantManager::class);
    }

    public function boot(): void
    {
        //
    }
}
