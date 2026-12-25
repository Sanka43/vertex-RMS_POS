<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M12a customers & loyalty (docs/m12-spec.md decisions 1–4, §a).
 * Consent keeps the M8 `marketing_consent` column (the spec's marketing_opt_in) and adds opt-in/out times and source.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $t) {
            $t->timestampTz('opt_in_at')->nullable();
            $t->timestampTz('opt_out_at')->nullable();
            $t->string('consent_source', 10)->nullable();
            $t->integer('points_balance')->default(0);
            $t->uuid('loyalty_tier_id')->nullable();
        });
        DB::statement("ALTER TABLE customers ADD CONSTRAINT customers_consent_source_check CHECK (consent_source IS NULL OR consent_source IN ('pos','qr','admin','import')),
            ADD CONSTRAINT customers_points_check CHECK (points_balance >= 0)");

        Schema::create('customer_notes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('customer_id');
            $t->string('kind', 12);
            $t->string('body', 500);
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampsTz();
            $t->foreign(['customer_id', 'business_id'])->references(['id', 'business_id'])->on('customers');
            $t->index(['customer_id', 'kind']);
            $t->index('created_by');
        });
        DB::statement("ALTER TABLE customer_notes ADD CONSTRAINT customer_notes_kind_check CHECK (kind IN ('note','allergy','favourite','seating','tag')),
            ADD CONSTRAINT customer_notes_body_check CHECK (length(trim(body)) > 0)");

        Schema::create('loyalty_programs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('business_id')->unique()->constrained('businesses');
            $t->boolean('is_enabled')->default(false);
            $t->decimal('earn_per_lkr', 12, 2)->default(100);
            $t->decimal('point_value_lkr', 12, 2)->default(1);
            $t->decimal('max_redeem_percent', 5, 2)->default(50);
            $t->integer('min_redeem_points')->default(0);
            $t->timestampsTz();
            $t->unique(['id', 'business_id']);
        });
        DB::statement('ALTER TABLE loyalty_programs ADD CONSTRAINT loyalty_programs_check CHECK (earn_per_lkr > 0 AND point_value_lkr > 0
            AND max_redeem_percent BETWEEN 0 AND 100 AND min_redeem_points >= 0)');

        Schema::create('loyalty_tiers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('loyalty_program_id');
            $t->string('name', 40);
            $t->decimal('min_spend', 14, 2)->default(0);
            $t->decimal('multiplier', 5, 2)->default(1);
            $t->timestampsTz();
            $t->foreign(['loyalty_program_id', 'business_id'])->references(['id', 'business_id'])->on('loyalty_programs');
            $t->unique(['loyalty_program_id', 'name']);
            $t->unique(['loyalty_program_id', 'min_spend']);
        });
        DB::statement('ALTER TABLE loyalty_tiers ADD CONSTRAINT loyalty_tiers_check CHECK (min_spend >= 0 AND multiplier >= 1 AND multiplier <= 10 AND length(trim(name)) > 0)');
        DB::statement('ALTER TABLE customers ADD CONSTRAINT customers_loyalty_tier_fk FOREIGN KEY (loyalty_tier_id) REFERENCES loyalty_tiers (id) ON DELETE SET NULL');
        DB::statement('CREATE INDEX customers_loyalty_tier_idx ON customers (loyalty_tier_id)');

        Schema::table('orders', function (Blueprint $t) {
            $t->integer('loyalty_points_redeemed')->default(0);
            $t->decimal('loyalty_discount', 12, 2)->default(0);
        });
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_loyalty_check CHECK (loyalty_points_redeemed >= 0 AND loyalty_discount >= 0
            AND (loyalty_points_redeemed = 0) = (loyalty_discount = 0) AND (loyalty_points_redeemed = 0 OR customer_id IS NOT NULL))');

        // Append-only ledger; customers.points_balance is its projection.
        Schema::create('loyalty_transactions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('customer_id');
            $t->foreignUuid('order_id')->nullable()->constrained('orders');
            $t->uuid('feedback_id')->nullable();
            $t->string('type', 10);
            $t->integer('points');
            $t->integer('balance_after');
            $t->string('reason', 255)->nullable();
            $t->foreignUuid('created_by')->nullable()->constrained('users');
            $t->timestampTz('created_at');
            $t->foreign(['customer_id', 'business_id'])->references(['id', 'business_id'])->on('customers');
            $t->index(['customer_id', 'created_at']);
            $t->index('order_id');
            $t->index('created_by');
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE loyalty_transactions
              ADD CONSTRAINT loyalty_transactions_type_check CHECK (type IN ('earn','redeem','adjust','expire','reverse')),
              ADD CONSTRAINT loyalty_transactions_sign_check CHECK (points <> 0 AND balance_after >= 0
                  AND (type <> 'earn' OR points > 0) AND (type NOT IN ('redeem','expire') OR points < 0));
            CREATE UNIQUE INDEX loyalty_transactions_earn_once ON loyalty_transactions (order_id) WHERE type = 'earn';
            CREATE TRIGGER loyalty_transactions_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON loyalty_transactions
              FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change();
        SQL);

        Schema::create('customer_feedback', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('customer_id')->nullable();
            $t->uuid('order_id')->nullable();
            $t->smallInteger('rating');
            $t->string('channel', 10);
            $t->text('comment')->nullable();
            $t->string('status', 10)->default('open');
            $t->text('recovery_action')->nullable();
            $t->integer('goodwill_points')->default(0);
            $t->string('voucher_code', 40)->nullable();
            $t->foreignUuid('resolved_by')->nullable()->constrained('users');
            $t->timestampTz('resolved_at')->nullable();
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['order_id', 'branch_id'])->references(['id', 'branch_id'])->on('orders');
            $t->foreign(['customer_id', 'business_id'])->references(['id', 'business_id'])->on('customers');
            $t->index(['branch_id', 'status', 'created_at']);
            $t->index('customer_id');
            $t->index('order_id');
            $t->index(['business_id', 'created_at']);
            $t->index('created_by');
            $t->index('resolved_by');
        });
        DB::statement("ALTER TABLE customer_feedback
            ADD CONSTRAINT customer_feedback_check CHECK (rating BETWEEN 1 AND 5 AND goodwill_points >= 0
                AND channel IN ('pos','qr','phone','online','other') AND status IN ('open','resolved')
                AND (status = 'resolved') = (resolved_at IS NOT NULL) AND (goodwill_points = 0 OR customer_id IS NOT NULL))");
        DB::statement('ALTER TABLE loyalty_transactions ADD CONSTRAINT loyalty_transactions_feedback_fk FOREIGN KEY (feedback_id) REFERENCES customer_feedback (id)');
        DB::statement('CREATE INDEX loyalty_transactions_feedback_idx ON loyalty_transactions (feedback_id)');

        // Decision 4: rules evaluated on read, never materialised.
        Schema::create('customer_segments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('business_id')->constrained('businesses');
            $t->string('name', 80);
            $t->jsonb('rules');
            $t->foreignUuid('promotion_id')->nullable()->constrained('promotions');
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampsTz();
            $t->unique(['business_id', 'name']);
            $t->index('promotion_id');
            $t->index('created_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_segments');
        DB::statement('ALTER TABLE loyalty_transactions DROP CONSTRAINT IF EXISTS loyalty_transactions_feedback_fk');
        Schema::dropIfExists('customer_feedback');
        Schema::dropIfExists('loyalty_transactions');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_loyalty_check');
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['loyalty_points_redeemed', 'loyalty_discount']));
        DB::statement('ALTER TABLE customers DROP CONSTRAINT IF EXISTS customers_loyalty_tier_fk, DROP CONSTRAINT IF EXISTS customers_consent_source_check, DROP CONSTRAINT IF EXISTS customers_points_check');
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn(['opt_in_at', 'opt_out_at', 'consent_source', 'points_balance', 'loyalty_tier_id']));
        Schema::dropIfExists('loyalty_tiers');
        Schema::dropIfExists('loyalty_programs');
        Schema::dropIfExists('customer_notes');
    }
};
