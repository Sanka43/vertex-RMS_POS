<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M8 report indexes (docs/m8-spec.md). Partial indexes for the void/cancel sections only; the date and branch
 * indexes the sales, payment and refund reports need already exist in create_pos_tables.
 */
return new class extends Migration
{
    private const INDEXES = [
        'order_lines_voided_index' => 'order_lines (order_id, voided_at) WHERE voided_at IS NOT NULL',
        'payments_voided_index' => "payments (branch_id, voided_at) WHERE status = 'void'",
        'bills_voided_index' => "bills (branch_id, voided_at) WHERE status = 'void'",
        'orders_cancelled_index' => "orders (branch_id, cancelled_at) WHERE status = 'cancelled'",
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $definition) {
            DB::statement("CREATE INDEX {$name} ON {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("DROP INDEX IF EXISTS {$name}");
        }
    }
};
