<?php

namespace App\Modules\Inventory;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Default units for a business (docs/m7-spec.md decision 6). Idempotent; run while connected to the tenant. */
final class DefaultUnits
{
    public const UNITS = [
        ['Pieces', 'pcs', 'count'], ['Kilogram', 'kg', 'weight'], ['Gram', 'g', 'weight'], ['Litre', 'l', 'volume'],
        ['Millilitre', 'ml', 'volume'], ['Bottle', 'bottle', 'count'], ['Pack', 'pack', 'count'],
    ];

    public static function seed(string $businessId, string $connection = 'tenant'): void
    {
        $now = now();
        foreach (self::UNITS as [$name, $abbreviation, $type]) {
            DB::connection($connection)->statement(
                'INSERT INTO units_of_measure (id, business_id, name, abbreviation, unit_type, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT (business_id, lower(abbreviation)) DO NOTHING',
                [(string) Str::uuid(), $businessId, $name, $abbreviation, $type, $now, $now]);
        }
    }
}
