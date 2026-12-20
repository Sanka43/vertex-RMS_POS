<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M8: optional customer on an order (docs/m8-spec.md decision 2). The composite FK makes the database refuse
 * a customer of another business. customer_name/customer_phone stay as the receipt snapshot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->uuid('customer_id')->nullable();
            $t->foreign(['customer_id', 'business_id'], 'orders_customer_foreign')->references(['id', 'business_id'])->on('customers');
            $t->index(['customer_id', 'business_date'], 'orders_customer_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->dropForeign('orders_customer_foreign');
            $t->dropIndex('orders_customer_index');
            $t->dropColumn('customer_id');
        });
    }
};
