<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M8 customer book (spec §6.12 limited by §17.1; docs/m8-spec.md "Migrations").
 * Customers are per business and never deleted; anonymise clears personal fields instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->string('customer_code', 20);
            $t->string('first_name', 60);
            $t->string('last_name', 60)->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('email', 255)->nullable();
            $t->date('date_of_birth')->nullable();
            $t->text('notes')->nullable();
            $t->boolean('marketing_consent')->default(false);
            $t->timestampTz('consent_updated_at')->nullable();
            $t->string('status', 20)->default('active');
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampTz('anonymised_at')->nullable();
            $t->timestampsTz();
            $t->foreign('business_id')->references('id')->on('businesses');
            $t->unique(['business_id', 'customer_code']);
            $t->unique(['id', 'business_id']);
            $t->index(['business_id', 'status', 'first_name']);
            $t->index('created_by');
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE customers
              ADD CONSTRAINT customers_status_check CHECK (status IN ('active','inactive','anonymised')),
              ADD CONSTRAINT customers_name_check CHECK (status = 'anonymised' OR length(trim(first_name)) > 0),
              ADD CONSTRAINT customers_anonymised_check CHECK ((status = 'anonymised') = (anonymised_at IS NOT NULL));
            CREATE UNIQUE INDEX customers_phone_unique ON customers (business_id, phone)
              WHERE status <> 'anonymised' AND phone IS NOT NULL;
            CREATE UNIQUE INDEX customers_email_unique ON customers (business_id, lower(email))
              WHERE status <> 'anonymised' AND email IS NOT NULL;
            CREATE TRIGGER customers_no_delete BEFORE DELETE OR TRUNCATE ON customers
              FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change();
        SQL);

        // Codes C-000001…: UPDATE … RETURNING inside the create transaction (same pattern as branch_order_sequences).
        Schema::create('business_customer_sequences', function (Blueprint $t) {
            $t->foreignUuid('business_id')->primary()->constrained('businesses');
            $t->integer('last_number')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_customer_sequences');
        Schema::dropIfExists('customers');
    }
};
