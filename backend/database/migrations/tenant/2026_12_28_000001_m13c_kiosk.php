<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** M13c self-service kiosk (docs/m13-spec.md §c, decisions 1–6): paired devices, branch kiosk settings, kiosk orders over POS orders. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kiosks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->string('kiosk_code', 20);
            $t->string('name', 80);
            $t->string('status', 10)->default('active');
            $t->string('token_hash', 64)->nullable()->unique();
            $t->timestampTz('paired_at')->nullable();
            $t->timestampTz('last_seen_at')->nullable();
            $t->foreignUuid('created_by')->nullable()->constrained('users');
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->unique(['id', 'branch_id']);
            $t->index('created_by');
        });
        DB::statement("ALTER TABLE kiosks ADD CONSTRAINT kiosks_check CHECK (
            status IN ('active','disabled') AND kiosk_code ~ '^[A-Za-z0-9-]{1,20}$' AND length(trim(name)) > 0
            AND ((token_hash IS NULL) = (paired_at IS NULL)))");
        DB::statement('CREATE UNIQUE INDEX kiosks_code_unique ON kiosks (branch_id, lower(kiosk_code))');

        Schema::create('kiosk_settings', function (Blueprint $t) {
            $t->uuid('branch_id')->primary();
            $t->uuid('business_id');
            $t->string('send_to_kitchen', 12)->default('on_payment');
            $t->unsignedSmallInteger('unpaid_timeout_min')->default(30);
            $t->foreignUuid('updated_by')->nullable()->constrained('users');
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->index('updated_by');
        });
        DB::statement("ALTER TABLE kiosk_settings ADD CONSTRAINT kiosk_settings_check CHECK (
            send_to_kitchen IN ('on_payment','on_place') AND unpaid_timeout_min BETWEEN 5 AND 240)");

        Schema::table('orders', function (Blueprint $t) {
            $t->uuid('kiosk_id')->nullable();
            $t->foreign(['kiosk_id', 'branch_id'])->references(['id', 'branch_id'])->on('kiosks');
        });
        // Kiosk orders are a small slice of orders: partial indexes keep the FK lookup and the expiry sweep cheap.
        DB::statement('CREATE INDEX orders_kiosk_id_index ON orders (kiosk_id) WHERE kiosk_id IS NOT NULL');
        DB::statement("CREATE INDEX orders_kiosk_unpaid_index ON orders (branch_id, created_at) WHERE kiosk_id IS NOT NULL AND status IN ('open','billed')");
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_id_kiosk_unique UNIQUE (id, kiosk_id)');

        Schema::create('kiosk_orders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('kiosk_id');
            $t->uuid('order_id');
            $t->string('dining', 10);
            $t->string('customer_first_name', 40)->nullable();
            $t->string('idempotency_key', 64);
            $t->timestampTz('kitchen_sent_at')->nullable();
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['kiosk_id', 'branch_id'])->references(['id', 'branch_id'])->on('kiosks');
            $t->foreign(['order_id', 'branch_id'])->references(['id', 'branch_id'])->on('orders');
            // The order must carry the same kiosk_id, so the two rows cannot disagree.
            $t->foreign(['order_id', 'kiosk_id'])->references(['id', 'kiosk_id'])->on('orders');
            $t->unique('order_id');
            $t->unique(['kiosk_id', 'idempotency_key']);
            $t->index(['branch_id', 'created_at']);
        });
        DB::statement("ALTER TABLE kiosk_orders ADD CONSTRAINT kiosk_orders_check CHECK (dining IN ('takeaway','eat_in') AND length(idempotency_key) >= 16)");

        // Kiosk orders are placed by a customer (no staff opener); eat-in kiosk orders are dine_in without a table (decision 3).
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_opened_by_check');
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_opened_by_check CHECK (opened_by IS NOT NULL OR order_type IN ('pickup','delivery') OR kiosk_id IS NOT NULL)");
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_table_check');
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_table_check CHECK ((order_type = 'dine_in') = (table_id IS NOT NULL)
            OR (kiosk_id IS NOT NULL AND order_type = 'dine_in' AND table_id IS NULL))");
        DB::statement('ALTER TABLE order_lines DROP CONSTRAINT order_lines_source_check');
        DB::statement("ALTER TABLE order_lines ADD CONSTRAINT order_lines_source_check CHECK (source IN ('pos','qr','online','kiosk'))");
        DB::statement('ALTER TABLE menu_items DROP CONSTRAINT menu_items_channels_check');
        DB::statement("ALTER TABLE menu_items ADD CONSTRAINT menu_items_channels_check CHECK (jsonb_typeof(channels) = 'array' AND jsonb_array_length(channels) > 0 AND channels <@ '[\"pos\",\"qr\",\"online\",\"kiosk\"]'::jsonb)");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE menu_items DROP CONSTRAINT menu_items_channels_check');
        DB::statement("UPDATE menu_items SET channels = channels - 'kiosk' WHERE channels @> '[\"kiosk\"]'::jsonb");
        DB::statement("UPDATE menu_items SET channels = '[\"pos\"]'::jsonb WHERE jsonb_array_length(channels) = 0");
        DB::statement("ALTER TABLE menu_items ADD CONSTRAINT menu_items_channels_check CHECK (jsonb_typeof(channels) = 'array' AND jsonb_array_length(channels) > 0 AND channels <@ '[\"pos\",\"qr\",\"online\"]'::jsonb)");
        DB::statement('ALTER TABLE order_lines DROP CONSTRAINT order_lines_source_check');
        DB::statement("UPDATE order_lines SET source = 'pos' WHERE source = 'kiosk'");
        DB::statement("ALTER TABLE order_lines ADD CONSTRAINT order_lines_source_check CHECK (source IN ('pos','qr','online'))");
        // Kiosk orders outlive the rollback: they keep their (now unchecked) shape, so the old checks come back NOT VALID.
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_table_check');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_opened_by_check');
        Schema::dropIfExists('kiosk_orders');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_id_kiosk_unique');
        DB::statement('DROP INDEX IF EXISTS orders_kiosk_unpaid_index');
        DB::statement('DROP INDEX IF EXISTS orders_kiosk_id_index');
        DB::statement('ALTER TABLE orders DROP COLUMN kiosk_id'); // drops its FK and any remaining index with it
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_table_check CHECK ((order_type = 'dine_in') = (table_id IS NOT NULL)) NOT VALID");
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_opened_by_check CHECK (opened_by IS NOT NULL OR order_type IN ('pickup','delivery')) NOT VALID");
        Schema::dropIfExists('kiosk_settings');
        Schema::dropIfExists('kiosks');
    }
};
