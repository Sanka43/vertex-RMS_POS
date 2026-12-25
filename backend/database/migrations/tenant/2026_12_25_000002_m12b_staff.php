<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** M12b staff (docs/m12-spec.md decisions 5–9, §b): employees, rota, attendance, cashier shift link. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('business_id')->constrained('businesses');
            $t->foreignUuid('user_id')->nullable()->unique()->constrained('users');
            $t->string('employee_code', 20);
            $t->string('first_name', 60);
            $t->string('last_name', 60)->nullable();
            $t->string('job_title', 60)->nullable();
            $t->string('phone', 20)->nullable();
            $t->text('nic_encrypted')->nullable();
            $t->decimal('hourly_rate', 12, 2)->nullable();
            $t->string('employment_status', 12)->default('active');
            $t->string('pin_hash')->nullable();
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampsTz();
            $t->unique(['business_id', 'employee_code']);
            $t->unique(['id', 'business_id']);
            $t->index(['business_id', 'employment_status', 'first_name']);
            $t->index('created_by');
        });
        DB::statement("ALTER TABLE employees ADD CONSTRAINT employees_check CHECK (employment_status IN ('active','on_leave','terminated')
            AND length(trim(first_name)) > 0 AND (hourly_rate IS NULL OR hourly_rate >= 0))");

        Schema::create('employee_branches', function (Blueprint $t) {
            $t->uuid('employee_id');
            $t->uuid('branch_id');
            $t->uuid('business_id');
            $t->primary(['employee_id', 'branch_id']);
            $t->foreign(['employee_id', 'business_id'])->references(['id', 'business_id'])->on('employees')->cascadeOnDelete();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->index('branch_id');
        });

        Schema::create('rota_shifts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('employee_id');
            $t->timestampTz('starts_at');
            $t->timestampTz('ends_at');
            $t->string('role', 40)->nullable();
            $t->boolean('published')->default(false);
            $t->foreignUuid('created_by')->constrained('users');
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['employee_id', 'business_id'])->references(['id', 'business_id'])->on('employees');
            $t->index(['branch_id', 'starts_at']);
            $t->index(['employee_id', 'starts_at']);
            $t->index('created_by');
        });
        DB::statement("ALTER TABLE rota_shifts ADD CONSTRAINT rota_shifts_time_check CHECK (ends_at > starts_at AND ends_at <= starts_at + interval '24 hours')");

        Schema::create('attendance_records', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('employee_id');
            $t->timestampTz('clock_in_at');
            $t->timestampTz('clock_out_at')->nullable();
            $t->string('source', 10);
            $t->foreignUuid('recorded_by')->nullable()->constrained('users');
            $t->foreignUuid('edited_by')->nullable()->constrained('users');
            $t->string('edit_reason', 255)->nullable();
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['employee_id', 'business_id'])->references(['id', 'business_id'])->on('employees');
            $t->index(['branch_id', 'clock_in_at']);
            $t->index(['employee_id', 'clock_in_at']);
            $t->index('recorded_by');
            $t->index('edited_by');
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE attendance_records
              ADD CONSTRAINT attendance_records_check CHECK (source IN ('pin','self','manager')
                  AND (clock_out_at IS NULL OR clock_out_at > clock_in_at)
                  AND (edited_by IS NULL) = (edit_reason IS NULL));
            CREATE UNIQUE INDEX attendance_one_open ON attendance_records (employee_id) WHERE clock_out_at IS NULL;
        SQL);

        // Decision 8: a cashier shift may name the employee behind the login.
        Schema::table('shifts', function (Blueprint $t) {
            $t->foreignUuid('employee_id')->nullable()->constrained('employees');
            $t->index('employee_id');
        });
    }

    public function down(): void
    {
        Schema::table('shifts', fn (Blueprint $t) => $t->dropConstrainedForeignId('employee_id'));
        Schema::dropIfExists('attendance_records');
        Schema::dropIfExists('rota_shifts');
        Schema::dropIfExists('employee_branches');
        Schema::dropIfExists('employees');
    }
};
