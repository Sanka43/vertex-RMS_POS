<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M5: kitchen display (docs/m5-spec.md §2, decisions D18-D22).
 * Same-branch / same-order rules are composite foreign keys. No cascading deletes.
 * Every branch gets a default station from a DB trigger, so all branch-creation paths are covered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_order_sequences', fn (Blueprint $t) => $t->integer('last_ticket_number')->default(0));
        Schema::table('order_lines', fn (Blueprint $t) => $t->timestampTz('kitchen_updated_at')->nullable());

        Schema::create('kitchen_stations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->string('name', 60);
            $t->string('station_code', 20);
            $t->boolean('is_default')->default(false);
            $t->integer('sort_order')->default(0);
            $t->timestampTz('archived_at')->nullable();
            $t->timestampsTz();
            $t->foreign('business_id')->references('id')->on('businesses');
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->unique(['branch_id', 'station_code']);
            $t->unique(['id', 'branch_id']);
            $t->index(['branch_id', 'sort_order']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE kitchen_stations
              ADD CONSTRAINT kitchen_stations_code_check CHECK (station_code ~ '^[A-Z0-9_-]+$'),
              ADD CONSTRAINT kitchen_stations_sort_check CHECK (sort_order BETWEEN 0 AND 9999),
              ADD CONSTRAINT kitchen_stations_default_live_check CHECK (NOT (is_default AND archived_at IS NOT NULL));
            CREATE UNIQUE INDEX kitchen_stations_one_default ON kitchen_stations (branch_id) WHERE is_default;
            CREATE UNIQUE INDEX kitchen_stations_name_unique ON kitchen_stations (branch_id, lower(name)) WHERE archived_at IS NULL;
        SQL);

        Schema::create('kitchen_station_menu_items', function (Blueprint $t) {
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('station_id');
            $t->uuid('menu_item_id');
            $t->timestampTz('created_at')->useCurrent();
            $t->primary(['branch_id', 'menu_item_id']);
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['station_id', 'branch_id'])->references(['id', 'branch_id'])->on('kitchen_stations');
            $t->foreign(['menu_item_id', 'business_id'])->references(['id', 'business_id'])->on('menu_items');
            $t->index('station_id');
            $t->index('menu_item_id');
        });

        Schema::create('kitchen_tickets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $t->uuid('branch_id');
            $t->uuid('order_id');
            $t->uuid('station_id');
            $t->uuid('send_batch_id');
            $t->integer('ticket_number');
            $t->date('business_date');
            $t->string('status', 15)->default('new');
            $t->string('priority', 10)->default('normal');
            $t->string('order_number', 20);
            $t->string('order_type', 10);
            $t->string('table_code', 20)->nullable();
            $t->string('note')->nullable();
            $t->foreignUuid('sent_by')->constrained('users');
            $t->timestampTz('received_at');
            $t->timestampTz('completed_at')->nullable();
            $t->timestampsTz();
            $t->foreign(['branch_id', 'business_id'])->references(['id', 'business_id'])->on('branches');
            $t->foreign(['order_id', 'branch_id'])->references(['id', 'branch_id'])->on('orders');
            $t->foreign(['station_id', 'branch_id'])->references(['id', 'branch_id'])->on('kitchen_stations');
            $t->unique(['send_batch_id', 'station_id']);
            $t->unique(['id', 'order_id']);
            $t->index(['branch_id', 'station_id', 'status', 'received_at']);
            $t->index(['branch_id', 'updated_at']);
            $t->index(['branch_id', 'business_date', 'ticket_number']);
            $t->index('order_id');
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE kitchen_tickets
              ADD CONSTRAINT kitchen_tickets_status_check CHECK (status IN ('new','in_progress','ready','completed','cancelled')),
              ADD CONSTRAINT kitchen_tickets_priority_check CHECK (priority IN ('normal','rush')),
              ADD CONSTRAINT kitchen_tickets_number_check CHECK (ticket_number > 0),
              ADD CONSTRAINT kitchen_tickets_completed_check CHECK ((status = 'completed') = (completed_at IS NOT NULL));
        SQL);

        Schema::create('kitchen_ticket_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('ticket_id');
            $t->uuid('order_id');
            $t->uuid('order_line_id');
            $t->string('item_name', 120);
            $t->string('variant_name', 60)->nullable();
            $t->decimal('quantity', 8, 3);
            $t->jsonb('modifiers')->default('[]');
            $t->string('line_note')->nullable();
            $t->string('status', 15)->default('pending');
            foreach (['started_at', 'ready_at', 'served_at', 'cancelled_at'] as $c) {
                $t->timestampTz($c)->nullable();
            }
            $t->timestampsTz();
            $t->foreign(['ticket_id', 'order_id'])->references(['id', 'order_id'])->on('kitchen_tickets');
            $t->foreign(['order_line_id', 'order_id'])->references(['id', 'order_id'])->on('order_lines');
            $t->unique('order_line_id');
            $t->unique(['id', 'ticket_id']);
            $t->index(['ticket_id', 'status']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE kitchen_ticket_items
              ADD CONSTRAINT kitchen_ticket_items_status_check CHECK (status IN ('pending','preparing','ready','served','cancelled')),
              ADD CONSTRAINT kitchen_ticket_items_qty_check CHECK (quantity > 0),
              ADD CONSTRAINT kitchen_ticket_items_cancel_check CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL));
        SQL);

        Schema::create('kitchen_ticket_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('ticket_id');
            $t->uuid('ticket_item_id')->nullable();
            $t->string('event_type', 15);
            $t->string('from_status', 15)->nullable();
            $t->string('to_status', 15)->nullable();
            $t->foreignUuid('user_id')->constrained('users');
            $t->timestampTz('created_at')->useCurrent();
            $t->foreign('ticket_id')->references('id')->on('kitchen_tickets');
            $t->foreign(['ticket_item_id', 'ticket_id'])->references(['id', 'ticket_id'])->on('kitchen_ticket_items');
            $t->index(['ticket_id', 'created_at']);
            $t->index('ticket_item_id');
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE kitchen_ticket_events
              ADD CONSTRAINT kitchen_ticket_events_type_check CHECK (event_type IN ('sent','bumped','recalled','rush_on','rush_off','cancelled'));
            CREATE TRIGGER kitchen_ticket_events_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON kitchen_ticket_events
                FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change();
            CREATE TRIGGER kitchen_tickets_no_delete BEFORE DELETE OR TRUNCATE ON kitchen_tickets
                FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change();
            CREATE TRIGGER kitchen_ticket_items_no_delete BEFORE DELETE OR TRUNCATE ON kitchen_ticket_items
                FOR EACH STATEMENT EXECUTE FUNCTION forbid_history_change();

            CREATE FUNCTION kds_default_station() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO kitchen_stations (id, business_id, branch_id, name, station_code, is_default, sort_order, created_at, updated_at)
                VALUES (gen_random_uuid(), NEW.business_id, NEW.id, 'Kitchen', 'MAIN', true, 0, now(), now());
                RETURN NULL;
            END $$;
            CREATE TRIGGER branches_default_station AFTER INSERT ON branches FOR EACH ROW EXECUTE FUNCTION kds_default_station();

            INSERT INTO kitchen_stations (id, business_id, branch_id, name, station_code, is_default, sort_order, created_at, updated_at)
            SELECT gen_random_uuid(), b.business_id, b.id, 'Kitchen', 'MAIN', true, 0, now(), now() FROM branches b;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS branches_default_station ON branches; DROP FUNCTION IF EXISTS kds_default_station();');
        foreach (['kitchen_ticket_events', 'kitchen_ticket_items', 'kitchen_tickets', 'kitchen_station_menu_items', 'kitchen_stations'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('order_lines', fn (Blueprint $t) => $t->dropColumn('kitchen_updated_at'));
        Schema::table('branch_order_sequences', fn (Blueprint $t) => $t->dropColumn('last_ticket_number'));
    }
};
