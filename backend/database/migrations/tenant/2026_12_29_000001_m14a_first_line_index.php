<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M14a (docs/m14-spec.md decision 1): an order's channel is the source of its first line
 * (ReportQueries::CHANNEL, ORDER BY created_at, id LIMIT 1). Covering index turns that per-order
 * lookup into an index-only top-1 read with no sort; ~2x faster sales-by-channel at 366 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX IF NOT EXISTS order_lines_first_line_index ON order_lines (order_id, created_at, id) INCLUDE (source)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS order_lines_first_line_index');
    }
};
