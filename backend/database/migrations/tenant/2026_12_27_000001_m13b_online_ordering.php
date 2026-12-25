<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** M13b online ordering (docs/m13-spec.md §b, decisions 1–8): branch settings, delivery zones, online orders over POS orders, append-only events. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_order_settings', function (Blueprint $t) {
            $t->uuid('branch_id')->primary();
            $t->uuid('business_id');
            $t->string('public_slug', 60)->unique();
            $t->boolean('enabled')->default(false);
            $t->boolean('accepting_orders')->default(true);
            $t->boolean('pickup_enabled')->default(true);
            $t->boolean('delivery_enabled')->default(false);
            $t->decimal('minimum_order', 12, 2)->default(0);
            $t->unsignedSmallInteger('pickup_prep_minutes')->default(20);
            $t->unsignedSmallInteger('delivery_minutes')->default(45);
            $t->foreignUuid('updated_by')->nullable()->constrained('users');
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->index('updated_by');
        });
        DB::statement("ALTER TABLE online_order_settings ADD CONSTRAINT online_order_settings_check CHECK (
            public_slug ~ '^[a-z0-9]([a-z0-9-]{1,58}[a-z0-9])$'
            AND minimum_order >= 0 AND minimum_order <= 1000000
            AND pickup_prep_minutes BETWEEN 0 AND 600 AND delivery_minutes BETWEEN 0 AND 600)");

        Schema::create('delivery_zones', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->string('name', 80);
            $t->decimal('delivery_fee', 12, 2)->default(0);
            $t->decimal('minimum_order', 12, 2)->nullable();
            $t->string('boundary_description', 500)->nullable();
            $t->string('status', 10)->default('active');
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->unique(['id', 'branch_id']);
            $t->index(['branch_id', 'status', 'sort_order']);
        });
        DB::statement("ALTER TABLE delivery_zones ADD CONSTRAINT delivery_zones_check CHECK (
            status IN ('active','archived') AND length(trim(name)) > 0
            AND delivery_fee >= 0 AND delivery_fee <= 100000
            AND (minimum_order IS NULL OR (minimum_order >= 0 AND minimum_order <= 1000000)))");
        DB::statement("CREATE UNIQUE INDEX delivery_zones_active_name_unique ON delivery_zones (branch_id, lower(name)) WHERE status = 'active'");

        Schema::create('online_orders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('order_id');
            $t->string('fulfilment', 10);
            $t->uuid('delivery_zone_id')->nullable();
            $t->string('online_status', 20)->default('pending');
            $t->string('customer_first_name', 40);
            $t->string('customer_phone', 20);
            $t->string('idempotency_key', 64);
            $t->string('tracking_token_hash', 64)->unique();
            $t->text('tracking_token_encrypted');
            $t->timestampTz('eta_at')->nullable();
            $t->string('reason', 255)->nullable();
            $t->uuid('rider_employee_id')->nullable();
            $t->timestampTz('rider_assigned_at')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['order_id', 'branch_id'])->references(['id', 'branch_id'])->on('orders');
            $t->foreign(['delivery_zone_id', 'branch_id'])->references(['id', 'branch_id'])->on('delivery_zones');
            $t->foreign(['rider_employee_id', 'business_id'])->references(['id', 'business_id'])->on('employees');
            $t->unique('order_id');
            $t->unique(['id', 'branch_id']);
            $t->unique(['branch_id', 'idempotency_key']);
            $t->index(['branch_id', 'online_status', 'created_at']);
            $t->index(['branch_id', 'created_at']);
            $t->index('delivery_zone_id');
            $t->index('rider_employee_id');
        });
        DB::statement("ALTER TABLE online_orders ADD CONSTRAINT online_orders_check CHECK (
            fulfilment IN ('pickup','delivery')
            AND online_status IN ('pending','accepted','preparing','ready','out_for_delivery','delivered','completed','rejected','cancelled')
            AND (fulfilment = 'delivery' OR (delivery_zone_id IS NULL AND rider_employee_id IS NULL AND online_status NOT IN ('out_for_delivery','delivered')))
            AND (fulfilment = 'pickup' OR (delivery_zone_id IS NOT NULL AND online_status <> 'completed'))
            AND (online_status NOT IN ('rejected','cancelled') OR reason IS NOT NULL)
            AND ((rider_employee_id IS NULL) = (rider_assigned_at IS NULL))
            AND length(trim(customer_first_name)) > 0)");

        Schema::create('online_order_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('branch_id');
            $t->uuid('online_order_id');
            $t->string('type', 20);
            $t->string('from_status', 20)->nullable();
            $t->string('to_status', 20)->nullable();
            $t->string('reason', 255)->nullable();
            $t->uuid('rider_employee_id')->nullable();
            $t->foreignUuid('user_id')->nullable()->constrained('users');
            $t->timestampTz('created_at');
            $t->foreign(['online_order_id', 'branch_id'])->references(['id', 'branch_id'])->on('online_orders');
            $t->index(['online_order_id', 'created_at']);
            $t->index('user_id');
        });
        DB::statement("ALTER TABLE online_order_events ADD CONSTRAINT online_order_events_check CHECK (type IN ('placed','status','rider'))");
        DB::statement('CREATE TRIGGER online_order_events_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON online_order_events FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change()');

        DB::statement('ALTER TABLE order_lines DROP CONSTRAINT order_lines_source_check');
        DB::statement("ALTER TABLE order_lines ADD CONSTRAINT order_lines_source_check CHECK (source IN ('pos','qr','online'))");
        // A customer places online orders: no staff user opens them or records their first status.
        DB::statement('ALTER TABLE orders ALTER COLUMN opened_by DROP NOT NULL');
        DB::statement('ALTER TABLE order_status_history ALTER COLUMN changed_by DROP NOT NULL');
        // Only pickup/delivery orders (the online channel) may lack a staff opener.
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_opened_by_check CHECK (opened_by IS NOT NULL OR order_type IN ('pickup','delivery'))");
        // Decision: items opt in to the `online` channel; existing items keep their channels.
        DB::statement('ALTER TABLE menu_items DROP CONSTRAINT menu_items_channels_check');
        DB::statement("ALTER TABLE menu_items ADD CONSTRAINT menu_items_channels_check CHECK (jsonb_typeof(channels) = 'array' AND jsonb_array_length(channels) > 0 AND channels <@ '[\"pos\",\"qr\",\"online\"]'::jsonb)");
    }

    public function down(): void
    {
        // opened_by / changed_by stay nullable: customer-placed orders and their history rows outlive this rollback.
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_opened_by_check');
        DB::statement('ALTER TABLE menu_items DROP CONSTRAINT menu_items_channels_check');
        DB::statement("UPDATE menu_items SET channels = channels - 'online' WHERE channels @> '[\"online\"]'::jsonb");
        DB::statement("UPDATE menu_items SET channels = '[\"pos\"]'::jsonb WHERE jsonb_array_length(channels) = 0");
        DB::statement("ALTER TABLE menu_items ADD CONSTRAINT menu_items_channels_check CHECK (jsonb_typeof(channels) = 'array' AND jsonb_array_length(channels) > 0 AND channels <@ '[\"pos\",\"qr\"]'::jsonb)");
        DB::statement('ALTER TABLE order_lines DROP CONSTRAINT order_lines_source_check');
        DB::statement("UPDATE order_lines SET source = 'pos' WHERE source = 'online'");
        DB::statement("ALTER TABLE order_lines ADD CONSTRAINT order_lines_source_check CHECK (source IN ('pos','qr'))");
        Schema::dropIfExists('online_order_events');
        Schema::dropIfExists('online_orders');
        Schema::dropIfExists('delivery_zones');
        Schema::dropIfExists('online_order_settings');
    }
};
