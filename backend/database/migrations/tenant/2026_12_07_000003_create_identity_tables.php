<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email');
            $t->string('phone', 30)->nullable();
            $t->string('password_hash');
            $t->string('status', 20)->default('active');
            $t->timestampTz('email_verified_at')->nullable();
            $t->timestampsTz();
        });
        // Case-insensitive uniqueness: Foo@x and foo@x are the same account.
        DB::statement('CREATE UNIQUE INDEX users_email_lower_unique ON users (LOWER(email))');

        Schema::create('roles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 60)->unique();
            $t->string('description')->nullable();
            $t->boolean('is_system')->default(false);
            $t->timestampsTz();
        });

        Schema::create('permissions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('module_code', 40);
            $t->string('permission_code', 80)->unique();
            $t->string('description');
            $t->timestampsTz();
        });

        Schema::create('role_permissions', function (Blueprint $t) {
            $t->foreignUuid('role_id')->constrained('roles')->cascadeOnDelete();
            $t->foreignUuid('permission_id')->constrained('permissions')->cascadeOnDelete();
            $t->primary(['role_id', 'permission_id']);
        });

        // Scope: no business = whole tenant; business only = all its branches.
        Schema::create('user_roles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignUuid('role_id')->constrained('roles');
            $t->foreignUuid('business_id')->nullable()->constrained('businesses');
            $t->uuid('branch_id')->nullable();
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->index('role_id');
            $t->index('business_id');
            $t->index('branch_id');
        });
        DB::statement('ALTER TABLE user_roles ADD CONSTRAINT user_roles_scope_check CHECK (branch_id IS NULL OR business_id IS NOT NULL)');
        DB::statement('CREATE UNIQUE INDEX user_roles_unique ON user_roles (user_id, role_id, business_id, branch_id) NULLS NOT DISTINCT');

        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->uuidMorphs('tokenable');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestampTz('last_used_at')->nullable();
            $t->timestampTz('expires_at')->nullable();
            $t->timestampsTz();
        });

        // Append-only: the runtime role is not granted UPDATE or DELETE on these two.
        Schema::create('login_history', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->nullable()->constrained('users');
            $t->string('email');
            $t->string('ip_address', 45)->nullable();
            $t->string('device_info')->nullable();
            $t->string('login_status', 20);
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['user_id', 'created_at']);
            $t->index('created_at');
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->nullable()->constrained('users');
            $t->foreignUuid('branch_id')->nullable()->constrained('branches');
            $t->string('action', 80);
            $t->string('entity_type', 60);
            $t->uuid('entity_id')->nullable();
            $t->jsonb('old_values')->nullable();
            $t->jsonb('new_values')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['entity_type', 'entity_id', 'created_at']);
            $t->index(['branch_id', 'created_at']);
            $t->index(['user_id', 'created_at']);
        });

        // Second line of defence beside the REVOKE in TenantProvisioner: rows cannot change even for the owner.
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION forbid_history_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION '% is append-only', TG_TABLE_NAME USING ERRCODE = 'insufficient_privilege';
            END $$;
            CREATE TRIGGER audit_logs_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON audit_logs
                FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change();
            CREATE TRIGGER login_history_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON login_history
                FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change();
        SQL);
    }

    public function down(): void
    {
        foreach (['audit_logs', 'login_history', 'personal_access_tokens', 'user_roles', 'role_permissions', 'permissions', 'roles', 'users'] as $name) {
            Schema::dropIfExists($name);
        }
        DB::unprepared('DROP FUNCTION IF EXISTS forbid_history_change()');
    }
};
