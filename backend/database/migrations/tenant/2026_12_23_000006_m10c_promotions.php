<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M10c c3 (docs/m10c-spec.md §c3): item and time based promotions, applied by the server when lines are added.
 * The chosen promotion is snapshotted on the order line (and the bill line), so later edits never change it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id')->nullable();
            $t->string('name', 80);
            $t->string('type', 10);
            $t->decimal('value', 12, 2);
            $t->date('starts_at')->nullable();
            $t->date('ends_at')->nullable();
            $t->jsonb('weekdays')->nullable();
            $t->time('time_from')->nullable();
            $t->time('time_to')->nullable();
            $t->boolean('active')->default(true);
            $t->foreignUuid('created_by')->nullable()->constrained('users');
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->foreign('business_id')->references('id')->on('businesses');
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->index(['business_id', 'active']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE promotions
              ADD CONSTRAINT promotions_type_check CHECK (type IN ('percent','fixed')),
              ADD CONSTRAINT promotions_value_check CHECK (value > 0 AND (type <> 'percent' OR value <= 100)),
              ADD CONSTRAINT promotions_dates_check CHECK (starts_at IS NULL OR ends_at IS NULL OR ends_at >= starts_at),
              ADD CONSTRAINT promotions_window_check CHECK ((time_from IS NULL) = (time_to IS NULL) AND (time_from IS NULL OR time_from <> time_to));
        SQL);

        Schema::create('promotion_targets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('promotion_id')->constrained('promotions')->cascadeOnDelete();
            $t->foreignUuid('menu_item_id')->nullable()->constrained('menu_items');
            $t->foreignUuid('menu_category_id')->nullable()->constrained('menu_categories');
            $t->unique(['promotion_id', 'menu_item_id', 'menu_category_id']);
            $t->index('menu_item_id');
            $t->index('menu_category_id');
        });
        DB::statement('ALTER TABLE promotion_targets ADD CONSTRAINT promotion_targets_one_check CHECK ((menu_item_id IS NULL) <> (menu_category_id IS NULL))');

        Schema::table('order_lines', function (Blueprint $t) {
            $t->foreignUuid('promotion_id')->nullable()->constrained('promotions');
            $t->string('promotion_name', 80)->nullable();
            $t->decimal('promotion_discount', 12, 2)->default(0);
        });
        DB::statement('ALTER TABLE order_lines ADD CONSTRAINT order_lines_promotion_check CHECK (promotion_discount >= 0 AND promotion_discount + line_discount_amount <= line_subtotal)');

        Schema::table('bill_lines', function (Blueprint $t) {
            $t->string('promotion_name', 80)->nullable();
            $t->decimal('promotion_discount', 12, 2)->default(0);
        });
        Schema::table('bills', fn (Blueprint $t) => $t->decimal('promotion_total', 12, 2)->default(0));
    }

    public function down(): void
    {
        Schema::table('bills', fn (Blueprint $t) => $t->dropColumn('promotion_total'));
        Schema::table('bill_lines', fn (Blueprint $t) => $t->dropColumn(['promotion_name', 'promotion_discount']));
        DB::statement('ALTER TABLE order_lines DROP CONSTRAINT IF EXISTS order_lines_promotion_check');
        Schema::table('order_lines', function (Blueprint $t) {
            $t->dropConstrainedForeignId('promotion_id');
            $t->dropColumn(['promotion_name', 'promotion_discount']);
        });
        Schema::dropIfExists('promotion_targets');
        Schema::dropIfExists('promotions');
    }
};
