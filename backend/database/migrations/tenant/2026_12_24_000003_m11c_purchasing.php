<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M11c suppliers and purchasing (spec §6.11, docs/m11-spec.md decisions 5 + 8, §c): suppliers, purchase orders with approval,
 * goods receipts (stock in as `purchase` movements), supplier invoices + payments, supplier returns (`purchase_return`),
 * purchase cost history. A PO never moves stock; only GRNs and returns do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $t) {
            $t->decimal('po_approval_threshold', 14, 2)->default(0);
        });
        DB::statement('ALTER TABLE branches ADD CONSTRAINT branches_po_approval_threshold_check CHECK (po_approval_threshold >= 0)');

        Schema::create('suppliers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->string('supplier_code', 30);
            $t->string('name', 120);
            $t->string('contact_person', 120)->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('email', 150)->nullable();
            $t->string('address')->nullable();
            $t->string('tax_number', 40)->nullable();
            $t->integer('payment_terms_days')->default(0);
            $t->string('notes')->nullable();
            $t->string('status', 10)->default('active');
            $t->timestampsTz();
            $t->foreign('business_id')->references('id')->on('businesses');
            $t->unique(['id', 'business_id']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE suppliers ADD CONSTRAINT suppliers_status_check CHECK (status IN ('active','inactive')),
              ADD CONSTRAINT suppliers_terms_check CHECK (payment_terms_days BETWEEN 0 AND 365);
            CREATE UNIQUE INDEX suppliers_code_unique ON suppliers (business_id, lower(supplier_code));
        SQL);

        Schema::create('purchase_orders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('location_id');
            $t->uuid('supplier_id');
            $t->string('po_number', 20);
            $t->date('order_date');
            $t->date('expected_date')->nullable();
            $t->string('status', 20)->default('draft');
            $t->string('note')->nullable();
            $t->decimal('subtotal', 14, 2)->default(0);
            $t->decimal('tax_total', 14, 2)->default(0);
            $t->decimal('total', 14, 2)->default(0);
            $t->foreignUuid('created_by')->constrained('users');
            $t->foreignUuid('submitted_by')->nullable()->constrained('users');
            $t->timestampTz('submitted_at')->nullable();
            $t->foreignUuid('approved_by')->nullable()->constrained('users');
            $t->timestampTz('approved_at')->nullable();
            $t->string('rejection_note')->nullable();
            $t->timestampTz('cancelled_at')->nullable();
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['location_id', 'branch_id'])->references(['id', 'branch_id'])->on('inventory_locations');
            $t->foreign(['supplier_id', 'business_id'])->references(['id', 'business_id'])->on('suppliers');
            $t->unique(['branch_id', 'po_number']);
            $t->index(['branch_id', 'status', 'created_at']);
            $t->index('supplier_id');
            $t->index('location_id');
        });
        DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT purchase_orders_status_check
            CHECK (status IN ('draft','submitted','approved','partially_received','received','cancelled')),
            ADD CONSTRAINT purchase_orders_approved_check CHECK (status IN ('draft','submitted','cancelled') OR approved_at IS NOT NULL),
            ADD CONSTRAINT purchase_orders_totals_check CHECK (subtotal >= 0 AND tax_total >= 0 AND total = subtotal + tax_total)");
        DB::unprepared('CREATE TRIGGER purchase_orders_no_delete BEFORE DELETE OR TRUNCATE ON purchase_orders FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change()');

        Schema::create('purchase_order_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('purchase_order_id')->constrained('purchase_orders');
            $t->foreignUuid('inventory_item_id')->constrained('inventory_items');
            $t->decimal('quantity', 14, 3);            // as entered, in unit_id
            $t->foreignUuid('unit_id')->constrained('units_of_measure');
            $t->decimal('base_quantity', 14, 3);       // base unit
            $t->decimal('unit_cost', 14, 4);           // per entered unit
            $t->decimal('tax_amount', 14, 2)->default(0);
            $t->decimal('line_total', 14, 2);          // quantity × unit_cost, before tax
            $t->decimal('received_base_quantity', 14, 3)->default(0);
            $t->timestampsTz();
            $t->unique(['purchase_order_id', 'inventory_item_id']);
            $t->index('inventory_item_id');
            $t->index('unit_id');
        });
        DB::statement('ALTER TABLE purchase_order_items ADD CONSTRAINT purchase_order_items_check
            CHECK (quantity > 0 AND base_quantity > 0 AND unit_cost >= 0 AND tax_amount >= 0 AND line_total >= 0
              AND received_base_quantity >= 0 AND received_base_quantity <= base_quantity)');

        Schema::create('goods_receipts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('location_id');
            $t->uuid('supplier_id');
            $t->foreignUuid('purchase_order_id')->constrained('purchase_orders');
            $t->string('receipt_number', 20);
            $t->date('received_date');
            $t->string('supplier_reference', 60)->nullable(); // delivery note number
            $t->string('note')->nullable();
            $t->string('status', 10)->default('posted');
            $t->decimal('total', 14, 2);
            $t->foreignUuid('received_by')->constrained('users');
            $t->timestampTz('created_at')->useCurrent();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['location_id', 'branch_id'])->references(['id', 'branch_id'])->on('inventory_locations');
            $t->foreign(['supplier_id', 'business_id'])->references(['id', 'business_id'])->on('suppliers');
            $t->unique(['branch_id', 'receipt_number']);
            $t->index(['branch_id', 'created_at']);
            $t->index('purchase_order_id');
            $t->index('supplier_id');
            $t->index('location_id');
            $t->index('received_by');
        });
        DB::statement("ALTER TABLE goods_receipts ADD CONSTRAINT goods_receipts_status_check CHECK (status IN ('posted') AND total >= 0)");

        Schema::create('goods_receipt_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('goods_receipt_id')->constrained('goods_receipts');
            $t->foreignUuid('purchase_order_item_id')->constrained('purchase_order_items');
            $t->foreignUuid('inventory_item_id')->constrained('inventory_items');
            $t->decimal('quantity', 14, 3);
            $t->foreignUuid('unit_id')->constrained('units_of_measure');
            $t->decimal('base_quantity', 14, 3);
            $t->decimal('unit_cost', 14, 4);      // per entered unit
            $t->decimal('base_unit_cost', 14, 4); // per base unit
            $t->decimal('line_total', 14, 2);
            $t->timestampTz('created_at')->useCurrent();
            $t->unique(['goods_receipt_id', 'inventory_item_id']);
            $t->index('purchase_order_item_id');
            $t->index('inventory_item_id');
            $t->index('unit_id');
        });
        DB::statement('ALTER TABLE goods_receipt_items ADD CONSTRAINT goods_receipt_items_check
            CHECK (quantity > 0 AND base_quantity > 0 AND unit_cost >= 0 AND base_unit_cost >= 0 AND line_total >= 0)');

        Schema::create('purchase_cost_history', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('supplier_id');
            $t->foreignUuid('inventory_item_id')->constrained('inventory_items');
            $t->foreignUuid('goods_receipt_id')->constrained('goods_receipts');
            $t->decimal('base_unit_cost', 14, 4);
            $t->decimal('base_quantity', 14, 3);
            $t->timestampTz('effective_at')->useCurrent();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['supplier_id', 'business_id'])->references(['id', 'business_id'])->on('suppliers');
            $t->index(['inventory_item_id', 'effective_at']);
            $t->index('supplier_id');
            $t->index('branch_id');
            $t->index('goods_receipt_id');
        });

        Schema::create('supplier_invoices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('supplier_id');
            $t->foreignUuid('purchase_order_id')->nullable()->constrained('purchase_orders');
            $t->string('invoice_number', 60);
            $t->date('invoice_date');
            $t->date('due_date');
            $t->decimal('subtotal', 14, 2);
            $t->decimal('tax_total', 14, 2)->default(0);
            $t->decimal('total', 14, 2);
            $t->decimal('amount_paid', 14, 2)->default(0);
            $t->string('status', 20)->default('unpaid');
            $t->string('note')->nullable();
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('cancelled_at')->nullable();
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['supplier_id', 'business_id'])->references(['id', 'business_id'])->on('suppliers');
            $t->index(['branch_id', 'status', 'due_date']);
            $t->index('purchase_order_id');
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_status_check CHECK (status IN ('unpaid','partially_paid','paid','cancelled')),
              ADD CONSTRAINT supplier_invoices_amounts_check CHECK (subtotal >= 0 AND tax_total >= 0 AND total = subtotal + tax_total AND total > 0
                AND amount_paid >= 0 AND amount_paid <= total AND due_date >= invoice_date),
              ADD CONSTRAINT supplier_invoices_paid_check CHECK (status = 'cancelled' OR status = CASE WHEN amount_paid = 0 THEN 'unpaid'
                WHEN amount_paid < total THEN 'partially_paid' ELSE 'paid' END);
            CREATE UNIQUE INDEX supplier_invoices_number_unique ON supplier_invoices (supplier_id, lower(invoice_number)) WHERE status <> 'cancelled';
            CREATE TRIGGER supplier_invoices_no_delete BEFORE DELETE OR TRUNCATE ON supplier_invoices FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change();
        SQL);

        Schema::create('supplier_payments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('supplier_invoice_id')->constrained('supplier_invoices');
            $t->decimal('amount', 14, 2);
            $t->string('payment_method', 20);
            $t->date('paid_at');
            $t->string('reference', 60)->nullable();
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('created_at')->useCurrent();
            $t->index('supplier_invoice_id');
            $t->index('created_by');
        });
        DB::statement("ALTER TABLE supplier_payments ADD CONSTRAINT supplier_payments_check
            CHECK (amount > 0 AND payment_method IN ('cash','bank_transfer','cheque','card'))");

        Schema::create('supplier_returns', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('location_id');
            $t->uuid('supplier_id');
            $t->foreignUuid('goods_receipt_id')->nullable()->constrained('goods_receipts');
            $t->string('return_number', 20);
            $t->string('reason', 255);
            $t->string('status', 10)->default('posted');
            $t->decimal('total', 14, 2);
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('created_at')->useCurrent();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['location_id', 'branch_id'])->references(['id', 'branch_id'])->on('inventory_locations');
            $t->foreign(['supplier_id', 'business_id'])->references(['id', 'business_id'])->on('suppliers');
            $t->unique(['branch_id', 'return_number']);
            $t->index(['branch_id', 'created_at']);
            $t->index('supplier_id');
            $t->index('goods_receipt_id');
            $t->index('location_id');
            $t->index('created_by');
        });
        DB::statement("ALTER TABLE supplier_returns ADD CONSTRAINT supplier_returns_check CHECK (status IN ('posted') AND total >= 0 AND length(btrim(reason)) >= 3)");

        Schema::create('supplier_return_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('supplier_return_id')->constrained('supplier_returns');
            $t->foreignUuid('inventory_item_id')->constrained('inventory_items');
            $t->decimal('quantity', 14, 3);
            $t->foreignUuid('unit_id')->constrained('units_of_measure');
            $t->decimal('base_quantity', 14, 3);
            $t->decimal('base_unit_cost', 14, 4);
            $t->decimal('line_total', 14, 2);
            $t->timestampTz('created_at')->useCurrent();
            $t->unique(['supplier_return_id', 'inventory_item_id']);
            $t->index('inventory_item_id');
            $t->index('unit_id');
        });
        DB::statement('ALTER TABLE supplier_return_items ADD CONSTRAINT supplier_return_items_check
            CHECK (quantity > 0 AND base_quantity > 0 AND base_unit_cost >= 0 AND line_total >= 0)');

        foreach (['goods_receipts', 'goods_receipt_items', 'purchase_cost_history', 'supplier_payments', 'supplier_returns', 'supplier_return_items'] as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON {$table}
                FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change()");
        }
    }

    public function down(): void
    {
        foreach (['supplier_return_items', 'supplier_returns', 'supplier_payments', 'supplier_invoices', 'purchase_cost_history',
            'goods_receipt_items', 'goods_receipts', 'purchase_order_items', 'purchase_orders', 'suppliers'] as $t) {
            Schema::dropIfExists($t);
        }
        DB::statement('ALTER TABLE branches DROP CONSTRAINT branches_po_approval_threshold_check, DROP COLUMN po_approval_threshold');
    }
};
