<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M4: orders, bills, payments, refunds (docs/m4-spec.md §2, decisions D22-D26).
 * Same-branch / same-order rules are composite foreign keys. No cascading deletes.
 * Snapshot columns are frozen by triggers; pure history tables are append-only.
 */
return new class extends Migration
{
    private const APPEND_ONLY = ['order_line_modifiers', 'order_status_history', 'bill_lines', 'bill_taxes', 'refunds', 'refund_lines'];

    public function up(): void
    {
        Schema::table('businesses', fn (Blueprint $t) => $t->string('tax_number', 30)->nullable());
        // Target for orders(table_id, branch_id): "this table is in the order's branch".
        Schema::table('dining_tables', fn (Blueprint $t) => $t->unique(['id', 'branch_id']));

        Schema::create('branch_order_sequences', function (Blueprint $t) {
            $t->foreignUuid('branch_id')->constrained('branches');
            $t->date('business_date');
            $t->integer('last_order_number')->default(0);
            $t->integer('last_bill_number')->default(0);
            $t->primary(['branch_id', 'business_date']);
        });

        Schema::create('orders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->string('order_number', 20);
            $t->date('business_date');
            $t->string('order_type', 10);
            $t->uuid('table_id')->nullable();
            $t->string('customer_name', 60)->nullable();
            $t->string('customer_phone', 20)->nullable();
            $t->smallInteger('guest_count')->nullable();
            $t->string('status', 20)->default('open');
            foreach (['subtotal', 'discount_total', 'service_charge_total', 'tax_total', 'grand_total', 'paid_total', 'refunded_total'] as $c) {
                $t->decimal($c, 12, 2)->default(0);
            }
            $t->string('discount_type', 10)->nullable();
            $t->decimal('discount_value', 12, 2)->nullable();
            $t->string('discount_reason')->nullable();
            $t->string('note')->nullable();
            $t->char('currency_code', 3);
            $t->integer('version')->default(1);
            $t->foreignUuid('opened_by')->constrained('users');
            $t->foreignUuid('closed_by')->nullable()->constrained('users');
            $t->foreignUuid('cancelled_by')->nullable()->constrained('users');
            $t->string('cancel_reason')->nullable();
            $t->timestampTz('opened_at');
            $t->timestampTz('closed_at')->nullable();
            $t->timestampTz('cancelled_at')->nullable();
            $t->timestampsTz();
            $t->foreign('business_id')->references('id')->on('businesses');
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['table_id', 'branch_id'])->references(['id', 'branch_id'])->on('dining_tables');
            $t->unique(['branch_id', 'order_number']);
            $t->unique(['id', 'branch_id']);
            $t->index(['branch_id', 'business_date', 'status']);
            $t->index(['branch_id', 'status']);
            $t->index('table_id');
            $t->index('business_id');
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE orders
              ADD CONSTRAINT orders_type_check CHECK (order_type IN ('dine_in','takeaway')),
              ADD CONSTRAINT orders_table_check CHECK ((order_type = 'dine_in') = (table_id IS NOT NULL)),
              ADD CONSTRAINT orders_status_check CHECK (status IN ('open','billed','paid','partially_refunded','refunded','cancelled')),
              ADD CONSTRAINT orders_guest_check CHECK (guest_count IS NULL OR guest_count BETWEEN 1 AND 99),
              ADD CONSTRAINT orders_money_check CHECK (subtotal >= 0 AND discount_total >= 0 AND service_charge_total >= 0
                  AND tax_total >= 0 AND grand_total >= 0 AND paid_total >= 0 AND refunded_total >= 0 AND refunded_total <= paid_total),
              ADD CONSTRAINT orders_discount_check CHECK (
                  (discount_type IS NULL AND discount_value IS NULL)
                  OR (discount_type = 'percent' AND discount_value BETWEEN 0 AND 100 AND discount_reason IS NOT NULL)
                  OR (discount_type = 'fixed' AND discount_value >= 0 AND discount_reason IS NOT NULL)),
              ADD CONSTRAINT orders_cancel_check CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL AND cancel_reason IS NOT NULL)),
              ADD CONSTRAINT orders_version_check CHECK (version >= 1);
            CREATE UNIQUE INDEX orders_one_live_per_table ON orders (table_id) WHERE status IN ('open','billed');
        SQL);

        Schema::create('order_lines', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('order_id')->constrained('orders');
            $t->foreignUuid('menu_item_id')->constrained('menu_items');
            $t->foreignUuid('item_variant_id')->constrained('item_variants');
            $t->string('item_name', 150);
            $t->string('variant_name', 60);
            $t->string('sku', 40)->nullable();
            $t->decimal('quantity', 8, 3);
            $t->decimal('unit_price', 12, 2);
            $t->decimal('modifiers_total', 12, 2)->default(0);
            $t->string('line_discount_type', 10)->nullable();
            $t->decimal('line_discount_value', 12, 2)->nullable();
            $t->decimal('line_discount_amount', 12, 2)->default(0);
            $t->string('discount_reason')->nullable();
            $t->decimal('line_subtotal', 12, 2);
            $t->jsonb('tax_profile_ids')->default('[]');
            $t->string('note')->nullable();
            $t->string('kitchen_status', 20)->default('pending');
            $t->timestampTz('voided_at')->nullable();
            $t->foreignUuid('voided_by')->nullable()->constrained('users');
            $t->string('void_reason')->nullable();
            $t->foreignUuid('added_by')->constrained('users');
            $t->timestampsTz();
            $t->unique(['id', 'order_id']);
            $t->index(['order_id', 'created_at']);
            $t->index('menu_item_id');
            $t->index('item_variant_id');
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE order_lines
              ADD CONSTRAINT order_lines_qty_check CHECK (quantity > 0 AND quantity <= 999),
              ADD CONSTRAINT order_lines_money_check CHECK (unit_price >= 0 AND modifiers_total >= 0 AND line_subtotal >= 0
                  AND line_discount_amount >= 0 AND line_discount_amount <= line_subtotal),
              ADD CONSTRAINT order_lines_discount_check CHECK (
                  (line_discount_type IS NULL AND line_discount_value IS NULL)
                  OR (line_discount_type = 'percent' AND line_discount_value BETWEEN 0 AND 100 AND discount_reason IS NOT NULL)
                  OR (line_discount_type = 'fixed' AND line_discount_value >= 0 AND discount_reason IS NOT NULL)),
              ADD CONSTRAINT order_lines_kitchen_check CHECK (kitchen_status IN ('pending','sent','preparing','ready','served','cancelled')),
              ADD CONSTRAINT order_lines_void_check CHECK ((voided_at IS NULL) = (void_reason IS NULL) AND (voided_at IS NULL) = (voided_by IS NULL)),
              ADD CONSTRAINT order_lines_tax_ids_check CHECK (jsonb_typeof(tax_profile_ids) = 'array');
        SQL);

        Schema::create('order_line_modifiers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('order_line_id')->constrained('order_lines');
            $t->foreignUuid('modifier_option_id')->constrained('modifier_options');
            $t->string('group_name', 60);
            $t->string('option_name', 60);
            $t->decimal('price_delta', 12, 2);
            $t->smallInteger('quantity')->default(1);
            $t->timestampTz('created_at')->useCurrent();
            $t->index('order_line_id');
            $t->index('modifier_option_id');
        });
        DB::statement('ALTER TABLE order_line_modifiers ADD CONSTRAINT olm_check CHECK (price_delta >= 0 AND quantity >= 1)');

        Schema::create('order_status_history', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('order_id')->constrained('orders');
            $t->string('from_status', 20)->nullable();
            $t->string('to_status', 20);
            $t->string('reason')->nullable();
            $t->foreignUuid('changed_by')->constrained('users');
            $t->timestampTz('changed_at')->useCurrent();
            $t->index(['order_id', 'changed_at']);
            $t->index('changed_by');
        });

        Schema::create('bills', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('order_id');
            $t->string('bill_number', 20);
            $t->string('status', 10)->default('issued');
            foreach (['subtotal', 'discount_total', 'service_charge_total', 'tax_total', 'tax_inclusive_total', 'grand_total', 'paid_total', 'balance_due'] as $c) {
                $t->decimal($c, 12, 2)->default(0);
            }
            $t->integer('print_count')->default(0);
            $t->foreignUuid('issued_by')->constrained('users');
            $t->timestampTz('issued_at');
            $t->foreignUuid('voided_by')->nullable()->constrained('users');
            $t->timestampTz('voided_at')->nullable();
            $t->string('void_reason')->nullable();
            $t->timestampsTz();
            $t->foreign('business_id')->references('id')->on('businesses');
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['order_id', 'branch_id'])->references(['id', 'branch_id'])->on('orders');
            $t->unique(['branch_id', 'bill_number']);
            $t->unique(['id', 'order_id']);
            $t->unique(['id', 'branch_id']);
            $t->index('order_id');
            $t->index(['branch_id', 'status']);
            $t->index('business_id');
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE bills
              ADD CONSTRAINT bills_status_check CHECK (status IN ('issued','paid','void')),
              ADD CONSTRAINT bills_money_check CHECK (subtotal >= 0 AND discount_total >= 0 AND service_charge_total >= 0 AND tax_total >= 0
                  AND tax_inclusive_total >= 0 AND grand_total >= 0 AND paid_total >= 0 AND balance_due >= 0
                  AND paid_total + balance_due = grand_total),
              ADD CONSTRAINT bills_paid_check CHECK (status <> 'paid' OR balance_due = 0),
              ADD CONSTRAINT bills_void_check CHECK ((status = 'void') = (voided_at IS NOT NULL AND void_reason IS NOT NULL)),
              ADD CONSTRAINT bills_print_check CHECK (print_count >= 0);
            CREATE UNIQUE INDEX bills_one_live_per_order ON bills (order_id) WHERE status <> 'void';
        SQL);

        Schema::create('bill_lines', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('bill_id');
            $t->foreignUuid('order_line_id')->constrained('order_lines');
            $t->string('description');
            $t->decimal('quantity', 8, 3);
            foreach (['unit_price', 'discount_amount', 'net_amount', 'service_charge_amount', 'tax_amount', 'total_amount'] as $c) {
                $t->decimal($c, 12, 2);
            }
            $t->timestampTz('created_at')->useCurrent();
            $t->foreign('bill_id')->references('id')->on('bills');
            $t->unique(['bill_id', 'order_line_id']);
            $t->unique(['id', 'bill_id']);
            $t->index('order_line_id');
        });
        DB::statement('ALTER TABLE bill_lines ADD CONSTRAINT bill_lines_check CHECK (quantity > 0 AND unit_price >= 0 AND discount_amount >= 0
            AND net_amount >= 0 AND service_charge_amount >= 0 AND tax_amount >= 0 AND total_amount >= 0)');

        Schema::create('bill_taxes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('bill_id')->constrained('bills');
            $t->foreignUuid('tax_profile_id')->constrained('branch_tax_profiles');
            $t->string('tax_name', 60);
            $t->string('tax_type', 20);
            $t->decimal('rate', 9, 4);
            $t->boolean('is_inclusive');
            $t->decimal('taxable_amount', 12, 2);
            $t->decimal('tax_amount', 12, 2);
            $t->timestampTz('created_at')->useCurrent();
            $t->unique(['bill_id', 'tax_profile_id']);
            $t->index('tax_profile_id');
        });
        DB::statement("ALTER TABLE bill_taxes ADD CONSTRAINT bill_taxes_check CHECK (tax_type IN ('tax','service_charge')
            AND rate BETWEEN 0 AND 100 AND taxable_amount >= 0 AND tax_amount >= 0)");

        Schema::create('payments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('order_id');
            $t->uuid('bill_id');
            $t->string('method', 10);
            $t->decimal('amount', 12, 2);
            $t->decimal('tendered', 12, 2)->nullable();
            $t->decimal('change_due', 12, 2)->nullable();
            $t->string('reference', 40)->nullable();
            $t->string('status', 10)->default('completed');
            $t->foreignUuid('received_by')->constrained('users');
            $t->timestampTz('received_at');
            $t->foreignUuid('voided_by')->nullable()->constrained('users');
            $t->timestampTz('voided_at')->nullable();
            $t->string('void_reason')->nullable();
            $t->timestampsTz();
            $t->foreign('business_id')->references('id')->on('businesses');
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['order_id', 'branch_id'])->references(['id', 'branch_id'])->on('orders');
            $t->foreign(['bill_id', 'order_id'])->references(['id', 'order_id'])->on('bills');
            $t->index('bill_id');
            $t->index('order_id');
            $t->index(['branch_id', 'received_at']);
            $t->index('business_id');
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE payments
              ADD CONSTRAINT payments_method_check CHECK (method IN ('cash','card')),
              ADD CONSTRAINT payments_status_check CHECK (status IN ('completed','void')),
              ADD CONSTRAINT payments_amount_check CHECK (amount > 0),
              ADD CONSTRAINT payments_card_check CHECK (method <> 'card' OR (reference IS NOT NULL AND length(reference) >= 1 AND tendered IS NULL AND change_due IS NULL)),
              ADD CONSTRAINT payments_cash_check CHECK (method <> 'cash' OR tendered IS NULL OR (tendered >= amount AND change_due = tendered - amount)),
              ADD CONSTRAINT payments_void_check CHECK ((status = 'void') = (voided_at IS NOT NULL AND void_reason IS NOT NULL));
        SQL);

        Schema::create('refunds', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('order_id');
            $t->uuid('bill_id');
            $t->decimal('amount', 12, 2);
            $t->string('method', 10);
            $t->string('reference', 40)->nullable();
            $t->string('reason');
            $t->foreignUuid('refunded_by')->constrained('users');
            $t->timestampTz('refunded_at');
            $t->timestampTz('created_at')->useCurrent();
            $t->foreign('business_id')->references('id')->on('businesses');
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['order_id', 'branch_id'])->references(['id', 'branch_id'])->on('orders');
            $t->foreign(['bill_id', 'order_id'])->references(['id', 'order_id'])->on('bills');
            $t->unique(['id', 'bill_id']);
            $t->index('order_id');
            $t->index('bill_id');
            $t->index(['branch_id', 'refunded_at']);
            $t->index('business_id');
        });
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_check CHECK (amount > 0 AND method IN ('cash','card')
            AND (method <> 'card' OR reference IS NOT NULL) AND length(reason) >= 3)");

        // bill_id is carried so the DB can enforce "refund line and bill line are on the refund's bill" (D24).
        Schema::create('refund_lines', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('refund_id');
            $t->uuid('bill_id');
            $t->uuid('bill_line_id');
            $t->decimal('quantity', 8, 3);
            $t->decimal('amount', 12, 2);
            $t->timestampTz('created_at')->useCurrent();
            $t->foreign(['refund_id', 'bill_id'])->references(['id', 'bill_id'])->on('refunds');
            $t->foreign(['bill_line_id', 'bill_id'])->references(['id', 'bill_id'])->on('bill_lines');
            $t->unique(['refund_id', 'bill_line_id']);
            $t->index('bill_line_id');
        });
        DB::statement('ALTER TABLE refund_lines ADD CONSTRAINT refund_lines_check CHECK (quantity > 0 AND amount >= 0)');

        Schema::create('idempotency_keys', function (Blueprint $t) {
            $t->foreignUuid('user_id')->constrained('users');
            $t->uuid('key');
            $t->string('route', 100);
            $t->char('request_hash', 64);
            $t->smallInteger('response_status');
            $t->jsonb('response_body');
            $t->timestampTz('created_at')->useCurrent();
            $t->primary(['user_id', 'key']);
            $t->index('created_at');
        });

        $this->triggers();
    }

    private function triggers(): void
    {
        foreach (self::APPEND_ONLY as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON {$table}
                FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change()");
        }
        // Rows that change state but are never deleted.
        foreach (['orders', 'order_lines', 'bills', 'payments'] as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE OR TRUNCATE ON {$table}
                FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change()");
        }

        // Frozen columns: the snapshot part of a row never changes after insert (D4, D9, D11).
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION pos_freeze_order_line() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.order_id, NEW.menu_item_id, NEW.item_variant_id, NEW.item_name, NEW.variant_name, NEW.sku, NEW.quantity,
                    NEW.unit_price, NEW.modifiers_total, NEW.line_subtotal, NEW.tax_profile_ids, NEW.added_by, NEW.created_at)
                   IS DISTINCT FROM
                   (OLD.order_id, OLD.menu_item_id, OLD.item_variant_id, OLD.item_name, OLD.variant_name, OLD.sku, OLD.quantity,
                    OLD.unit_price, OLD.modifiers_total, OLD.line_subtotal, OLD.tax_profile_ids, OLD.added_by, OLD.created_at) THEN
                    RAISE EXCEPTION 'order_lines snapshot columns are immutable' USING ERRCODE = 'insufficient_privilege';
                END IF;
                IF OLD.voided_at IS NOT NULL AND (NEW.voided_at, NEW.voided_by, NEW.void_reason) IS DISTINCT FROM (OLD.voided_at, OLD.voided_by, OLD.void_reason) THEN
                    RAISE EXCEPTION 'a voided order line cannot be changed back' USING ERRCODE = 'insufficient_privilege';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER order_lines_freeze BEFORE UPDATE ON order_lines FOR EACH ROW EXECUTE FUNCTION pos_freeze_order_line();

            CREATE FUNCTION pos_freeze_bill() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.business_id, NEW.branch_id, NEW.order_id, NEW.bill_number, NEW.subtotal, NEW.discount_total, NEW.service_charge_total,
                    NEW.tax_total, NEW.tax_inclusive_total, NEW.grand_total, NEW.issued_by, NEW.issued_at)
                   IS DISTINCT FROM
                   (OLD.business_id, OLD.branch_id, OLD.order_id, OLD.bill_number, OLD.subtotal, OLD.discount_total, OLD.service_charge_total,
                    OLD.tax_total, OLD.tax_inclusive_total, OLD.grand_total, OLD.issued_by, OLD.issued_at) THEN
                    RAISE EXCEPTION 'bill totals are frozen at issue' USING ERRCODE = 'insufficient_privilege';
                END IF;
                IF OLD.status = 'void' AND NEW IS DISTINCT FROM OLD THEN
                    RAISE EXCEPTION 'a void bill cannot change' USING ERRCODE = 'insufficient_privilege';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER bills_freeze BEFORE UPDATE ON bills FOR EACH ROW EXECUTE FUNCTION pos_freeze_bill();

            CREATE FUNCTION pos_freeze_payment() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.business_id, NEW.branch_id, NEW.order_id, NEW.bill_id, NEW.method, NEW.amount, NEW.tendered, NEW.change_due,
                    NEW.reference, NEW.received_by, NEW.received_at)
                   IS DISTINCT FROM
                   (OLD.business_id, OLD.branch_id, OLD.order_id, OLD.bill_id, OLD.method, OLD.amount, OLD.tendered, OLD.change_due,
                    OLD.reference, OLD.received_by, OLD.received_at)
                   OR (OLD.status = 'void' AND NEW IS DISTINCT FROM OLD) THEN
                    RAISE EXCEPTION 'payments are immutable; only completed -> void is allowed' USING ERRCODE = 'insufficient_privilege';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER payments_freeze BEFORE UPDATE ON payments FOR EACH ROW EXECUTE FUNCTION pos_freeze_payment();
        SQL);
    }

    public function down(): void
    {
        foreach (['idempotency_keys', 'refund_lines', 'refunds', 'payments', 'bill_taxes', 'bill_lines', 'bills',
            'order_status_history', 'order_line_modifiers', 'order_lines', 'orders', 'branch_order_sequences'] as $name) {
            Schema::dropIfExists($name);
        }
        DB::unprepared('DROP FUNCTION IF EXISTS pos_freeze_order_line(); DROP FUNCTION IF EXISTS pos_freeze_bill(); DROP FUNCTION IF EXISTS pos_freeze_payment();');
        Schema::table('dining_tables', fn (Blueprint $t) => $t->dropUnique(['id', 'branch_id']));
        Schema::table('businesses', fn (Blueprint $t) => $t->dropColumn('tax_number'));
    }
};
