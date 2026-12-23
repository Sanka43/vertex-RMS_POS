<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M10c c2 (docs/m10c-spec.md §c2): split one issued bill into parts by item or by seat.
 * The bill stays the order's one live bill (refunds, receipts and reports are unchanged); parts are child bills of it,
 * and their money columns sum exactly to the bill's. Payments may name the part they pay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_lines', fn (Blueprint $t) => $t->smallInteger('seat_no')->nullable());
        DB::statement('ALTER TABLE order_lines ADD CONSTRAINT order_lines_seat_check CHECK (seat_no IS NULL OR seat_no BETWEEN 1 AND 99)');

        Schema::create('bill_splits', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('bill_id');
            $t->uuid('branch_id');
            $t->smallInteger('part_no');
            $t->string('label', 40);
            $t->smallInteger('seat_no')->nullable();
            $t->string('status', 10)->default('issued');
            foreach (['subtotal', 'discount_total', 'service_charge_total', 'tax_total', 'delivery_fee', 'grand_total', 'paid_total', 'balance_due'] as $c) {
                $t->decimal($c, 12, 2)->default(0);
            }
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampsTz();
            $t->foreign(['bill_id', 'branch_id'])->references(['id', 'branch_id'])->on('bills');
            $t->unique(['bill_id', 'part_no']);
            $t->unique(['id', 'bill_id']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE bill_splits
              ADD CONSTRAINT bill_splits_status_check CHECK (status IN ('issued','paid','void')),
              ADD CONSTRAINT bill_splits_money_check CHECK (subtotal >= 0 AND discount_total >= 0 AND service_charge_total >= 0 AND tax_total >= 0
                  AND delivery_fee >= 0 AND grand_total >= 0 AND paid_total >= 0 AND balance_due >= 0 AND paid_total + balance_due = grand_total),
              ADD CONSTRAINT bill_splits_paid_check CHECK (status <> 'paid' OR balance_due = 0),
              ADD CONSTRAINT bill_splits_part_check CHECK (part_no BETWEEN 1 AND 50);
        SQL);

        Schema::create('bill_split_lines', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('bill_split_id');
            $t->uuid('bill_id');
            $t->uuid('bill_line_id');
            $t->decimal('quantity', 8, 3);
            $t->decimal('total_amount', 12, 2);
            $t->timestampTz('created_at')->useCurrent();
            $t->foreign(['bill_split_id', 'bill_id'])->references(['id', 'bill_id'])->on('bill_splits');
            $t->foreign(['bill_line_id', 'bill_id'])->references(['id', 'bill_id'])->on('bill_lines');
            $t->unique(['bill_split_id', 'bill_line_id']);
            $t->index('bill_line_id');
        });
        DB::statement('ALTER TABLE bill_split_lines ADD CONSTRAINT bill_split_lines_check CHECK (quantity > 0 AND total_amount >= 0)');

        Schema::table('payments', fn (Blueprint $t) => $t->foreignUuid('bill_split_id')->nullable()->constrained('bill_splits'));
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('bill_split_id'));
        Schema::dropIfExists('bill_split_lines');
        Schema::dropIfExists('bill_splits');
        DB::statement('ALTER TABLE order_lines DROP CONSTRAINT IF EXISTS order_lines_seat_check');
        Schema::table('order_lines', fn (Blueprint $t) => $t->dropColumn('seat_no'));
    }
};
