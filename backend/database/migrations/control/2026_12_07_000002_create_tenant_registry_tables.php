<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('tenant_code', 20)->unique();
            $t->string('name');
            $t->string('slug', 60)->unique();
            $t->string('status', 20)->default('provisioning');
            $t->string('deployment_type', 20)->default('saas');
            $t->timestampsTz();
        });
        DB::statement("ALTER TABLE tenants ADD CONSTRAINT tenants_status_check CHECK (status IN ('provisioning','active','suspended','cancelled'))");

        Schema::create('tenant_domains', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('domain')->unique();
            $t->boolean('is_primary')->default(false);
            $t->timestampTz('verified_at')->nullable();
            $t->timestampsTz();
        });

        Schema::create('tenant_database_connections', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
            $t->string('driver', 20)->default('pgsql');
            $t->string('host');
            $t->unsignedInteger('port');
            $t->string('database_name', 63)->unique();
            $t->text('username_encrypted');
            $t->text('password_encrypted');
            $t->string('ssl_mode', 20)->default('prefer');
            $t->timestampsTz();
        });

        Schema::create('tenant_provisioning_jobs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
            $t->string('plan_code', 40);
            $t->string('status', 20)->default('pending');
            $t->string('step', 40)->nullable();
            $t->jsonb('completed_steps')->default('[]');
            $t->text('error_message')->nullable();
            $t->timestampTz('completed_at')->nullable();
            $t->timestampsTz();
        });

        Schema::create('tenant_settings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('setting_key');
            $t->jsonb('setting_value')->nullable();
            $t->timestampsTz();
            $t->unique(['tenant_id', 'setting_key']);
        });

        Schema::create('tenant_status_history', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $t->string('old_status', 20);
            $t->string('new_status', 20);
            $t->string('reason')->nullable();
            $t->foreignUuid('changed_by')->nullable()->constrained('platform_users');
            $t->timestampTz('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['tenant_status_history', 'tenant_settings', 'tenant_provisioning_jobs', 'tenant_database_connections', 'tenant_domains', 'tenants'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
