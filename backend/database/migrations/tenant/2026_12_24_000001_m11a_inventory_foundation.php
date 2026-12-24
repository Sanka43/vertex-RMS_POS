<?php

use App\Modules\Inventory\DefaultUnits;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M11a inventory foundation (docs/m11-spec.md decisions 2–4 + §a): stores per branch, item types and standard cost,
 * per-item units and global conversions, wastage, stock counts. Existing balances and movements move to each branch's
 * default store (backfill), then location_id is NOT NULL.
 */
return new class extends Migration
{
    private const TYPES = "'sale','sale_reversal','adjustment','opening','wastage','count_variance','transfer_out','transfer_in','purchase','purchase_return','production'";

    public function up(): void
    {
        Schema::create('inventory_locations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->string('name', 80);
            $t->boolean('is_default')->default(false);
            $t->string('status', 10)->default('active');
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->unique(['id', 'branch_id']);
            $t->index('branch_id');
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE inventory_locations
              ADD CONSTRAINT inventory_locations_status_check CHECK (status IN ('active','inactive')),
              ADD CONSTRAINT inventory_locations_default_active_check CHECK (NOT is_default OR status = 'active');
            CREATE UNIQUE INDEX inventory_locations_one_default ON inventory_locations (branch_id) WHERE is_default;
            CREATE UNIQUE INDEX inventory_locations_name_unique ON inventory_locations (branch_id, lower(name));
            INSERT INTO inventory_locations (id, business_id, branch_id, name, is_default, status, created_at, updated_at)
              SELECT gen_random_uuid(), business_id, id, 'Main store', true, 'active', now(), now() FROM branches;
        SQL);

        Schema::table('inventory_items', function (Blueprint $t) {
            $t->string('item_type', 20)->default('ingredient');
            $t->decimal('standard_cost', 14, 4)->nullable();
        });
        DB::statement("ALTER TABLE inventory_items ADD CONSTRAINT inventory_items_type_check
            CHECK (item_type IN ('ingredient','raw_material','packaging','finished_product')),
            ADD CONSTRAINT inventory_items_standard_cost_check CHECK (standard_cost IS NULL OR standard_cost >= 0)");

        Schema::table('branches', function (Blueprint $t) {
            $t->decimal('count_approval_threshold', 14, 2)->default(0);
        });
        DB::statement('ALTER TABLE branches ADD CONSTRAINT branches_count_approval_threshold_check CHECK (count_approval_threshold >= 0)');

        // Balances: PK (item, branch) → (item, location); branch_id stays for scope queries.
        DB::unprepared(<<<'SQL'
            ALTER TABLE stock_balances ADD COLUMN location_id uuid;
            UPDATE stock_balances b SET location_id = l.id FROM inventory_locations l WHERE l.branch_id = b.branch_id AND l.is_default;
            ALTER TABLE stock_balances ALTER COLUMN location_id SET NOT NULL,
              DROP CONSTRAINT stock_balances_pkey,
              ADD PRIMARY KEY (inventory_item_id, location_id),
              ADD CONSTRAINT stock_balances_location_foreign FOREIGN KEY (location_id, branch_id) REFERENCES inventory_locations (id, branch_id);
            CREATE INDEX stock_balances_location_id_index ON stock_balances (location_id);
            CREATE INDEX stock_balances_item_branch_index ON stock_balances (inventory_item_id, branch_id);

            ALTER TABLE stock_movements ADD COLUMN location_id uuid;
            ALTER TABLE stock_movements DISABLE TRIGGER stock_movements_append_only;
            UPDATE stock_movements m SET location_id = l.id FROM inventory_locations l WHERE l.branch_id = m.branch_id AND l.is_default;
            ALTER TABLE stock_movements ENABLE TRIGGER stock_movements_append_only;
            ALTER TABLE stock_movements ALTER COLUMN location_id SET NOT NULL,
              ADD CONSTRAINT stock_movements_location_foreign FOREIGN KEY (location_id, branch_id) REFERENCES inventory_locations (id, branch_id),
              DROP CONSTRAINT stock_movements_type_check;
            CREATE INDEX stock_movements_item_location_index ON stock_movements (inventory_item_id, location_id, created_at);
        SQL);
        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_type_check CHECK (movement_type IN ('.self::TYPES.'))');

        // Per-item extra units (decision 4) and business-wide conversions (g↔kg, ml↔l).
        Schema::create('inventory_item_units', function (Blueprint $t) {
            $t->uuid('inventory_item_id');
            $t->uuid('unit_id');
            $t->uuid('business_id');
            $t->decimal('factor_to_base', 18, 6);
            $t->timestampsTz();
            $t->primary(['inventory_item_id', 'unit_id']);
            $t->foreign(['inventory_item_id', 'business_id'])->references(['id', 'business_id'])->on('inventory_items');
            $t->foreign(['unit_id', 'business_id'])->references(['id', 'business_id'])->on('units_of_measure');
            $t->index('unit_id');
        });
        DB::statement('ALTER TABLE inventory_item_units ADD CONSTRAINT inventory_item_units_factor_check CHECK (factor_to_base > 0)');

        Schema::create('unit_conversions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('from_unit_id');
            $t->uuid('to_unit_id');
            $t->decimal('factor', 18, 6);
            $t->timestampsTz();
            $t->foreign(['from_unit_id', 'business_id'])->references(['id', 'business_id'])->on('units_of_measure');
            $t->foreign(['to_unit_id', 'business_id'])->references(['id', 'business_id'])->on('units_of_measure');
            $t->unique(['from_unit_id', 'to_unit_id']);
            $t->index('to_unit_id');
        });
        DB::statement('ALTER TABLE unit_conversions ADD CONSTRAINT unit_conversions_check CHECK (factor > 0 AND from_unit_id <> to_unit_id)');

        Schema::create('inventory_document_sequences', function (Blueprint $t) {
            $t->foreignUuid('branch_id')->constrained('branches');
            $t->string('kind', 20);
            $t->integer('last_number')->default(0);
            $t->primary(['branch_id', 'kind']);
        });

        Schema::create('wastage_records', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('location_id');
            $t->string('wastage_number', 20);
            $t->string('reason', 20);
            $t->string('note')->nullable();
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('created_at')->useCurrent();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['location_id', 'branch_id'])->references(['id', 'branch_id'])->on('inventory_locations');
            $t->unique(['branch_id', 'wastage_number']);
            $t->index(['branch_id', 'created_at']);
            $t->index('location_id');
            $t->index('created_by');
        });
        DB::statement("ALTER TABLE wastage_records ADD CONSTRAINT wastage_records_reason_check
            CHECK (reason IN ('expired','spoiled','prep_loss','dropped','other') AND (reason <> 'other' OR length(btrim(coalesce(note, ''))) >= 3))");

        Schema::create('wastage_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('wastage_id')->constrained('wastage_records');
            $t->foreignUuid('inventory_item_id')->constrained('inventory_items');
            $t->decimal('quantity', 14, 3);
            $t->foreignUuid('unit_id')->constrained('units_of_measure');
            $t->decimal('base_quantity', 14, 3);
            $t->timestampTz('created_at')->useCurrent();
            $t->unique(['wastage_id', 'inventory_item_id']);
            $t->index('inventory_item_id');
            $t->index('unit_id');
        });
        DB::statement('ALTER TABLE wastage_items ADD CONSTRAINT wastage_items_quantity_check CHECK (quantity > 0 AND base_quantity > 0)');

        Schema::create('stock_counts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('location_id');
            $t->string('count_number', 20);
            $t->string('status', 10)->default('draft');
            $t->string('note')->nullable();
            $t->foreignUuid('counted_by')->constrained('users');
            $t->timestampTz('submitted_at')->nullable();
            $t->foreignUuid('posted_by')->nullable()->constrained('users');
            $t->timestampTz('posted_at')->nullable();
            $t->decimal('variance_value', 14, 2)->nullable();
            $t->timestampTz('cancelled_at')->nullable();
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['location_id', 'branch_id'])->references(['id', 'branch_id'])->on('inventory_locations');
            $t->unique(['branch_id', 'count_number']);
            $t->index(['branch_id', 'status', 'created_at']);
            $t->index('location_id');
        });
        DB::statement("ALTER TABLE stock_counts ADD CONSTRAINT stock_counts_status_check CHECK (status IN ('draft','submitted','posted','cancelled')),
            ADD CONSTRAINT stock_counts_posted_check CHECK ((status = 'posted') = (posted_at IS NOT NULL AND posted_by IS NOT NULL))");

        Schema::create('stock_count_lines', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('count_id')->constrained('stock_counts');
            $t->foreignUuid('inventory_item_id')->constrained('inventory_items');
            $t->decimal('system_qty', 14, 3);
            $t->decimal('counted_quantity', 14, 3)->nullable(); // as entered, in unit_id
            $t->foreignUuid('unit_id')->nullable()->constrained('units_of_measure');
            $t->decimal('counted_qty', 14, 3)->nullable(); // base unit
            $t->decimal('variance', 14, 3)->nullable();
            $t->timestampsTz();
            $t->unique(['count_id', 'inventory_item_id']);
            $t->index('inventory_item_id');
        });
        DB::statement('ALTER TABLE stock_count_lines ADD CONSTRAINT stock_count_lines_counted_check
            CHECK ((counted_qty IS NULL) = (counted_quantity IS NULL) AND (counted_qty IS NULL OR counted_qty >= 0))');

        foreach (['wastage_records', 'wastage_items'] as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON {$table}
                FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change()");
        }
        DB::unprepared('CREATE TRIGGER stock_counts_no_delete BEFORE DELETE OR TRUNCATE ON stock_counts
            FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change()');

        foreach (DB::table('businesses')->pluck('id') as $businessId) {
            DefaultUnits::seedConversions($businessId, DB::getDefaultConnection());
        }
    }

    public function down(): void
    {
        foreach (['stock_count_lines', 'stock_counts', 'wastage_items', 'wastage_records', 'inventory_document_sequences', 'unit_conversions', 'inventory_item_units'] as $t) {
            Schema::dropIfExists($t);
        }
        DB::unprepared(<<<'SQL'
            ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_type_check;
            ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_type_check CHECK (movement_type IN ('sale','sale_reversal','adjustment','opening'));
            ALTER TABLE stock_movements DROP COLUMN location_id;
            DROP INDEX stock_balances_item_branch_index;
            ALTER TABLE stock_balances DROP CONSTRAINT stock_balances_pkey, DROP COLUMN location_id;
            ALTER TABLE stock_balances ADD PRIMARY KEY (inventory_item_id, branch_id);
            ALTER TABLE branches DROP CONSTRAINT branches_count_approval_threshold_check, DROP COLUMN count_approval_threshold;
            ALTER TABLE inventory_items DROP COLUMN item_type, DROP COLUMN standard_cost;
        SQL);
        Schema::dropIfExists('inventory_locations');
    }
};
