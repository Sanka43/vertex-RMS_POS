<?php

namespace App\Modules\Customers;

use Illuminate\Support\Facades\DB;

/** Hands out C-000001 style codes per business; call inside the create transaction (row lock until commit). */
final class CustomerSequence
{
    public static function next(string $businessId): string
    {
        $db = DB::connection('tenant');
        $db->statement('INSERT INTO business_customer_sequences (business_id) VALUES (?) ON CONFLICT (business_id) DO NOTHING', [$businessId]);
        $n = $db->selectOne('UPDATE business_customer_sequences SET last_number = last_number + 1 WHERE business_id = ? RETURNING last_number', [$businessId])->last_number;

        return sprintf('C-%06d', $n);
    }
}
