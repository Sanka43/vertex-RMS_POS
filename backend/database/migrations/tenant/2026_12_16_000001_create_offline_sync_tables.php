<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** M6 offline POS sync (spec §6.17, §8; docs/m6-spec.md). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offline_sync_devices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->foreignUuid('user_id')->constrained('users');
            $t->string('name', 80);
            $t->string('status', 10)->default('active');
            $t->timestampTz('last_sync_at')->nullable();
            $t->integer('sync_version')->default(0);
            $t->foreignUuid('revoked_by')->nullable()->constrained('users');
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->index(['branch_id', 'status']);
            $t->index('user_id');
        });

        Schema::create('offline_sync_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('device_id')->constrained('offline_sync_devices');
            $t->uuid('branch_id');
            $t->uuid('event_uuid')->unique();
            $t->string('event_type', 40);
            $t->uuid('client_order_id')->nullable();
            $t->string('entity_type', 40)->nullable();
            $t->uuid('entity_id')->nullable();
            $t->jsonb('payload');
            $t->char('request_hash', 64);
            $t->string('status', 10);
            $t->jsonb('result')->nullable();
            $t->string('error_code', 40)->nullable();
            $t->timestampTz('occurred_at')->nullable();
            $t->foreignUuid('processed_by')->constrained('users');
            $t->timestampsTz();
            $t->index(['client_order_id', 'created_at']);
            $t->index(['device_id', 'created_at']);
        });

        Schema::create('offline_sync_conflicts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('device_id')->constrained('offline_sync_devices');
            $t->foreignUuid('event_id')->constrained('offline_sync_events');
            $t->uuid('branch_id');
            $t->uuid('order_id')->nullable();
            $t->string('conflict_type', 30);
            $t->jsonb('server_version')->nullable();
            $t->jsonb('client_version')->nullable();
            $t->string('resolution_status', 10)->default('open');
            $t->foreignUuid('resolved_by')->nullable()->constrained('users');
            $t->timestampTz('resolved_at')->nullable();
            $t->timestampsTz();
            $t->index(['branch_id', 'resolution_status']);
            $t->index('event_id');
        });

        Schema::table('orders', function (Blueprint $t) {
            $t->uuid('client_order_id')->nullable()->unique();
        });

        // §8.3: an offline cash payment keeps its device and shift references. Shifts arrive later (no FK yet).
        Schema::table('payments', function (Blueprint $t) {
            $t->foreignUuid('device_id')->nullable()->constrained('offline_sync_devices');
            $t->uuid('shift_id')->nullable();
            $t->boolean('is_offline')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('device_id'));
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn(['shift_id', 'is_offline']));
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('client_order_id'));
        Schema::dropIfExists('offline_sync_conflicts');
        Schema::dropIfExists('offline_sync_events');
        Schema::dropIfExists('offline_sync_devices');
    }
};
