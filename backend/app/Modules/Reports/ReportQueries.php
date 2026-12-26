<?php

namespace App\Modules\Reports;

use Illuminate\Support\Facades\DB;

/**
 * Live report SQL (docs/m8-spec.md decisions 4–6). Read-only; one place for the money definitions.
 * Sales use orders.business_date of paid orders with a non-void bill; payments and refunds use their own
 * timestamps converted to each branch's timezone.
 */
final class ReportQueries
{
    public const PAID = "o.status IN ('paid','partially_refunded','refunded')";

    /** Placeholders for an IN list. */
    public static function in(array $values): string
    {
        return '('.implode(',', array_fill(0, max(1, count($values)), '?')).')';
    }

    /** Local date of a timestamp column in the branch timezone (needs `branches br`). */
    public static function local(string $column): string
    {
        return "({$column} AT TIME ZONE br.timezone)::date";
    }

    /** Local-date range on a timestamp column, with a ±1 day UTC bound so the (branch_id, ts) indexes still apply. */
    public static function localRange(string $column): string
    {
        return "{$column} >= (?::date - 1) AND {$column} < (?::date + 2) AND ".self::local($column).' BETWEEN ? AND ?';
    }

    public static function rangeArgs(string $from, string $to): array
    {
        return [$from, $to, $from, $to];
    }

    public static function select(string $sql, array $args): array
    {
        return DB::connection('tenant')->select($sql, $args);
    }

    /** Headline sales per (period, branch) by business_date. $period is a SQL expression on o.business_date. */
    public static function sales(array $branches, string $from, string $to, string $period = 'o.business_date'): array
    {
        return self::select("
            SELECT {$period} AS period, o.branch_id, count(DISTINCT o.id) AS orders,
                   sum(b.subtotal) AS gross, sum(b.discount_total) AS discounts, sum(b.promotion_total) AS promotions,
                   sum(b.subtotal - b.discount_total - b.tax_inclusive_total) AS net_sales,
                   sum(b.service_charge_total) AS service_charge, sum(b.tax_total) AS tax_exclusive,
                   sum(b.tax_inclusive_total) AS tax_inclusive, sum(b.grand_total) AS total_billed
            FROM orders o JOIN bills b ON b.order_id = o.id AND b.status <> 'void'
            WHERE o.branch_id IN ".self::in($branches).' AND o.business_date BETWEEN ? AND ? AND '.self::PAID.'
            GROUP BY 1, 2', [...$branches, $from, $to]);
    }

    /** Refunds per (period, branch) by local refund date. $period is a SQL expression on the local date `d`. */
    public static function refunds(array $branches, string $from, string $to, string $period = 'd'): array
    {
        return self::select("
            SELECT {$period} AS period, branch_id, count(*) AS refund_count, sum(amount) AS refunds FROM (
                SELECT r.branch_id, r.amount, ".self::local('r.refunded_at').' AS d
                FROM refunds r JOIN branches br ON br.id = r.branch_id
                WHERE r.branch_id IN '.self::in($branches).' AND '.self::localRange('r.refunded_at').'
            ) x GROUP BY 1, 2', [...$branches, ...self::rangeArgs($from, $to)]);
    }

    /** Completed payments per (period, branch, method) by local received date. */
    public static function payments(array $branches, string $from, string $to, string $period = 'd'): array
    {
        return self::select("
            SELECT {$period} AS period, branch_id, method, count(*) AS payment_count, sum(amount) AS amount FROM (
                SELECT p.branch_id, p.method, p.amount, ".self::local('p.received_at').' AS d
                FROM payments p JOIN branches br ON br.id = p.branch_id
                WHERE p.status = \'completed\' AND p.branch_id IN '.self::in($branches).' AND '.self::localRange('p.received_at').'
            ) x GROUP BY 1, 2, 3', [...$branches, ...self::rangeArgs($from, $to)]);
    }

    /** Per menu item/variant: sold qty, allocated gross/discount/net from bill_lines, voided qty. */
    public static function items(array $branches, string $from, string $to, string $groupBy = 'item'): array
    {
        [$cols, $group] = $groupBy === 'category'
            ? ['mc.id AS category_id, mc.name AS category_name', 'mc.id, mc.name']
            : ['ol.menu_item_id, ol.item_variant_id, ol.item_name, ol.variant_name, mc.name AS category_name',
                'ol.menu_item_id, ol.item_variant_id, ol.item_name, ol.variant_name, mc.name'];

        return self::select("
            SELECT {$cols},
                   coalesce(sum(ol.quantity) FILTER (WHERE ol.voided_at IS NULL), 0) AS quantity,
                   coalesce(sum(ol.quantity) FILTER (WHERE ol.voided_at IS NOT NULL), 0) AS void_quantity,
                   coalesce(sum(bl.net_amount + bl.discount_amount), 0) AS gross,
                   coalesce(sum(bl.discount_amount), 0) AS discounts, coalesce(sum(bl.net_amount), 0) AS net,
                   coalesce(sum(bl.total_amount), 0) AS total
            FROM orders o
            JOIN order_lines ol ON ol.order_id = o.id AND ol.deleted_at IS NULL AND ol.approved_at IS NOT NULL
            JOIN menu_items mi ON mi.id = ol.menu_item_id
            JOIN menu_categories mc ON mc.id = mi.category_id
            LEFT JOIN (bill_lines bl JOIN bills b ON b.id = bl.bill_id AND b.status <> 'void') ON bl.order_line_id = ol.id
            WHERE o.branch_id IN ".self::in($branches).' AND o.business_date BETWEEN ? AND ? AND '.self::PAID."
            GROUP BY {$group}", [...$branches, $from, $to]);
    }

    /** Order-level channel (docs/m14-spec.md decision 1): source of the order's first line; orders has no source column. */
    public const CHANNEL = "coalesce((SELECT ol1.source FROM order_lines ol1 WHERE ol1.order_id = o.id ORDER BY ol1.created_at, ol1.id LIMIT 1), 'pos')";

    public const CHANNELS = ['pos', 'qr', 'online', 'kiosk'];

    /**
     * One row per paid order (same rule as sales()): id, branch_id, d (business date), weekday (1 = Monday), hour (local close hour),
     * channel, gross, discounts, net, tax, total_billed. Returns [subquery aliased ot, args].
     */
    public static function orders(array $branches, string $from, string $to, ?string $channel = null): array
    {
        $sql = '(SELECT * FROM (SELECT o.id, o.branch_id, o.business_date AS d, extract(isodow FROM o.business_date)::int AS weekday,
                   extract(hour FROM (coalesce(o.closed_at, o.opened_at) AT TIME ZONE br.timezone))::int AS hour, '.self::CHANNEL." AS channel,
                   sum(b.subtotal) AS gross, sum(b.discount_total) AS discounts, sum(b.subtotal - b.discount_total - b.tax_inclusive_total) AS net,
                   sum(b.tax_total + b.tax_inclusive_total) AS tax, sum(b.grand_total) AS total_billed
            FROM orders o JOIN branches br ON br.id = o.branch_id JOIN bills b ON b.order_id = o.id AND b.status <> 'void'
            WHERE o.branch_id IN ".self::in($branches).' AND o.business_date BETWEEN ? AND ? AND '.self::PAID.'
            GROUP BY o.id, br.timezone) x'.($channel ? ' WHERE x.channel = ?' : '').') ot';

        return [$sql, [...$branches, $from, $to, ...($channel ? [$channel] : [])]];
    }
}
