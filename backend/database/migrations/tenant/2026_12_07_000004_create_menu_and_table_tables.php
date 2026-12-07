<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M3: business menu (categories, items, variants, modifiers) and branch data (prices, tax links, floors, tables).
 * "Same business" / "same branch" rules are enforced with composite foreign keys, not only in the app.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Targets for composite FKs: "this tax profile belongs to that branch".
        Schema::table('branch_tax_profiles', fn (Blueprint $t) => $t->unique(['id', 'branch_id']));

        Schema::create('menu_categories', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('business_id')->constrained('businesses');
            $t->string('name', 100);
            $t->string('description')->nullable();
            $t->integer('sort_order')->default(0);
            $t->timestampTz('archived_at')->nullable();
            $t->timestampsTz();
            $t->unique(['id', 'business_id']);
            $t->index(['business_id', 'sort_order', 'name']);
        });
        DB::statement('CREATE UNIQUE INDEX menu_categories_name_unique ON menu_categories (business_id, lower(name))');

        Schema::create('menu_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('category_id');
            $t->string('name', 150);
            $t->string('sku', 40)->nullable();
            $t->text('description')->nullable();
            $t->string('item_type', 20)->default('food');
            $t->boolean('is_kitchen_item')->default(true);
            $t->integer('sort_order')->default(0);
            $t->timestampTz('archived_at')->nullable();
            $t->timestampsTz();
            $t->foreign('business_id')->references('id')->on('businesses');
            $t->foreign(['category_id', 'business_id'])->references(['id', 'business_id'])->on('menu_categories');
            $t->unique(['id', 'business_id']);
            $t->index(['business_id', 'sort_order', 'name']);
            $t->index(['category_id', 'sort_order', 'name']);
        });
        DB::statement("ALTER TABLE menu_items ADD CONSTRAINT menu_items_type_check CHECK (item_type IN ('food','beverage','other'))");
        DB::statement('CREATE UNIQUE INDEX menu_items_sku_unique ON menu_items (business_id, sku) WHERE sku IS NOT NULL');

        Schema::create('item_variants', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('menu_item_id')->constrained('menu_items');
            $t->string('name', 60);
            $t->decimal('base_price', 12, 2);
            $t->integer('sort_order')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();
            $t->unique(['menu_item_id', 'name']);
        });
        DB::statement('ALTER TABLE item_variants ADD CONSTRAINT item_variants_price_check CHECK (base_price >= 0)');

        Schema::create('modifier_groups', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('business_id')->constrained('businesses');
            $t->string('name', 100);
            $t->smallInteger('min_select')->default(0);
            $t->smallInteger('max_select')->default(1);
            $t->timestampTz('archived_at')->nullable();
            $t->timestampsTz();
            $t->unique(['business_id', 'name']);
            $t->unique(['id', 'business_id']);
        });
        DB::statement('ALTER TABLE modifier_groups ADD CONSTRAINT modifier_groups_select_check CHECK (min_select >= 0 AND max_select >= 1 AND max_select >= min_select)');

        Schema::create('modifier_options', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('modifier_group_id')->constrained('modifier_groups');
            $t->string('name', 100);
            $t->decimal('price_delta', 12, 2)->default(0);
            $t->integer('sort_order')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();
            $t->unique(['modifier_group_id', 'name']);
        });
        DB::statement('ALTER TABLE modifier_options ADD CONSTRAINT modifier_options_price_check CHECK (price_delta >= 0)');

        // business_id is carried here only so the DB can enforce "item and group share a business" (spec D18).
        Schema::create('menu_item_modifier_groups', function (Blueprint $t) {
            $t->uuid('menu_item_id');
            $t->uuid('modifier_group_id');
            $t->uuid('business_id');
            $t->integer('sort_order')->default(0);
            $t->primary(['menu_item_id', 'modifier_group_id']);
            $t->foreign(['menu_item_id', 'business_id'])->references(['id', 'business_id'])->on('menu_items')->cascadeOnDelete();
            $t->foreign(['modifier_group_id', 'business_id'])->references(['id', 'business_id'])->on('modifier_groups');
            $t->index('modifier_group_id');
        });

        Schema::create('branch_menu_prices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('branch_id')->constrained('branches');
            $t->foreignUuid('item_variant_id')->constrained('item_variants');
            $t->decimal('price', 12, 2)->nullable();
            $t->boolean('is_available')->default(true);
            $t->timestampsTz();
            $t->unique(['branch_id', 'item_variant_id']);
            $t->index('item_variant_id');
        });
        DB::statement('ALTER TABLE branch_menu_prices ADD CONSTRAINT branch_menu_prices_price_check CHECK (price IS NULL OR price >= 0)');

        Schema::create('menu_item_tax_profiles', function (Blueprint $t) {
            $t->uuid('branch_id');
            $t->uuid('menu_item_id');
            $t->uuid('tax_profile_id');
            $t->primary(['branch_id', 'menu_item_id', 'tax_profile_id']);
            $t->foreign('branch_id')->references('id')->on('branches');
            $t->foreign('menu_item_id')->references('id')->on('menu_items')->cascadeOnDelete();
            $t->foreign(['tax_profile_id', 'branch_id'])->references(['id', 'branch_id'])->on('branch_tax_profiles');
            $t->index('menu_item_id');
            $t->index('tax_profile_id');
        });

        Schema::create('floors', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('branch_id')->constrained('branches');
            $t->string('name', 60);
            $t->integer('sort_order')->default(0);
            $t->timestampTz('archived_at')->nullable();
            $t->timestampsTz();
            $t->unique(['id', 'branch_id']);
            $t->index(['branch_id', 'sort_order', 'name']);
        });
        DB::statement('CREATE UNIQUE INDEX floors_name_unique ON floors (branch_id, lower(name)) WHERE archived_at IS NULL');

        Schema::create('dining_tables', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('branch_id');
            $t->uuid('floor_id');
            $t->string('code', 20);
            $t->smallInteger('seats');
            $t->string('status', 20)->default('available');
            $t->integer('sort_order')->default(0);
            $t->timestampTz('archived_at')->nullable();
            $t->timestampsTz();
            $t->foreign('branch_id')->references('id')->on('branches');
            $t->foreign(['floor_id', 'branch_id'])->references(['id', 'branch_id'])->on('floors');
            $t->unique(['branch_id', 'code']);
            $t->index(['floor_id', 'sort_order', 'code']);
            $t->index(['branch_id', 'status']);
        });
        DB::statement('ALTER TABLE dining_tables ADD CONSTRAINT dining_tables_code_upper CHECK (code = upper(code))');
        DB::statement('ALTER TABLE dining_tables ADD CONSTRAINT dining_tables_seats_check CHECK (seats BETWEEN 1 AND 50)');
        DB::statement("ALTER TABLE dining_tables ADD CONSTRAINT dining_tables_status_check CHECK (status IN ('available','occupied','reserved','out_of_service'))");
    }

    public function down(): void
    {
        foreach (['dining_tables', 'floors', 'menu_item_tax_profiles', 'branch_menu_prices', 'menu_item_modifier_groups',
            'modifier_options', 'modifier_groups', 'item_variants', 'menu_items', 'menu_categories'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('branch_tax_profiles', fn (Blueprint $t) => $t->dropUnique(['id', 'branch_id']));
    }
};
