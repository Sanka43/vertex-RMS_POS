-- M9 load test: data integrity checks for the tenant database (docs/m9-spec.md §4).
-- Run against the `load` tenant DB after seeding and after every scenario:
--   psql -h 127.0.0.1 -U rms_admin -d <load tenant db> -f load/check.sql
-- Every row of the result must show bad = 0. "summary" rows are informational.

WITH paid AS (SELECT * FROM orders WHERE status IN ('paid','partially_refunded','refunded'))
SELECT check_name, bad FROM (
  -- Money: payments − refunds = net collected on the orders.
  SELECT 'net collected: payments - refunds = sum(order paid - refunded)' AS check_name,
         CASE WHEN (SELECT COALESCE(sum(amount),0) FROM payments WHERE status='completed')
                 - (SELECT COALESCE(sum(amount),0) FROM refunds)
                 = (SELECT COALESCE(sum(paid_total - refunded_total),0) FROM orders) THEN 0 ELSE 1 END AS bad
  UNION ALL SELECT 'order paid_total = completed payments of the order',
         count(*) FROM orders o WHERE o.paid_total <> (SELECT COALESCE(sum(amount),0) FROM payments p WHERE p.order_id=o.id AND p.status='completed')
  UNION ALL SELECT 'order refunded_total = refunds of the order',
         count(*) FROM orders o WHERE o.refunded_total <> (SELECT COALESCE(sum(amount),0) FROM refunds r WHERE r.order_id=o.id)
  UNION ALL SELECT 'refund never above paid (per bill)',
         count(*) FROM bills b WHERE (SELECT COALESCE(sum(amount),0) FROM refunds r WHERE r.bill_id=b.id) > b.paid_total
  UNION ALL SELECT 'paid order has exactly one live bill with its grand total',
         count(*) FROM paid o WHERE (SELECT count(*) FROM bills b WHERE b.order_id=o.id AND b.status<>'void' AND b.grand_total=o.grand_total) <> 1
  UNION ALL SELECT 'paid bill fully paid (paid_total = grand_total, balance 0)',
         count(*) FROM bills WHERE status='paid' AND (paid_total<>grand_total OR balance_due<>0)
  UNION ALL SELECT 'bill lines add up to the bill grand total',
         count(*) FROM bills b WHERE b.status<>'void' AND b.grand_total <> (SELECT COALESCE(sum(total_amount),0) FROM bill_lines l WHERE l.bill_id=b.id)
  UNION ALL SELECT 'bill exclusive taxes add up to bill tax + service charge',
         count(*) FROM bills b WHERE b.status<>'void' AND b.tax_total + b.service_charge_total
              <> (SELECT COALESCE(sum(tax_amount),0) FROM bill_taxes t WHERE t.bill_id=b.id AND NOT t.is_inclusive)
  UNION ALL SELECT 'refund lines add up to the refund',
         count(*) FROM refunds r WHERE r.amount <> (SELECT COALESCE(sum(amount),0) FROM refund_lines l WHERE l.refund_id=r.id)
  UNION ALL SELECT 'status matches refunded amount',
         count(*) FROM paid WHERE (status='paid' AND refunded_total<>0) OR (status='refunded' AND refunded_total<>paid_total)
              OR (status='partially_refunded' AND NOT (refunded_total>0 AND refunded_total<paid_total))
  -- Numbers: no lost or duplicate order / bill numbers.
  UNION ALL SELECT 'duplicate order numbers per branch',
         count(*) FROM (SELECT 1 FROM orders GROUP BY branch_id, order_number HAVING count(*)>1) x
  UNION ALL SELECT 'duplicate bill numbers per branch',
         count(*) FROM (SELECT 1 FROM bills GROUP BY branch_id, bill_number HAVING count(*)>1) x
  UNION ALL SELECT 'order sequence behind the orders it numbered',
         count(*) FROM (SELECT branch_id, business_date, count(*) n FROM orders GROUP BY 1,2) o
              LEFT JOIN branch_order_sequences s USING (branch_id, business_date) WHERE COALESCE(s.last_order_number,0) < o.n
  UNION ALL SELECT 'bill sequence behind the bills it numbered',
         count(*) FROM (SELECT b.branch_id, o.business_date, count(*) n FROM bills b JOIN orders o ON o.id=b.order_id GROUP BY 1,2) b
              LEFT JOIN branch_order_sequences s USING (branch_id, business_date) WHERE COALESCE(s.last_bill_number,0) < b.n
  -- Stock.
  UNION ALL SELECT 'stock balance = sum of movements',
         count(*) FROM stock_balances b WHERE b.quantity_on_hand <> (SELECT COALESCE(sum(quantity),0) FROM stock_movements m
              WHERE m.inventory_item_id=b.inventory_item_id AND m.branch_id=b.branch_id)
  UNION ALL SELECT 'more than one sale movement per order and item',
         count(*) FROM (SELECT 1 FROM stock_movements WHERE movement_type='sale' GROUP BY reference_id, inventory_item_id HAVING count(*)>1) x
  UNION ALL SELECT 'paid order with linked items but no sale movement',
         count(*) FROM paid o WHERE EXISTS (SELECT 1 FROM bill_lines bl JOIN bills b ON b.id=bl.bill_id AND b.order_id=o.id AND b.status<>'void'
              JOIN order_lines ol ON ol.id=bl.order_line_id JOIN menu_item_stock_links k ON k.menu_item_id=ol.menu_item_id)
              AND NOT EXISTS (SELECT 1 FROM stock_movements m WHERE m.reference_type='order' AND m.reference_id=o.id AND m.movement_type='sale')
  UNION ALL SELECT 'sale quantity = billed quantity x link (per order and item)',
         count(*) FROM (
           SELECT o.id, k.inventory_item_id, sum(bl.quantity * k.quantity_per_sale) q
           FROM paid o JOIN bills b ON b.order_id=o.id AND b.status<>'void' JOIN bill_lines bl ON bl.bill_id=b.id
           JOIN order_lines ol ON ol.id=bl.order_line_id JOIN menu_item_stock_links k ON k.menu_item_id=ol.menu_item_id
           GROUP BY 1,2) e
         LEFT JOIN stock_movements m ON m.reference_type='order' AND m.reference_id=e.id AND m.inventory_item_id=e.inventory_item_id AND m.movement_type='sale'
         WHERE COALESCE(-m.quantity,0) <> e.q
  UNION ALL SELECT 'inventory deduct failures in audit',
         count(*) FROM audit_logs WHERE action = 'inventory.deduct_failed'
) c
UNION ALL SELECT 'summary: orders', count(*) FROM orders
UNION ALL SELECT 'summary: paid/refunded orders', count(*) FROM paid
UNION ALL SELECT 'summary: payments', count(*) FROM payments
UNION ALL SELECT 'summary: refunds', count(*) FROM refunds
UNION ALL SELECT 'summary: stock movements', count(*) FROM stock_movements;
