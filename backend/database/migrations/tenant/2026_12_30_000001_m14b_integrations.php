<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** M14b (docs/m14-spec.md "b. API"): notifications, outgoing webhooks, public API keys, integration log and health. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->uuid('branch_id')->nullable();
            $t->string('event', 40);
            $t->string('title', 160);
            $t->string('body', 1000);
            $t->jsonb('data')->nullable();
            $t->timestampTz('read_at')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['user_id', 'created_at']);
        });
        DB::statement('CREATE INDEX notifications_unread_index ON notifications (user_id) WHERE read_at IS NULL');

        Schema::create('notification_preferences', function (Blueprint $t) {
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('event', 40);
            $t->boolean('in_app')->default(true);
            $t->boolean('email')->default(false);
            $t->boolean('sms')->default(false);
            $t->timestampsTz();
            $t->primary(['user_id', 'event']);
        });

        Schema::create('webhook_endpoints', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 80);
            $t->string('url', 500);
            $t->text('secret_encrypted');
            $t->jsonb('events');
            $t->boolean('is_active')->default(true);
            $t->foreignUuid('created_by')->nullable()->constrained('users');
            $t->timestampsTz();
            $t->index('created_by');
        });
        DB::statement("ALTER TABLE webhook_endpoints ADD CONSTRAINT webhook_endpoints_check CHECK (url LIKE 'https://%' AND length(trim(name)) > 0)");

        Schema::create('webhook_deliveries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('webhook_endpoint_id')->constrained('webhook_endpoints')->cascadeOnDelete();
            $t->string('event', 40);
            $t->jsonb('payload');
            $t->string('status', 10)->default('pending');
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->unsignedSmallInteger('response_code')->nullable();
            $t->string('last_error', 300)->nullable();
            $t->timestampTz('next_attempt_at')->nullable();
            $t->timestampTz('delivered_at')->nullable();
            $t->uuid('replay_of')->nullable();
            $t->timestampsTz();
            $t->index(['webhook_endpoint_id', 'created_at']);
        });
        DB::statement("ALTER TABLE webhook_deliveries ADD CONSTRAINT webhook_deliveries_check CHECK (status IN ('pending','succeeded','failed') AND attempts <= 5)");

        Schema::create('api_keys', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 80);
            $t->string('prefix', 16)->unique();
            $t->string('key_hash', 64)->unique();
            $t->jsonb('scopes');
            $t->string('status', 10)->default('active');
            $t->timestampTz('last_used_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->foreignUuid('created_by')->nullable()->constrained('users');
            $t->timestampsTz();
            $t->index('created_by');
        });
        DB::statement("ALTER TABLE api_keys ADD CONSTRAINT api_keys_check CHECK (status IN ('active','revoked') AND (status = 'active') = (revoked_at IS NULL))");

        Schema::create('integration_logs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('integration', 20);
            $t->string('target', 120);
            $t->string('action', 60);
            $t->boolean('ok');
            $t->string('detail', 300)->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['integration', 'target', 'created_at']);
            $t->index('created_at');
        });
        DB::statement("ALTER TABLE integration_logs ADD CONSTRAINT integration_logs_check CHECK (integration IN ('webhook','email','sms','public_api'))");

        Schema::create('integration_health', function (Blueprint $t) {
            $t->string('integration', 20);
            $t->string('target', 120);
            $t->timestampTz('last_success_at')->nullable();
            $t->timestampTz('last_failure_at')->nullable();
            $t->unsignedInteger('consecutive_failures')->default(0);
            $t->timestampTz('alerted_at')->nullable();
            $t->timestampsTz();
            $t->primary(['integration', 'target']);
        });
    }

    public function down(): void
    {
        foreach (['integration_health', 'integration_logs', 'api_keys', 'webhook_deliveries', 'webhook_endpoints', 'notification_preferences', 'notifications'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
