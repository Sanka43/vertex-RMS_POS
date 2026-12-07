<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('businesses', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('legal_name')->nullable();
            $t->string('business_code', 20)->unique();
            $t->string('registration_number')->nullable();
            $t->char('country_code', 2)->default('LK');
            $t->char('base_currency', 3)->default('LKR');
            $t->string('timezone', 60)->default('Asia/Colombo');
            $t->string('status', 20)->default('active');
            $t->timestampsTz();
        });

        Schema::create('branches', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('business_id')->constrained('businesses');
            $t->string('branch_code', 20);
            $t->string('name');
            $t->string('address')->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('email')->nullable();
            $t->string('timezone', 60);
            $t->char('currency', 3);
            $t->string('status', 20)->default('active');
            $t->timestampsTz();
            $t->unique(['business_id', 'branch_code']);
            // Lets other tables enforce "this branch belongs to that business".
            $t->unique(['id', 'business_id']);
        });

        Schema::create('branch_tax_profiles', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('branch_id')->constrained('branches');
            $t->string('tax_name', 60);
            $t->decimal('rate', 9, 4);
            $t->string('tax_type', 20)->default('tax');
            $t->boolean('is_inclusive')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();
            $t->index('branch_id');
        });
        DB::statement('ALTER TABLE branch_tax_profiles ADD CONSTRAINT tax_rate_range CHECK (rate >= 0 AND rate <= 100)');
        DB::statement("ALTER TABLE branch_tax_profiles ADD CONSTRAINT tax_type_check CHECK (tax_type IN ('tax','service_charge'))");
    }

    public function down(): void
    {
        foreach (['branch_tax_profiles', 'branches', 'businesses'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
