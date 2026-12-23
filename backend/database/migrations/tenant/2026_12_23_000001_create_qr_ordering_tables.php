<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M10b QR table ordering (docs/m10b-security.md §3-§7).
 * - qr_tokens: SHA-256 hash only; rotated/deactivated rows stay (inactive) so the 410 works. One active token per table.
 * - qr_sessions: one per phone; cookie stored as a hash; bound to (table, token).
 * - qr_orders: one per customer submit; unique (qr_session_id, submit_id) is the idempotency guarantee (Aegis M2).
 * - order_lines: approved_at (H5; POS lines get now() from the column default), source, rejection fields, deleted_at
 *   (rejected / timed-out QR lines are soft-deleted; the no-delete trigger still forbids real deletes).
 * - Lines, tickets and kitchen events a customer causes have no user, so those user columns become nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $t) {
            $t->boolean('qr_requires_approval')->default(true); // H5
            $t->decimal('qr_max_order_value', 12, 2)->default('50000.00'); // H4
        });
        DB::statement('ALTER TABLE branches ADD CONSTRAINT branches_qr_max_order_value_check CHECK (qr_max_order_value > 0)');

        Schema::table('menu_items', fn (Blueprint $t) => $t->boolean('qr_visible')->default(true));

        Schema::create('qr_tokens', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('branch_id');
            $t->uuid('table_id');
            $t->char('token_hash', 64)->unique();
            $t->boolean('active')->default(true);
            $t->foreignUuid('created_by')->nullable()->constrained('users');
            $t->timestampTz('deactivated_at')->nullable();
            $t->foreignUuid('deactivated_by')->nullable()->constrained('users');
            $t->string('deactivated_reason', 20)->nullable(); // rotated | deactivated
            $t->timestampsTz();
            $t->foreign(['table_id', 'branch_id'])->references(['id', 'branch_id'])->on('dining_tables');
            $t->index(['branch_id', 'table_id']);
        });
        DB::statement('CREATE UNIQUE INDEX qr_tokens_one_active_per_table ON qr_tokens (table_id) WHERE active');
        DB::statement("ALTER TABLE qr_tokens ADD CONSTRAINT qr_tokens_reason_check CHECK (deactivated_reason IS NULL OR deactivated_reason IN ('rotated','deactivated'))");

        Schema::create('qr_sessions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('branch_id');
            $t->uuid('table_id');
            $t->foreignUuid('qr_token_id')->constrained('qr_tokens');
            $t->char('cookie_hash', 64)->unique();
            $t->string('ip_address', 45)->nullable();
            $t->timestampTz('last_seen_at');
            $t->timestampTz('expires_at'); // absolute, 12 h
            $t->timestampTz('closed_at')->nullable();
            $t->string('close_reason', 30)->nullable();
            $t->timestampsTz();
            $t->foreign(['table_id', 'branch_id'])->references(['id', 'branch_id'])->on('dining_tables');
            $t->index(['table_id', 'closed_at']);
        });

        Schema::create('qr_orders', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('branch_id');
            $t->uuid('table_id');
            $t->foreignUuid('qr_session_id')->constrained('qr_sessions');
            $t->uuid('submit_id');
            $t->foreignUuid('order_id')->nullable()->constrained('orders');
            $t->smallInteger('line_count')->default(0);
            $t->decimal('total', 12, 2)->default(0);
            $t->jsonb('response')->nullable(); // first answer, replayed for the same submit_id
            $t->timestampsTz();
            $t->unique(['qr_session_id', 'submit_id']); // Aegis M2
            $t->foreign(['table_id', 'branch_id'])->references(['id', 'branch_id'])->on('dining_tables');
            $t->index(['branch_id', 'created_at']);
        });

        Schema::create('qr_service_requests', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('branch_id');
            $t->uuid('table_id');
            $t->foreignUuid('qr_session_id')->constrained('qr_sessions');
            $t->string('type', 10);
            $t->string('status', 12)->default('open');
            $t->timestampTz('handled_at')->nullable();
            $t->foreignUuid('handled_by')->nullable()->constrained('users');
            $t->timestampsTz();
            $t->foreign(['table_id', 'branch_id'])->references(['id', 'branch_id'])->on('dining_tables');
            $t->index(['branch_id', 'status']);
        });
        DB::statement("ALTER TABLE qr_service_requests ADD CONSTRAINT qr_service_requests_type_check CHECK (type IN ('waiter','bill'))");
        DB::statement("ALTER TABLE qr_service_requests ADD CONSTRAINT qr_service_requests_status_check CHECK (status IN ('open','acknowledged','dismissed'))");
        // One open request per type per table (dupes return the existing one).
        DB::statement("CREATE UNIQUE INDEX qr_service_requests_one_open ON qr_service_requests (table_id, type) WHERE status = 'open'");

        Schema::table('order_lines', function (Blueprint $t) {
            $t->string('source', 10)->default('pos');
            $t->foreignUuid('qr_order_id')->nullable()->constrained('qr_orders');
            $t->timestampTz('approved_at')->nullable()->useCurrent();
            $t->foreignUuid('approved_by')->nullable()->constrained('users');
            $t->string('rejected_reason')->nullable();
            $t->foreignUuid('rejected_by')->nullable()->constrained('users');
            $t->timestampTz('expired_at')->nullable();
            $t->softDeletesTz();
            $t->index('qr_order_id');
        });
        DB::statement("ALTER TABLE order_lines ADD CONSTRAINT order_lines_source_check CHECK (source IN ('pos','qr'))");
        DB::statement('CREATE INDEX order_lines_qr_pending ON order_lines (created_at) WHERE approved_at IS NULL AND deleted_at IS NULL');
        DB::statement('ALTER TABLE order_lines ALTER COLUMN added_by DROP NOT NULL');
        DB::statement('ALTER TABLE kitchen_tickets ALTER COLUMN sent_by DROP NOT NULL');
        DB::statement('ALTER TABLE kitchen_ticket_events ALTER COLUMN user_id DROP NOT NULL');
    }

    public function down(): void
    {
        Schema::table('order_lines', function (Blueprint $t) {
            $t->dropForeign(['qr_order_id']);
            $t->dropForeign(['approved_by']);
            $t->dropForeign(['rejected_by']);
            $t->dropColumn(['source', 'qr_order_id', 'approved_at', 'approved_by', 'rejected_reason', 'rejected_by', 'expired_at', 'deleted_at']);
        });
        foreach (['qr_service_requests', 'qr_orders', 'qr_sessions', 'qr_tokens'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('menu_items', fn (Blueprint $t) => $t->dropColumn('qr_visible'));
        DB::statement('ALTER TABLE branches DROP CONSTRAINT IF EXISTS branches_qr_max_order_value_check');
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn(['qr_requires_approval', 'qr_max_order_value']));
    }
};
