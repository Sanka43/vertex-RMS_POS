<?php

use App\Modules\Inventory\DefaultUnits;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M7 basic inventory (spec §6.9 limited by §17.1; docs/m7-spec.md + "Amendments after code review").
 * Same-business / same-branch rules are composite foreign keys. No cascading deletes.
 * stock_movements is the append-only ledger, stock_balances its projection.
 */
return new class extends Migration
{
    private const APPEND_ONLY = ['stock_movements', 'stock_adjustment_items'];

    private const TABLES = ['inventory_sale_applications', 'menu_item_stock_links', 'stock_adjustment_items', 'stock_adjustments',
        'branch_adjustment_sequences', 'stock_movements', 'stock_balances', 'inventory_item_branch_settings', 'inventory_items',
        'inventory_categories', 'units_of_measure'];

    public function up(): void
    {
        Schema::create('units_of_measure', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->string('name', 40);
            $t->string('abbreviation', 10);
            $t->string('unit_type', 10);
            $t->timestampsTz();
            $t->foreign('business_id')->references('id')->on('businesses');
            $t->unique(['id', 'business_id']);
        });
        DB::statement("ALTER TABLE units_of_measure ADD CONSTRAINT units_of_measure_type_check CHECK (unit_type IN ('weight','volume','count'))");
        DB::statement('CREATE UNIQUE INDEX units_of_measure_abbreviation_unique ON units_of_measure (business_id, lower(abbreviation))');

        Schema::create('inventory_categories', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->string('name', 80);
            $t->uuid('parent_id')->nullable();
            $t->timestampsTz();
            $t->foreign('business_id')->references('id')->on('businesses');
            $t->unique(['id', 'business_id']);
            $t->foreign(['parent_id', 'business_id'])->references(['id', 'business_id'])->on('inventory_categories');
            $t->index('parent_id');
        });
        DB::statement('ALTER TABLE inventory_categories ADD CONSTRAINT inventory_categories_parent_check CHECK (parent_id IS NULL OR parent_id <> id)');
        DB::statement('CREATE UNIQUE INDEX inventory_categories_name_unique ON inventory_categories (business_id, lower(name))');

        Schema::create('inventory_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->string('item_code', 40);
            $t->string('name', 150);
            $t->uuid('category_id')->nullable();
            $t->uuid('base_unit_id');
            $t->decimal('minimum_stock', 14, 3)->default(0);
            $t->string('status', 10)->default('active');
            $t->timestampsTz();
            $t->foreign('business_id')->references('id')->on('businesses');
            $t->foreign(['category_id', 'business_id'])->references(['id', 'business_id'])->on('inventory_categories');
            $t->foreign(['base_unit_id', 'business_id'])->references(['id', 'business_id'])->on('units_of_measure');
            $t->unique(['business_id', 'item_code']);
            $t->unique(['id', 'business_id']);
            $t->index('category_id');
            $t->index('base_unit_id');
            $t->index(['business_id', 'status', 'name']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE inventory_items
              ADD CONSTRAINT inventory_items_status_check CHECK (status IN ('active','inactive')),
              ADD CONSTRAINT inventory_items_minimum_stock_check CHECK (minimum_stock >= 0);
        SQL);

        Schema::create('inventory_item_branch_settings', function (Blueprint $t) {
            $t->uuid('inventory_item_id');
            $t->uuid('branch_id');
            $t->uuid('business_id');
            $t->decimal('reorder_level', 14, 3)->default(0);
            $t->decimal('reorder_quantity', 14, 3)->nullable();
            $t->timestampsTz();
            $t->primary(['inventory_item_id', 'branch_id']);
            $t->foreign(['inventory_item_id', 'business_id'])->references(['id', 'business_id'])->on('inventory_items');
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->index('branch_id');
        });
        DB::statement('ALTER TABLE inventory_item_branch_settings ADD CONSTRAINT inventory_item_branch_settings_check
            CHECK (reorder_level >= 0 AND (reorder_quantity IS NULL OR reorder_quantity > 0))');

        // Projection of stock_movements. Negative on-hand is allowed (a sale is never refused). Lock FOR UPDATE before changing.
        Schema::create('stock_balances', function (Blueprint $t) {
            $t->uuid('inventory_item_id');
            $t->uuid('branch_id');
            $t->uuid('business_id');
            $t->decimal('quantity_on_hand', 14, 3)->default(0);
            $t->timestampTz('updated_at')->useCurrent();
            $t->primary(['inventory_item_id', 'branch_id']);
            $t->foreign(['inventory_item_id', 'business_id'])->references(['id', 'business_id'])->on('inventory_items');
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->index('branch_id');
        });

        Schema::create('stock_movements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('inventory_item_id');
            $t->uuid('branch_id');
            $t->string('movement_type', 20);
            $t->decimal('quantity', 14, 3);
            $t->string('reference_type', 30)->nullable(); // polymorphic: order, refund, stock_adjustment (no FK)
            $t->uuid('reference_id')->nullable();
            $t->string('reason')->nullable();
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('created_at')->useCurrent();
            $t->foreign(['inventory_item_id', 'business_id'])->references(['id', 'business_id'])->on('inventory_items');
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->index(['inventory_item_id', 'branch_id', 'created_at']);
            $t->index(['branch_id', 'created_at']);
            $t->index(['reference_type', 'reference_id']);
            $t->index('created_by');
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE stock_movements
              ADD CONSTRAINT stock_movements_type_check CHECK (movement_type IN ('sale','sale_reversal','adjustment','opening')),
              ADD CONSTRAINT stock_movements_quantity_check CHECK (quantity <> 0),
              ADD CONSTRAINT stock_movements_reference_check CHECK ((reference_type IS NULL) = (reference_id IS NULL)
                  AND (movement_type NOT IN ('sale','sale_reversal') OR reference_id IS NOT NULL));
        SQL);
        // Second idempotency guard beside inventory_sale_applications: one sale row per order and item.
        // sale_reversal is keyed per refund (reference = refund), so partial refunds each get their own row.
        DB::statement("CREATE UNIQUE INDEX stock_movements_sale_unique ON stock_movements (reference_id, inventory_item_id, movement_type)
            WHERE movement_type IN ('sale','sale_reversal')");

        Schema::create('branch_adjustment_sequences', function (Blueprint $t) {
            $t->foreignUuid('branch_id')->primary()->constrained('branches');
            $t->integer('last_adjustment_number')->default(0);
        });

        Schema::create('stock_adjustments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->string('adjustment_number', 20);
            $t->string('adjustment_type', 10)->default('adjustment');
            $t->string('reason');
            $t->string('status', 10)->default('posted');
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('created_at')->useCurrent();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->unique(['branch_id', 'adjustment_number']);
            $t->index(['branch_id', 'created_at']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE stock_adjustments
              ADD CONSTRAINT stock_adjustments_status_check CHECK (status = 'posted'),
              ADD CONSTRAINT stock_adjustments_type_check CHECK (adjustment_type IN ('adjustment','opening')),
              ADD CONSTRAINT stock_adjustments_reason_check CHECK (length(btrim(reason)) >= 3);
        SQL);

        Schema::create('stock_adjustment_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('adjustment_id')->constrained('stock_adjustments');
            $t->foreignUuid('inventory_item_id')->constrained('inventory_items');
            $t->decimal('quantity_before', 14, 3);
            $t->decimal('quantity_after', 14, 3);
            $t->timestampTz('created_at')->useCurrent();
            $t->unique(['adjustment_id', 'inventory_item_id']);
            $t->index('inventory_item_id');
        });
        DB::statement('ALTER TABLE stock_adjustment_items ADD CONSTRAINT stock_adjustment_items_change_check CHECK (quantity_after <> quantity_before)');

        // One link set per menu item, used in every branch and for every variant (amendments).
        Schema::create('menu_item_stock_links', function (Blueprint $t) {
            $t->uuid('menu_item_id');
            $t->uuid('inventory_item_id');
            $t->uuid('business_id');
            $t->decimal('quantity_per_sale', 14, 3);
            $t->timestampsTz();
            $t->primary(['menu_item_id', 'inventory_item_id']);
            $t->foreign(['menu_item_id', 'business_id'])->references(['id', 'business_id'])->on('menu_items');
            $t->foreign(['inventory_item_id', 'business_id'])->references(['id', 'business_id'])->on('inventory_items');
            $t->index('inventory_item_id');
        });
        DB::statement('ALTER TABLE menu_item_stock_links ADD CONSTRAINT menu_item_stock_links_quantity_check CHECK (quantity_per_sale > 0)');

        // Idempotency guard: an order deducts once.
        Schema::create('inventory_sale_applications', function (Blueprint $t) {
            $t->uuid('order_id')->primary();
            $t->uuid('branch_id');
            $t->timestampTz('applied_at')->useCurrent();
            $t->timestampTz('reversed_at')->nullable();
            $t->foreign(['order_id', 'branch_id'])->references(['id', 'branch_id'])->on('orders');
            $t->index('branch_id');
        });

        foreach (self::APPEND_ONLY as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON {$table}
                FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change()");
        }
        DB::unprepared('CREATE TRIGGER stock_adjustments_no_delete BEFORE DELETE OR TRUNCATE ON stock_adjustments
            FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change()');

        // Businesses created before M7 get the default units; new ones get them from DefaultUnits::seed().
        foreach (DB::table('businesses')->pluck('id') as $businessId) {
            DefaultUnits::seed($businessId, DB::getDefaultConnection());
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::dropIfExists($name);
        }
    }
};
