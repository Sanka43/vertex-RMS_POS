<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M11b recipes (docs/m11-spec.md decision 7 + §b): versioned recipes per menu item (all variants) or per variant, and prep
 * recipes used as sub-recipes. Versions of one recipe share family_id; at most one active version per family and per
 * (menu item, variant). Lines name a stock item or a sub-recipe family, with unit, base quantity and preparation loss %.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('family_id');
            $t->string('kind', 10)->default('menu');
            $t->uuid('menu_item_id')->nullable();
            $t->foreignUuid('item_variant_id')->nullable()->constrained('item_variants');
            $t->string('name', 120)->nullable();
            $t->integer('version');
            $t->string('status', 10)->default('draft');
            $t->decimal('yield_quantity', 12, 3)->default(1);
            $t->text('notes')->nullable();
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('activated_at')->nullable();
            $t->timestampsTz();
            $t->foreign('business_id')->references('id')->on('businesses');
            $t->foreign(['menu_item_id', 'business_id'])->references(['id', 'business_id'])->on('menu_items');
            $t->unique(['family_id', 'version']);
            $t->index('menu_item_id');
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE recipes
              ADD CONSTRAINT recipes_kind_check CHECK (kind IN ('menu','prep')),
              ADD CONSTRAINT recipes_status_check CHECK (status IN ('draft','active','archived')),
              ADD CONSTRAINT recipes_yield_check CHECK (yield_quantity > 0),
              ADD CONSTRAINT recipes_target_check CHECK ((kind = 'menu' AND menu_item_id IS NOT NULL) OR (kind = 'prep' AND menu_item_id IS NULL AND item_variant_id IS NULL AND name IS NOT NULL));
            CREATE UNIQUE INDEX recipes_one_active_family ON recipes (family_id) WHERE status = 'active';
            CREATE UNIQUE INDEX recipes_one_active_target ON recipes (menu_item_id, COALESCE(item_variant_id, '00000000-0000-0000-0000-000000000000'::uuid))
              WHERE status = 'active' AND kind = 'menu';
        SQL);

        Schema::create('recipe_lines', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('recipe_id')->constrained('recipes')->cascadeOnDelete();
            $t->foreignUuid('inventory_item_id')->nullable()->constrained('inventory_items');
            $t->uuid('sub_family_id')->nullable();
            $t->decimal('quantity', 14, 3);
            $t->foreignUuid('unit_id')->nullable()->constrained('units_of_measure');
            $t->decimal('base_quantity', 14, 3);
            $t->decimal('loss_percent', 5, 2)->default(0);
            $t->integer('sort_order')->default(0);
            $t->string('note', 120)->nullable();
            $t->index('recipe_id');
            $t->index('inventory_item_id');
        });
        DB::statement('ALTER TABLE recipe_lines
            ADD CONSTRAINT recipe_lines_one_source_check CHECK ((inventory_item_id IS NULL) <> (sub_family_id IS NULL)),
            ADD CONSTRAINT recipe_lines_quantity_check CHECK (quantity > 0 AND base_quantity > 0),
            ADD CONSTRAINT recipe_lines_loss_check CHECK (loss_percent >= 0 AND loss_percent < 100)');
    }

    public function down(): void
    {
        Schema::dropIfExists('recipe_lines');
        Schema::dropIfExists('recipes');
    }
};
