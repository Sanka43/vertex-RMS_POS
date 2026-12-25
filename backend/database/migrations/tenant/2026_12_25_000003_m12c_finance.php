<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M12c finance (docs/m12-spec.md decisions 10–14, §c): payment reconciliation, expenses, petty cash ledger,
 * account mapping, day and month close.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', fn (Blueprint $t) => $t->decimal('expense_approval_threshold', 12, 2)->default('10000.00'));
        DB::statement('ALTER TABLE branches ADD CONSTRAINT branches_expense_threshold_check CHECK (expense_approval_threshold >= 0)');

        Schema::create('payment_reconciliations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->date('business_date');
            $t->string('method', 10);
            $t->decimal('expected', 12, 2);
            $t->decimal('counted', 12, 2);
            $t->decimal('variance', 12, 2);
            $t->string('status', 12)->default('open');
            $t->string('note')->nullable();
            $t->foreignUuid('reconciled_by')->nullable()->constrained('users');
            $t->timestampTz('reconciled_at')->nullable();
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->unique(['branch_id', 'business_date', 'method']);
            $t->index('reconciled_by');
        });
        DB::statement("ALTER TABLE payment_reconciliations ADD CONSTRAINT payment_reconciliations_check CHECK (method IN ('cash','card')
            AND status IN ('open','reconciled') AND variance = counted - expected AND (status = 'open' OR reconciled_by IS NOT NULL))");

        Schema::create('expense_categories', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('business_id')->constrained('businesses');
            $t->string('name', 60);
            $t->boolean('active')->default(true);
            $t->timestampsTz();
            $t->unique(['business_id', 'name']);
            $t->unique(['id', 'business_id']);
        });

        Schema::create('expenses', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->date('business_date');
            $t->uuid('category_id');
            $t->string('description', 200);
            $t->string('supplier', 120)->nullable();
            $t->decimal('amount', 12, 2);
            $t->decimal('input_vat', 12, 2)->default(0);
            $t->string('payment_source', 12);
            $t->uuid('shift_id')->nullable();
            $t->foreignUuid('cash_movement_id')->nullable()->unique()->constrained('cash_movements');
            $t->string('receipt_path')->nullable();
            $t->string('status', 10);
            $t->foreignUuid('created_by')->constrained('users');
            $t->foreignUuid('approved_by')->nullable()->constrained('users');
            $t->timestampTz('approved_at')->nullable();
            $t->foreignUuid('voided_by')->nullable()->constrained('users');
            $t->timestampTz('voided_at')->nullable();
            $t->string('void_reason')->nullable();
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['category_id', 'business_id'])->references(['id', 'business_id'])->on('expense_categories');
            $t->foreign(['shift_id', 'branch_id'])->references(['id', 'branch_id'])->on('shifts');
            $t->unique(['id', 'branch_id']);
            $t->index(['branch_id', 'business_date']);
            $t->index(['branch_id', 'status']);
            $t->index('category_id');
            $t->index('shift_id');
            $t->index('created_by');
            $t->index('approved_by');
            $t->index('voided_by');
        });
        DB::statement("ALTER TABLE expenses ADD CONSTRAINT expenses_check CHECK (amount > 0 AND input_vat >= 0 AND input_vat <= amount
            AND payment_source IN ('petty_cash','bank','card','drawer') AND status IN ('pending','approved','rejected','void')
            AND ((payment_source = 'drawer') = (shift_id IS NOT NULL)) AND (status <> 'void' OR (voided_by IS NOT NULL AND void_reason IS NOT NULL)))");

        Schema::create('petty_cash_movements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->date('business_date');
            $t->string('type', 10);
            $t->decimal('amount', 12, 2); // signed: + into the float, − out of it
            $t->decimal('balance_after', 12, 2);
            $t->uuid('expense_id')->nullable();
            $t->string('reason');
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('created_at')->useCurrent();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['expense_id', 'branch_id'])->references(['id', 'branch_id'])->on('expenses');
            $t->index(['branch_id', 'created_at']);
            $t->index('expense_id');
            $t->index('created_by');
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE petty_cash_movements ADD CONSTRAINT petty_cash_movements_check CHECK (type IN ('top_up','payout','reversal','adjust')
              AND amount <> 0 AND balance_after >= 0 AND (type <> 'top_up' OR amount > 0) AND (type <> 'payout' OR (amount < 0 AND expense_id IS NOT NULL))
              AND (type <> 'reversal' OR (amount > 0 AND expense_id IS NOT NULL)) AND length(reason) >= 3);
            CREATE TRIGGER petty_cash_movements_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON petty_cash_movements
              FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change();
        SQL);

        Schema::create('account_mappings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('business_id')->constrained('businesses');
            $t->string('mapping_key', 120);
            $t->string('account_code', 30);
            $t->string('account_name', 120)->nullable();
            $t->timestampsTz();
            $t->unique(['business_id', 'mapping_key']);
        });

        Schema::create('finance_day_closes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->date('business_date');
            $t->foreignUuid('closed_by')->constrained('users');
            $t->timestampTz('closed_at');
            $t->foreignUuid('reopened_by')->nullable()->constrained('users');
            $t->timestampTz('reopened_at')->nullable();
            $t->string('reopen_reason')->nullable();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->index(['branch_id', 'business_date']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE finance_day_closes ADD CONSTRAINT finance_day_closes_check CHECK ((reopened_at IS NULL) = (reopened_by IS NULL) AND (reopened_at IS NULL) = (reopen_reason IS NULL));
            CREATE UNIQUE INDEX finance_day_closes_live ON finance_day_closes (branch_id, business_date) WHERE reopened_at IS NULL;
        SQL);

        Schema::create('finance_month_closes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('business_id')->constrained('businesses');
            $t->date('month'); // first day of the month
            $t->foreignUuid('closed_by')->constrained('users');
            $t->timestampTz('closed_at');
            $t->foreignUuid('reopened_by')->nullable()->constrained('users');
            $t->timestampTz('reopened_at')->nullable();
            $t->string('reopen_reason')->nullable();
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE finance_month_closes ADD CONSTRAINT finance_month_closes_check CHECK (extract(day FROM month) = 1
              AND (reopened_at IS NULL) = (reopened_by IS NULL) AND (reopened_at IS NULL) = (reopen_reason IS NULL));
            CREATE UNIQUE INDEX finance_month_closes_live ON finance_month_closes (business_id, month) WHERE reopened_at IS NULL;
        SQL);
    }

    public function down(): void
    {
        foreach (['finance_month_closes', 'finance_day_closes', 'account_mappings', 'petty_cash_movements', 'expenses', 'expense_categories', 'payment_reconciliations'] as $t) {
            Schema::dropIfExists($t);
        }
        DB::statement('ALTER TABLE branches DROP CONSTRAINT IF EXISTS branches_expense_threshold_check');
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn('expense_approval_threshold'));
    }
};
