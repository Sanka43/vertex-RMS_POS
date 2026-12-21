<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** M9 backup and restore history (docs/m9-spec.md area 1 "Records"). Step names only: raw errors go to the log. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_backup_records', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('tenant_id')->nullable()->constrained('tenants'); // null = control database
            $t->string('kind', 20);
            $t->string('status', 20)->default('running');
            $t->string('copy_status', 20)->default('pending');
            $t->string('file_name')->nullable();
            $t->unsignedBigInteger('size_bytes')->nullable();
            $t->char('sha256', 64)->nullable();
            $t->string('schema_version')->nullable();
            $t->string('app_key_id', 32)->nullable();
            $t->timestampTz('started_at');
            $t->timestampTz('finished_at')->nullable();
            $t->string('failed_step', 40)->nullable();
            $t->timestampTz('pruned_at')->nullable();
            $t->index(['tenant_id', 'status', 'finished_at']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE platform_backup_records
              ADD CONSTRAINT platform_backup_records_kind_check CHECK (kind IN ('scheduled','pre_upgrade','manual')),
              ADD CONSTRAINT platform_backup_records_status_check CHECK (status IN ('running','succeeded','failed')),
              ADD CONSTRAINT platform_backup_records_copy_check CHECK (copy_status IN ('pending','succeeded','failed','not_configured')),
              ADD CONSTRAINT platform_backup_records_finished_check CHECK ((status = 'running') = (finished_at IS NULL)),
              ADD CONSTRAINT platform_backup_records_file_check CHECK (status <> 'succeeded'
                  OR (file_name IS NOT NULL AND size_bytes IS NOT NULL AND sha256 IS NOT NULL));
        SQL);

        Schema::create('platform_restore_records', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('backup_id')->nullable(); // no FK: the backup may come from an older control database
            $t->foreignUuid('tenant_id')->nullable()->constrained('tenants');
            $t->string('kind', 20);
            $t->string('status', 20)->default('running');
            $t->jsonb('checks')->default('{}'); // holds database names for undo: never return it from the API
            $t->timestampTz('started_at');
            $t->timestampTz('finished_at')->nullable();
            $t->string('operator');
            $t->index(['tenant_id', 'kind', 'finished_at']);
            $t->index(['kind', 'finished_at']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE platform_restore_records
              ADD CONSTRAINT platform_restore_records_kind_check CHECK (kind IN ('drill','restore')),
              ADD CONSTRAINT platform_restore_records_status_check CHECK (status IN ('running','succeeded','failed')),
              ADD CONSTRAINT platform_restore_records_finished_check CHECK ((status = 'running') = (finished_at IS NULL));
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_restore_records');
        Schema::dropIfExists('platform_backup_records');
    }
};
