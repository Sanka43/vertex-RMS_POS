<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M10a: cash drawers, shifts and cash movements (docs/m10-spec.md §1), hold flag on orders (§3).
 * Same-branch rules are composite foreign keys; cash_movements is append-only (decision 3).
 * Money is decimal(12,2). A late cash payment on a closed shift is a post-close adjustment
 * (received_at > shifts.closed_at), so it needs no extra column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $t) {
            $t->decimal('cash_variance_threshold', 12, 2)->default('500.00'); // H2
        });
        DB::statement('ALTER TABLE branches ADD CONSTRAINT branches_cash_variance_threshold_check CHECK (cash_variance_threshold >= 0)');

        Schema::create('cash_drawers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('branch_id')->constrained('branches');
            $t->string('name', 60);
            $t->boolean('active')->default(true);
            $t->timestampsTz();
            $t->unique(['branch_id', 'name']);
            $t->unique(['id', 'branch_id']);
        });

        Schema::create('shifts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('branch_id');
            $t->uuid('cash_drawer_id');
            $t->foreignUuid('user_id')->constrained('users');
            $t->timestampTz('opened_at');
            $t->decimal('opening_float', 12, 2);
            $t->timestampTz('closed_at')->nullable();
            $t->decimal('expected_cash', 12, 2)->nullable();
            $t->decimal('counted_cash', 12, 2)->nullable();
            $t->decimal('variance', 12, 2)->nullable();
            $t->string('variance_reason')->nullable();
            $t->foreignUuid('approved_by')->nullable()->constrained('users');
            $t->foreignUuid('closed_by')->nullable()->constrained('users');
            $t->string('status', 10)->default('open');
            $t->timestampsTz();
            $t->foreign('branch_id')->references('id')->on('branches');
            $t->foreign(['cash_drawer_id', 'branch_id'])->references(['id', 'branch_id'])->on('cash_drawers');
            $t->unique(['id', 'branch_id']);
            $t->index(['branch_id', 'opened_at']);
            $t->index(['user_id', 'opened_at']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE shifts
              ADD CONSTRAINT shifts_status_check CHECK (status IN ('open','closed')),
              ADD CONSTRAINT shifts_float_check CHECK (opening_float >= 0),
              ADD CONSTRAINT shifts_close_check CHECK (
                (status = 'open' AND closed_at IS NULL AND expected_cash IS NULL AND counted_cash IS NULL AND variance IS NULL)
                OR (status = 'closed' AND closed_at IS NOT NULL AND expected_cash IS NOT NULL AND counted_cash IS NOT NULL
                    AND counted_cash >= 0 AND variance = counted_cash - expected_cash AND closed_at >= opened_at));
            CREATE UNIQUE INDEX shifts_one_open_per_drawer ON shifts (cash_drawer_id) WHERE status = 'open';
            CREATE UNIQUE INDEX shifts_one_open_per_user ON shifts (user_id) WHERE status = 'open';
            CREATE FUNCTION shifts_no_reopen() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status = 'closed' THEN
                    RAISE EXCEPTION 'closed shift % cannot change', OLD.id USING ERRCODE = 'insufficient_privilege';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER shifts_closed_frozen BEFORE UPDATE ON shifts FOR EACH ROW EXECUTE FUNCTION shifts_no_reopen();
            CREATE TRIGGER shifts_no_delete BEFORE DELETE OR TRUNCATE ON shifts FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change();
        SQL);

        Schema::create('cash_movements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('shift_id')->constrained('shifts');
            $t->string('type', 3);
            $t->decimal('amount', 12, 2);
            $t->string('reason');
            $t->foreignUuid('user_id')->constrained('users');
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['shift_id', 'created_at']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_check
              CHECK (type IN ('in','out') AND amount > 0 AND length(reason) >= 3);
            CREATE TRIGGER cash_movements_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON cash_movements
              FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change();
        SQL);

        foreach (['payments', 'refunds'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                if ($table === 'refunds') {
                    $t->uuid('shift_id')->nullable(); // payments.shift_id already exists (M6 offline sync, no FK).
                }
                // Composite: the shift must be on the refund's branch. payments gets no FK yet: offline sync
                // (SyncService) still stores the device-sent shift_id as-is; Forge maps it to a real shift first.
                if ($table === 'refunds') {
                    $t->foreign(['shift_id', 'branch_id'], "{$table}_shift_foreign")->references(['id', 'branch_id'])->on('shifts');
                }
                $t->index('shift_id', "{$table}_shift_index");
            });
        }

        Schema::table('orders', function (Blueprint $t) {
            $t->timestampTz('held_at')->nullable();
            $t->foreignUuid('held_by')->nullable()->constrained('users');
            $t->string('hold_label', 60)->nullable();
            $t->index(['branch_id', 'held_at'], 'orders_held_index');
        });
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_hold_check CHECK ((held_at IS NULL) = (held_by IS NULL) AND (hold_label IS NULL OR held_at IS NOT NULL))');

        // §2 merge / line moves re-point kitchen tickets and items to another order in one transaction (SET CONSTRAINTS ... DEFERRED).
        foreach (self::MOVABLE_FKS as [$table, $name]) {
            DB::statement("ALTER TABLE {$table} ALTER CONSTRAINT {$name} DEFERRABLE INITIALLY IMMEDIATE");
        }
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pos_freeze_order_line() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.menu_item_id, NEW.item_variant_id, NEW.item_name, NEW.variant_name, NEW.sku, NEW.quantity,
                    NEW.unit_price, NEW.modifiers_total, NEW.line_subtotal, NEW.tax_profile_ids, NEW.added_by, NEW.created_at)
                   IS DISTINCT FROM
                   (OLD.menu_item_id, OLD.item_variant_id, OLD.item_name, OLD.variant_name, OLD.sku, OLD.quantity,
                    OLD.unit_price, OLD.modifiers_total, OLD.line_subtotal, OLD.tax_profile_ids, OLD.added_by, OLD.created_at) THEN
                    RAISE EXCEPTION 'order_lines snapshot columns are immutable' USING ERRCODE = 'insufficient_privilege';
                END IF;
                -- M10 §2: a line may move only between two open orders of the same branch.
                IF NEW.order_id IS DISTINCT FROM OLD.order_id AND NOT EXISTS (
                    SELECT 1 FROM orders a JOIN orders b ON b.branch_id = a.branch_id
                    WHERE a.id = OLD.order_id AND b.id = NEW.order_id AND a.status = 'open' AND b.status = 'open') THEN
                    RAISE EXCEPTION 'an order line can only move between open orders of one branch' USING ERRCODE = 'insufficient_privilege';
                END IF;
                IF OLD.voided_at IS NOT NULL AND (NEW.voided_at, NEW.voided_by, NEW.void_reason) IS DISTINCT FROM (OLD.voided_at, OLD.voided_by, OLD.void_reason) THEN
                    RAISE EXCEPTION 'a voided order line cannot be changed back' USING ERRCODE = 'insufficient_privilege';
                END IF;
                RETURN NEW;
            END $$;
            SQL);
    }

    public const MOVABLE_FKS = [
        ['kitchen_tickets', 'kitchen_tickets_order_id_branch_id_foreign'],
        ['kitchen_ticket_items', 'kitchen_ticket_items_ticket_id_order_id_foreign'],
        ['kitchen_ticket_items', 'kitchen_ticket_items_order_line_id_order_id_foreign'],
    ];

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pos_freeze_order_line() RETURNS trigger LANGUAGE plpgsql AS $$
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
            SQL);
        foreach (self::MOVABLE_FKS as [$table, $name]) {
            DB::statement("ALTER TABLE {$table} ALTER CONSTRAINT {$name} NOT DEFERRABLE");
        }
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_hold_check');
        Schema::table('orders', function (Blueprint $t) {
            $t->dropIndex('orders_held_index');
            $t->dropForeign(['held_by']);
            $t->dropColumn(['held_at', 'held_by', 'hold_label']);
        });
        foreach (['payments', 'refunds'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->dropIndex("{$table}_shift_index");
                if ($table === 'refunds') {
                    $t->dropForeign("{$table}_shift_foreign");
                    $t->dropColumn('shift_id');
                }
            });
        }
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('shifts');
        DB::unprepared('DROP FUNCTION IF EXISTS shifts_no_reopen()');
        Schema::dropIfExists('cash_drawers');
        DB::statement('ALTER TABLE branches DROP CONSTRAINT branches_cash_variance_threshold_check');
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn('cash_variance_threshold'));
    }
};
