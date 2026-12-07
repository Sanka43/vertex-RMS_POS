<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_modules', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('code', 40)->unique();
            $t->string('name');
            $t->string('description')->nullable();
            $t->string('version', 20)->default('1.0');
            $t->string('status', 20)->default('active');
            $t->timestampsTz();
        });

        Schema::create('module_dependencies', function (Blueprint $t) {
            $t->foreignUuid('module_id')->constrained('platform_modules')->cascadeOnDelete();
            $t->foreignUuid('required_module_id')->constrained('platform_modules')->cascadeOnDelete();
            $t->primary(['module_id', 'required_module_id']);
        });

        Schema::create('subscription_plans', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('code', 40)->unique();
            $t->string('billing_cycle', 20)->default('monthly');
            $t->decimal('base_price', 19, 4)->default(0);
            $t->char('currency', 3)->default('LKR');
            $t->string('status', 20)->default('active');
            $t->timestampsTz();
        });

        Schema::create('plan_modules', function (Blueprint $t) {
            $t->foreignUuid('plan_id')->constrained('subscription_plans')->cascadeOnDelete();
            $t->foreignUuid('module_id')->constrained('platform_modules')->cascadeOnDelete();
            $t->boolean('included')->default(true);
            $t->primary(['plan_id', 'module_id']);
        });

        Schema::create('plan_limits', function (Blueprint $t) {
            $t->foreignUuid('plan_id')->constrained('subscription_plans')->cascadeOnDelete();
            $t->string('limit_key', 60);
            $t->integer('limit_value');
            $t->primary(['plan_id', 'limit_key']);
        });

        Schema::create('tenant_subscriptions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('plan_id')->constrained('subscription_plans');
            $t->string('status', 20)->default('active');
            $t->date('start_date');
            $t->date('end_date')->nullable();
            $t->timestampTz('trial_ends_at')->nullable();
            $t->timestampsTz();
            $t->index(['tenant_id', 'status']);
        });

        Schema::create('tenant_module_licenses', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('module_id')->constrained('platform_modules');
            $t->string('status', 20)->default('active');
            $t->timestampTz('starts_at')->useCurrent();
            $t->timestampTz('expires_at')->nullable();
            $t->timestampsTz();
            $t->unique(['tenant_id', 'module_id']);
        });

        Schema::create('tenant_module_settings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->foreignUuid('module_id')->constrained('platform_modules')->cascadeOnDelete();
            $t->string('setting_key');
            $t->jsonb('setting_value')->nullable();
            $t->timestampsTz();
            $t->unique(['tenant_id', 'module_id', 'setting_key']);
        });
    }

    public function down(): void
    {
        foreach (['tenant_module_settings', 'tenant_module_licenses', 'tenant_subscriptions', 'plan_limits', 'plan_modules', 'subscription_plans', 'module_dependencies', 'platform_modules'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
