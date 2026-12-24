<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M11d inventory+ (docs/m11-spec.md decision 5 + slice d): weighted average cost per store balance, cost on every movement,
 * batch number + expiry on goods receipt lines, store↔store and branch↔branch transfers (`transfer_out` / `transfer_in`),
 * prep recipe output items and production records (`production`). Transfers, production and their lines are append-only
 * except the transfer status columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_balances', function (Blueprint $t) {
            $t->decimal('avg_unit_cost', 14, 4)->nullable();
        });
        Schema::table('stock_movements', function (Blueprint $t) {
            $t->decimal('unit_cost', 14, 4)->nullable();
        });
        Schema::table('goods_receipt_items', function (Blueprint $t) {
            $t->string('batch_number', 40)->nullable();
            $t->date('expiry_date')->nullable();
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE stock_balances ADD CONSTRAINT stock_balances_avg_cost_check CHECK (avg_unit_cost IS NULL OR avg_unit_cost >= 0);
            ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_unit_cost_check CHECK (unit_cost IS NULL OR unit_cost >= 0);
            CREATE INDEX goods_receipt_items_expiry_index ON goods_receipt_items (inventory_item_id, expiry_date) WHERE expiry_date IS NOT NULL;
        SQL);

        Schema::table('recipes', function (Blueprint $t) {
            $t->foreignUuid('output_item_id')->nullable()->constrained('inventory_items');
        });
        DB::statement("ALTER TABLE recipes ADD CONSTRAINT recipes_output_check CHECK (output_item_id IS NULL OR kind = 'prep')");

        Schema::create('stock_transfers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('from_branch_id');
            $t->uuid('from_location_id');
            $t->uuid('to_branch_id');
            $t->uuid('to_location_id');
            $t->string('transfer_number', 20);
            $t->string('status', 12);
            $t->string('note')->nullable();
            $t->decimal('total_cost', 14, 2)->default(0);
            $t->foreignUuid('created_by')->constrained('users');
            $t->foreignUuid('received_by')->nullable()->constrained('users');
            $t->timestampTz('received_at')->nullable();
            $t->foreignUuid('cancelled_by')->nullable()->constrained('users');
            $t->timestampTz('cancelled_at')->nullable();
            $t->timestampsTz();
            $t->foreign(['from_branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['to_branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['from_location_id', 'from_branch_id'])->references(['id', 'branch_id'])->on('inventory_locations');
            $t->foreign(['to_location_id', 'to_branch_id'])->references(['id', 'branch_id'])->on('inventory_locations');
            $t->unique(['from_branch_id', 'transfer_number']);
            $t->index(['from_branch_id', 'created_at']);
            $t->index(['to_branch_id', 'status']);
            $t->index('from_location_id');
            $t->index('to_location_id');
        });
        DB::statement("ALTER TABLE stock_transfers ADD CONSTRAINT stock_transfers_check
            CHECK (status IN ('in_transit','received','cancelled') AND from_location_id <> to_location_id AND total_cost >= 0)");
        DB::unprepared('CREATE TRIGGER stock_transfers_no_delete BEFORE DELETE OR TRUNCATE ON stock_transfers FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change()');

        Schema::create('stock_transfer_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('stock_transfer_id')->constrained('stock_transfers');
            $t->foreignUuid('inventory_item_id')->constrained('inventory_items');
            $t->decimal('quantity', 14, 3);
            $t->foreignUuid('unit_id')->constrained('units_of_measure');
            $t->decimal('base_quantity', 14, 3);
            $t->decimal('base_unit_cost', 14, 4);
            $t->timestampTz('created_at')->useCurrent();
            $t->unique(['stock_transfer_id', 'inventory_item_id']);
            $t->index('inventory_item_id');
            $t->index('unit_id');
        });
        DB::statement('ALTER TABLE stock_transfer_items ADD CONSTRAINT stock_transfer_items_check CHECK (quantity > 0 AND base_quantity > 0 AND base_unit_cost >= 0)');

        Schema::create('production_records', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('location_id');
            $t->string('production_number', 20);
            $t->foreignUuid('recipe_id')->constrained('recipes');
            $t->foreignUuid('output_item_id')->constrained('inventory_items');
            $t->decimal('output_quantity', 14, 3);
            $t->decimal('total_cost', 14, 2);
            $t->decimal('output_unit_cost', 14, 4);
            $t->string('note')->nullable();
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('created_at')->useCurrent();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['location_id', 'branch_id'])->references(['id', 'branch_id'])->on('inventory_locations');
            $t->unique(['branch_id', 'production_number']);
            $t->index(['branch_id', 'created_at']);
            $t->index('location_id');
        });
        DB::statement('ALTER TABLE production_records ADD CONSTRAINT production_records_check CHECK (output_quantity > 0 AND total_cost >= 0 AND output_unit_cost >= 0)');

        Schema::create('production_record_inputs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('production_record_id')->constrained('production_records');
            $t->foreignUuid('inventory_item_id')->constrained('inventory_items');
            $t->decimal('base_quantity', 14, 3);
            $t->decimal('base_unit_cost', 14, 4);
            $t->decimal('line_cost', 14, 2);
            $t->unique(['production_record_id', 'inventory_item_id']);
            $t->index('inventory_item_id');
        });
        DB::statement('ALTER TABLE production_record_inputs ADD CONSTRAINT production_record_inputs_check CHECK (base_quantity > 0 AND base_unit_cost >= 0)');

        foreach (['stock_transfer_items', 'production_records', 'production_record_inputs'] as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON {$table}
                FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change()");
        }
    }

    public function down(): void
    {
        foreach (['production_record_inputs', 'production_records', 'stock_transfer_items', 'stock_transfers'] as $t) {
            Schema::dropIfExists($t);
        }
        DB::unprepared(<<<'SQL'
            ALTER TABLE recipes DROP CONSTRAINT recipes_output_check, DROP COLUMN output_item_id;
            DROP INDEX IF EXISTS goods_receipt_items_expiry_index;
            ALTER TABLE goods_receipt_items DROP COLUMN batch_number, DROP COLUMN expiry_date;
            ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_unit_cost_check, DROP COLUMN unit_cost;
            ALTER TABLE stock_balances DROP CONSTRAINT stock_balances_avg_cost_check, DROP COLUMN avg_unit_cost;
        SQL);
    }
};
