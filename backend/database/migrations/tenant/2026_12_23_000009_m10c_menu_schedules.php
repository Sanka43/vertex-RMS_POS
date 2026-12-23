<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M10c c7 (docs/m10c-spec.md §c7): when a menu item can be ordered. No rows = always.
 * branch_id null = every branch; a branch's own rows override the null rows for that branch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_availability_schedules', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('menu_item_id')->constrained('menu_items')->cascadeOnDelete();
            $t->foreignUuid('branch_id')->nullable()->constrained('branches')->cascadeOnDelete();
            $t->smallInteger('day_of_week');
            $t->time('start_time');
            $t->time('end_time');
            $t->timestamps();
            $t->index(['menu_item_id', 'branch_id']);
        });
        DB::statement('ALTER TABLE menu_availability_schedules ADD CONSTRAINT menu_schedules_day_check CHECK (day_of_week BETWEEN 0 AND 6)');
        DB::statement('ALTER TABLE menu_availability_schedules ADD CONSTRAINT menu_schedules_window_check CHECK (end_time > start_time)');
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_availability_schedules');
    }
};
