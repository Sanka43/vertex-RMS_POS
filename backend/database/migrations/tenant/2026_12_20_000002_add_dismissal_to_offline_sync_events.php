<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** M7 carried-over POS "Dismiss" for rejected offline events (docs/m7-spec.md). Dismissing only hides an event. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offline_sync_events', function (Blueprint $t) {
            $t->timestampTz('dismissed_at')->nullable();
            $t->foreignUuid('dismissed_by')->nullable()->constrained('users');
            $t->string('dismiss_reason')->nullable(); // required by the API for a rejected payment.cash
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE offline_sync_events
              ADD CONSTRAINT offline_sync_events_dismiss_check CHECK ((dismissed_at IS NULL) = (dismissed_by IS NULL)
                  AND (dismiss_reason IS NULL OR dismissed_at IS NOT NULL)),
              ADD CONSTRAINT offline_sync_events_dismiss_status_check CHECK (dismissed_at IS NULL OR status = 'rejected');
            CREATE INDEX offline_sync_events_review_index ON offline_sync_events (branch_id, status, created_at) WHERE dismissed_at IS NULL;
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS offline_sync_events_review_index');
        Schema::table('offline_sync_events', function (Blueprint $t) {
            $t->dropConstrainedForeignId('dismissed_by');
            $t->dropColumn(['dismissed_at', 'dismiss_reason']);
        });
    }
};
