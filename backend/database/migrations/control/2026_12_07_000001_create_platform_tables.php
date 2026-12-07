<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password_hash');
            $t->string('status', 20)->default('active');
            $t->timestampsTz();
        });

        foreach (['platform_roles', 'platform_permissions'] as $name) {
            Schema::create($name, function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('name')->unique();
                $t->string('description')->nullable();
                $t->timestampsTz();
            });
        }

        Schema::create('platform_role_permissions', function (Blueprint $t) {
            $t->foreignUuid('role_id')->constrained('platform_roles')->cascadeOnDelete();
            $t->foreignUuid('permission_id')->constrained('platform_permissions')->cascadeOnDelete();
            $t->primary(['role_id', 'permission_id']);
        });

        Schema::create('platform_user_roles', function (Blueprint $t) {
            $t->foreignUuid('user_id')->constrained('platform_users')->cascadeOnDelete();
            $t->foreignUuid('role_id')->constrained('platform_roles')->cascadeOnDelete();
            $t->primary(['user_id', 'role_id']);
        });

        Schema::create('platform_audit_logs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->nullable()->constrained('platform_users');
            $t->string('action');
            $t->string('entity_type');
            $t->uuid('entity_id')->nullable();
            $t->jsonb('metadata')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['entity_type', 'entity_id', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['platform_audit_logs', 'platform_user_roles', 'platform_role_permissions', 'platform_permissions', 'platform_roles', 'platform_users'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
