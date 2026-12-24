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

    /** Global conversions (docs/m11-spec.md decision 4): kg/g, l/ml both ways. Idempotent; skips a missing unit. */
    public const CONVERSIONS = [['kg', 'g', '1000'], ['g', 'kg', '0.001'], ['l', 'ml', '1000'], ['ml', 'l', '0.001']];

    public static function seedConversions(string $businessId, string $connection = 'tenant'): void
    {
        $db = DB::connection($connection);
        $units = $db->table('units_of_measure')->where('business_id', $businessId)->get(['id', 'abbreviation'])
            ->mapWithKeys(fn ($u) => [strtolower($u->abbreviation) => $u->id]);
        $now = now();
        foreach (self::CONVERSIONS as [$from, $to, $factor]) {
            if (isset($units[$from], $units[$to])) {
                $db->statement('INSERT INTO unit_conversions (id, business_id, from_unit_id, to_unit_id, factor, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT (from_unit_id, to_unit_id) DO NOTHING',
                    [(string) Str::uuid(), $businessId, $units[$from], $units[$to], $factor, $now, $now]);
            }
        }
    }
}
