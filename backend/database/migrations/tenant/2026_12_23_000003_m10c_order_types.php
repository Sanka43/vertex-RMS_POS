<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** M10c c1 (docs/m10c-spec.md §c1): pickup and delivery orders, waiter assignment, untaxed delivery fee on the bill. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->timestampTz('pickup_at')->nullable();
            $t->string('delivery_address', 500)->nullable();
            $t->decimal('delivery_fee', 12, 2)->default(0);
            $t->foreignUuid('assigned_user_id')->nullable()->constrained('users');
            $t->index(['branch_id', 'assigned_user_id', 'status']);
        });
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_type_check');
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_type_check CHECK (order_type IN ('dine_in','takeaway','pickup','delivery'))");
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_delivery_check CHECK (delivery_fee >= 0 AND (order_type = 'delivery' OR (delivery_fee = 0 AND delivery_address IS NULL)) AND (order_type = 'pickup' OR pickup_at IS NULL))");
        Schema::table('dining_tables', fn (Blueprint $t) => $t->foreignUuid('assigned_user_id')->nullable()->constrained('users'));
        Schema::table('bills', fn (Blueprint $t) => $t->decimal('delivery_fee', 12, 2)->default(0));
        DB::statement('ALTER TABLE bills ADD CONSTRAINT bills_delivery_fee_check CHECK (delivery_fee >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE bills DROP CONSTRAINT IF EXISTS bills_delivery_fee_check');
        Schema::table('bills', fn (Blueprint $t) => $t->dropColumn('delivery_fee'));
        Schema::table('dining_tables', fn (Blueprint $t) => $t->dropConstrainedForeignId('assigned_user_id'));
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_delivery_check');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_type_check');
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_type_check CHECK (order_type IN ('dine_in','takeaway'))");
        Schema::table('orders', function (Blueprint $t) {
            $t->dropIndex(['branch_id', 'assigned_user_id', 'status']);
            $t->dropConstrainedForeignId('assigned_user_id');
            $t->dropColumn(['pickup_at', 'delivery_address', 'delivery_fee']);
        });
    }
};
