<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M10d d4 (docs/m10d-spec.md §d4): combos. A combo is a menu item with kind = 'combo', groups of choices,
 * chosen components snapshotted per order line (kept for M11 recipe deduction), one kitchen ticket item per component.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', fn (Blueprint $t) => $t->string('kind', 10)->default('item'));
        DB::statement("ALTER TABLE menu_items ADD CONSTRAINT menu_items_kind_check CHECK (kind IN ('item','combo'))");

        Schema::create('combo_groups', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('business_id')->constrained('businesses');
            $t->foreignUuid('menu_item_id')->constrained('menu_items');
            $t->string('name', 60);
            $t->smallInteger('min_select')->default(1);
            $t->smallInteger('max_select')->default(1);
            $t->integer('sort_order')->default(0);
            $t->timestampsTz();
            $t->index(['menu_item_id', 'sort_order']);
        });
        DB::statement('ALTER TABLE combo_groups ADD CONSTRAINT combo_groups_minmax_check CHECK (min_select >= 0 AND max_select >= 1 AND min_select <= max_select)');

        Schema::create('combo_group_choices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('combo_group_id')->constrained('combo_groups')->cascadeOnDelete();
            $t->foreignUuid('item_variant_id')->constrained('item_variants');
            $t->decimal('price_delta', 12, 2)->default(0);
            $t->boolean('is_default')->default(false);
            $t->integer('sort_order')->default(0);
            $t->timestampsTz();
            $t->unique(['combo_group_id', 'item_variant_id']);
        });
        DB::statement('ALTER TABLE combo_group_choices ADD CONSTRAINT combo_group_choices_delta_check CHECK (price_delta >= 0)');

        // Append-only like order_line_modifiers (D23). M11 deducts stock from these rows, not from the combo.
        Schema::create('order_line_components', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('order_line_id')->constrained('order_lines');
            $t->uuid('combo_group_id')->nullable();
            $t->string('group_name', 60);
            $t->foreignUuid('menu_item_id')->constrained('menu_items');
            $t->foreignUuid('item_variant_id')->constrained('item_variants');
            $t->string('name', 150);
            $t->string('variant_name', 60)->nullable();
            $t->decimal('price_delta', 12, 2)->default(0);
            $t->decimal('quantity', 8, 3)->default(1);
            $t->timestampTz('created_at')->useCurrent();
            $t->index('order_line_id');
        });
        DB::unprepared('CREATE TRIGGER order_line_components_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON order_line_components
            FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change()');

        Schema::table('kitchen_ticket_items', function (Blueprint $t) {
            $t->dropUnique(['order_line_id']);
            $t->foreignUuid('order_line_component_id')->nullable()->constrained('order_line_components');
            $t->string('combo_name', 120)->nullable();
        });
        DB::statement("CREATE UNIQUE INDEX kitchen_ticket_items_line_component_unique ON kitchen_ticket_items (order_line_id, COALESCE(order_line_component_id, '00000000-0000-0000-0000-000000000000'::uuid))");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS kitchen_ticket_items_line_component_unique');
        Schema::table('kitchen_ticket_items', function (Blueprint $t) {
            $t->dropConstrainedForeignId('order_line_component_id');
            $t->dropColumn('combo_name');
            $t->unique('order_line_id');
        });
        Schema::dropIfExists('order_line_components');
        Schema::dropIfExists('combo_group_choices');
        Schema::dropIfExists('combo_groups');
        DB::statement('ALTER TABLE menu_items DROP CONSTRAINT IF EXISTS menu_items_kind_check');
        Schema::table('menu_items', fn (Blueprint $t) => $t->dropColumn('kind'));
    }
};
