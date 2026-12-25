<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** M13a reservations and waitlist (docs/m13-spec.md §a, decisions 1–6). Table overlap is checked in ReservationService. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', fn (Blueprint $t) => $t->unsignedSmallInteger('reservation_default_minutes')->default(90));
        DB::statement('ALTER TABLE branches ADD CONSTRAINT branches_reservation_minutes_check CHECK (reservation_default_minutes BETWEEN 15 AND 720)');

        Schema::create('reservations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('customer_id')->nullable();
            $t->string('guest_name', 80);
            $t->string('guest_phone', 20)->nullable();
            $t->unsignedSmallInteger('party_size');
            $t->timestampTz('starts_at');
            $t->unsignedSmallInteger('duration_minutes');
            $t->string('special_requests', 500)->nullable();
            $t->string('status', 12)->default('pending');
            $t->uuid('table_id')->nullable();
            $t->uuid('order_id')->nullable();
            $t->string('source', 10);
            $t->string('cancel_reason', 255)->nullable();
            $t->timestampTz('seated_at')->nullable();
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['customer_id', 'business_id'])->references(['id', 'business_id'])->on('customers');
            $t->foreign(['table_id', 'branch_id'])->references(['id', 'branch_id'])->on('dining_tables');
            $t->foreign(['order_id', 'branch_id'])->references(['id', 'branch_id'])->on('orders');
            $t->index(['branch_id', 'starts_at']);
            $t->index(['branch_id', 'status']);
            $t->index(['table_id', 'starts_at']);
            $t->index(['customer_id', 'starts_at']);
            $t->index('order_id');
            $t->index('created_by');
        });
        DB::statement("ALTER TABLE reservations ADD CONSTRAINT reservations_check CHECK (
            status IN ('pending','confirmed','seated','completed','cancelled','no_show')
            AND source IN ('phone','walk_in','admin')
            AND party_size BETWEEN 1 AND 100
            AND duration_minutes BETWEEN 15 AND 720
            AND length(trim(guest_name)) > 0
            AND (status <> 'cancelled' OR cancel_reason IS NOT NULL)
            AND (status NOT IN ('seated','completed') OR (seated_at IS NOT NULL AND table_id IS NOT NULL)))");

        Schema::create('waitlist_entries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->string('guest_name', 80);
            $t->string('guest_phone', 20)->nullable();
            $t->unsignedSmallInteger('party_size');
            $t->unsignedSmallInteger('quoted_wait_minutes')->nullable();
            $t->string('status', 10)->default('waiting');
            $t->uuid('table_id')->nullable();
            $t->timestampTz('notified_at')->nullable();
            $t->timestampTz('seated_at')->nullable();
            $t->timestampTz('left_at')->nullable();
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['table_id', 'branch_id'])->references(['id', 'branch_id'])->on('dining_tables');
            $t->index(['branch_id', 'status', 'created_at']);
            $t->index(['branch_id', 'seated_at']);
            $t->index('table_id');
            $t->index('created_by');
        });
        DB::statement("ALTER TABLE waitlist_entries ADD CONSTRAINT waitlist_entries_check CHECK (
            status IN ('waiting','notified','seated','left')
            AND party_size BETWEEN 1 AND 100
            AND (quoted_wait_minutes IS NULL OR quoted_wait_minutes <= 600)
            AND length(trim(guest_name)) > 0
            AND (status <> 'seated' OR seated_at IS NOT NULL)
            AND (status <> 'notified' OR notified_at IS NOT NULL)
            AND (status <> 'left' OR left_at IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('waitlist_entries');
        Schema::dropIfExists('reservations');
        DB::statement('ALTER TABLE branches DROP CONSTRAINT IF EXISTS branches_reservation_minutes_check');
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn('reservation_default_minutes'));
    }
};
