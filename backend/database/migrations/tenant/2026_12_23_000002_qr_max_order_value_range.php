<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** M10b follow-up: a branch may set its QR order cap anywhere from 0 to the 50,000.00 hard cap (0 = no QR orders by value). */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE branches DROP CONSTRAINT IF EXISTS branches_qr_max_order_value_check');
        DB::statement('ALTER TABLE branches ADD CONSTRAINT branches_qr_max_order_value_check CHECK (qr_max_order_value BETWEEN 0 AND 50000)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE branches DROP CONSTRAINT IF EXISTS branches_qr_max_order_value_check');
        DB::statement('ALTER TABLE branches ADD CONSTRAINT branches_qr_max_order_value_check CHECK (qr_max_order_value > 0)');
    }
};
