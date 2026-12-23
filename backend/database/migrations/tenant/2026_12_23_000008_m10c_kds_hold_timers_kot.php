<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M10c c4 (docs/m10c-spec.md §c4): held tickets, fire time, KOT print count, item prep time.
 * kitchen_ticket_items.prep_minutes is a send-time snapshot so target_minutes needs no join.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kitchen_tickets', function (Blueprint $t) {
            $t->timestampTz('held_at')->nullable();
            $t->timestampTz('fired_at')->nullable();
            $t->integer('kot_print_count')->default(0);
        });
        Schema::table('kitchen_ticket_items', fn (Blueprint $t) => $t->smallInteger('prep_minutes')->nullable());
        Schema::table('menu_items', fn (Blueprint $t) => $t->smallInteger('prep_minutes')->nullable());

        DB::statement('ALTER TABLE kitchen_tickets DROP CONSTRAINT kitchen_tickets_status_check');
        DB::statement("ALTER TABLE kitchen_tickets ADD CONSTRAINT kitchen_tickets_status_check CHECK (status IN ('held','new','in_progress','ready','completed','cancelled'))");
        DB::statement('ALTER TABLE kitchen_tickets ADD CONSTRAINT kitchen_tickets_kot_check CHECK (kot_print_count >= 0)');
        DB::statement('ALTER TABLE kitchen_ticket_events DROP CONSTRAINT kitchen_ticket_events_type_check');
        DB::statement("ALTER TABLE kitchen_ticket_events ADD CONSTRAINT kitchen_ticket_events_type_check CHECK (event_type IN ('sent','bumped','recalled','rush_on','rush_off','cancelled','held','fired'))");
        DB::statement('ALTER TABLE menu_items ADD CONSTRAINT menu_items_prep_check CHECK (prep_minutes IS NULL OR prep_minutes BETWEEN 1 AND 240)');
        DB::statement('ALTER TABLE kitchen_ticket_items ADD CONSTRAINT kitchen_ticket_items_prep_check CHECK (prep_minutes IS NULL OR prep_minutes BETWEEN 1 AND 240)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE kitchen_ticket_events DROP CONSTRAINT kitchen_ticket_events_type_check');
        DB::statement("ALTER TABLE kitchen_ticket_events ADD CONSTRAINT kitchen_ticket_events_type_check CHECK (event_type IN ('sent','bumped','recalled','rush_on','rush_off','cancelled'))");
        DB::statement('ALTER TABLE kitchen_tickets DROP CONSTRAINT kitchen_tickets_status_check');
        DB::statement("ALTER TABLE kitchen_tickets ADD CONSTRAINT kitchen_tickets_status_check CHECK (status IN ('new','in_progress','ready','completed','cancelled'))");
        Schema::table('menu_items', fn (Blueprint $t) => $t->dropColumn('prep_minutes'));
        Schema::table('kitchen_ticket_items', fn (Blueprint $t) => $t->dropColumn('prep_minutes'));
        Schema::table('kitchen_tickets', fn (Blueprint $t) => $t->dropColumn(['held_at', 'fired_at', 'kot_print_count']));
    }
};
