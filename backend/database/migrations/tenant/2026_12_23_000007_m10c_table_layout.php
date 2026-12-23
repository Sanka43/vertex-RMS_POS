<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M10c c5 (docs/m10c-spec.md §c5, spec §6.5): floor plan position of each table on a 100 x 100 grid.
 * Null pos_x means "unplaced", so existing tables keep working.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_tables', function (Blueprint $t) {
            $t->smallInteger('pos_x')->nullable();
            $t->smallInteger('pos_y')->nullable();
            $t->smallInteger('width')->nullable();
            $t->smallInteger('height')->nullable();
            $t->string('shape', 10)->default('rect');
            $t->smallInteger('rotation')->default(0);
        });
        DB::statement("ALTER TABLE dining_tables ADD CONSTRAINT dining_tables_shape_check CHECK (shape IN ('rect','round'))");
        DB::statement('ALTER TABLE dining_tables ADD CONSTRAINT dining_tables_rotation_check CHECK (rotation IN (0,90,180,270))');
        DB::statement('ALTER TABLE dining_tables ADD CONSTRAINT dining_tables_layout_check CHECK (
            (pos_x IS NULL AND pos_y IS NULL AND width IS NULL AND height IS NULL)
            OR (pos_x BETWEEN 0 AND 100 AND pos_y BETWEEN 0 AND 100 AND width BETWEEN 2 AND 30 AND height BETWEEN 2 AND 30))');
    }

    public function down(): void
    {
        Schema::table('dining_tables', fn (Blueprint $t) => $t->dropColumn(['pos_x', 'pos_y', 'width', 'height', 'shape', 'rotation']));
    }
};
