<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** M10c c2: an undone split keeps its void parts, so part numbers are unique among live parts only. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE bill_splits DROP CONSTRAINT bill_splits_bill_id_part_no_unique');
        DB::statement("CREATE UNIQUE INDEX bill_splits_live_part ON bill_splits (bill_id, part_no) WHERE status <> 'void'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX bill_splits_live_part');
        DB::statement('ALTER TABLE bill_splits ADD CONSTRAINT bill_splits_bill_id_part_no_unique UNIQUE (bill_id, part_no)');
    }
};
