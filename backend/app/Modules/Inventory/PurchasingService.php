<?php

namespace App\Modules\Inventory;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Users\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Suppliers and purchasing (spec §6.11, docs/m11-spec.md decisions 5 + 8, §c). Callers run these inside one tenant transaction.
 * A PO never moves stock. A GRN writes one `purchase` movement per item into the PO's store and one cost history row; a supplier
 * return writes `purchase_return` movements. A GRN re-averages the store's cost (slice d); item standard_cost still follows the last GRN base unit cost
 * (fallback for stores with no average yet).
 */
class PurchasingService
{
    public function __construct(private InventoryService $inventory, private Access $access) {}

    private static function money(BigDecimal $v): BigDecimal
    {
        return $v->toScale(2, RoundingMode::HalfUp);
    }

    private static function cost(mixed $v): BigDecimal
    {
        return BigDecimal::of((string) $v)->toScale(4, RoundingMode::HalfUp);
    }

    public static function supplier(string $businessId, string $id, bool $active = false): Supplier
    {
        $s = Supplier::query()->where('business_id', $businessId)->find($id) ?? throw new RuleViolation('supplier_not_found', 'Supplier not found.', 422);
        if ($active && $s->status !== 'active') {
            throw new RuleViolation('supplier_inactive', "Supplier \"{$s->name}\" is inactive.", 409);
        }

        return $s;
    }

    /**
     * Validated PO / return lines keyed by item id: [item, qty, unit_id, base_qty, unit_cost, tax].
     *
     * @param  list<array{inventory_item_id:string, quantity:mixed, unit_id?:?string, unit_cost?:mixed, tax_amount?:mixed}>  $lines
     */
    private function lines(string $businessId, array $lines): array
    {
        $known = InventoryItem::query()->where('business_id', $businessId)->whereIn('id', array_column($lines, 'inventory_item_id'))->get()->keyBy('id');
        $rows = [];
        foreach ($lines as $in) {
            $item = $known->get($in['inventory_item_id']) ?? throw new RuleViolation('item_not_found', 'A stock item is not in this business.', 422);
            if ($item->status !== 'active') {
                throw new RuleViolation('item_inactive', "\"{$item->name}\" is inactive.");
            }
            $base = InventoryService::toBase($item, $in['unit_id'] ?? null, $in['quantity']);
            if (! $base->isPositive()) {
                throw new RuleViolation('quantity_invalid', "Quantity for \"{$item->name}\" is too small.");
            }
            $rows[$item->id] = [$item, InventoryService::qty($in['quantity']), $in['unit_id'] ?? $item->base_unit_id, $base,
                self::cost($in['unit_cost'] ?? 0), self::money(BigDecimal::of((string) ($in['tax_amount'] ?? 0)))];
        }
        ksort($rows);

        return $rows;
    }

    // ---- Purchase orders ----

    public function createOrder(Branch $branch, string $locationId, Supplier $supplier, array $data, string $userId): PurchaseOrder
    {
        $po = PurchaseOrder::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'location_id' => $locationId, 'supplier_id' => $supplier->id,
            'po_number' => InventoryService::nextNumber($branch->id, 'purchase_order', 'PO'), 'order_date' => $data['order_date'] ?? now()->toDateString(),
            'expected_date' => $data['expected_date'] ?? null, 'note' => $data['note'] ?? null, 'status' => 'draft', 'created_by' => $userId]);
        $this->writeLines($po, $data['items']);
        Audit::record('purchasing.po_created', $po, null, ['po_number' => $po->po_number, 'supplier_id' => $supplier->id, 'total' => $po->total], $branch->id);

        return $po;
    }

    /** Replace the lines and header fields of a draft PO. */
    public function updateOrder(PurchaseOrder $po, array $data, ?string $locationId): PurchaseOrder
    {
        if ($po->status !== 'draft') {
            throw new RuleViolation('po_not_editable', 'Only a draft purchase order can be changed.', 409);
        }
        if (isset($data['supplier_id'])) {
            $po->supplier_id = self::supplier($po->business_id, $data['supplier_id'], true)->id;
        }
        $po->fill(array_intersect_key($data, array_flip(['order_date', 'expected_date', 'note'])) + ($locationId ? ['location_id' => $locationId] : []));
        $po->save();
        if (isset($data['items'])) {
            InventoryService::db()->table('purchase_order_items')->where('purchase_order_id', $po->id)->delete();
            $this->writeLines($po, $data['items']);
        }
        Audit::record('purchasing.po_updated', $po, null, ['po_number' => $po->po_number, 'total' => $po->total], $po->branch_id);

        return $po;
    }

    private function writeLines(PurchaseOrder $po, array $items): void
    {
        $sub = BigDecimal::zero();
        $tax = BigDecimal::zero();
        foreach ($this->lines($po->business_id, $items) as [$item, $qty, $unitId, $base, $cost, $lineTax]) {
            $total = self::money($qty->multipliedBy($cost));
            InventoryService::db()->table('purchase_order_items')->insert(['id' => (string) Str::uuid7(), 'purchase_order_id' => $po->id,
                'inventory_item_id' => $item->id, 'quantity' => (string) $qty, 'unit_id' => $unitId, 'base_quantity' => (string) $base, 'unit_cost' => (string) $cost,
                'tax_amount' => (string) $lineTax, 'line_total' => (string) $total, 'received_base_quantity' => '0', 'created_at' => now(), 'updated_at' => now()]);
            $sub = $sub->plus($total);
            $tax = $tax->plus($lineTax);
        }
        $po->update(['subtotal' => (string) self::money($sub), 'tax_total' => (string) self::money($tax), 'total' => (string) self::money($sub->plus($tax))]);
    }

    public static function lockOrder(Branch $branch, string $id): PurchaseOrder
    {
        return PurchaseOrder::query()->where('branch_id', $branch->id)->lockForUpdate()->find($id)
            ?? throw new RuleViolation('po_not_found', 'Purchase order not found.', 404);
    }

    /**
     * Submit a draft (decision 8): total within the branch threshold, or a user holding purchasing.approve, places it at once
     * (approved). Otherwise it waits as submitted for someone with purchasing.approve.
     */
    public function submit(Branch $branch, PurchaseOrder $po, User $user): PurchaseOrder
    {
        if ($po->status !== 'draft') {
            throw new RuleViolation('po_not_editable', 'Only a draft purchase order can be submitted.', 409);
        }
        if (! InventoryService::db()->table('purchase_order_items')->where('purchase_order_id', $po->id)->exists()) {
            throw new RuleViolation('po_empty', 'Add at least one item first.', 422);
        }
        self::supplier($po->business_id, $po->supplier_id, true);
        $within = ! BigDecimal::of((string) $po->total)->isGreaterThan(BigDecimal::of((string) $branch->po_approval_threshold));
        $approve = $within || $this->access->allows($user, 'purchasing.approve', $branch->business_id, $branch->id);
        $po->update(['status' => $approve ? 'approved' : 'submitted', 'submitted_by' => $user->id, 'submitted_at' => now(), 'rejection_note' => null]
            + ($approve ? ['approved_by' => $user->id, 'approved_at' => now()] : []));
        Audit::record($approve ? 'purchasing.po_approved' : 'purchasing.po_submitted', $po, ['status' => 'draft'],
            ['status' => $po->status, 'total' => $po->total, 'threshold' => (string) $branch->po_approval_threshold], $branch->id);

        return $po;
    }

    public function approve(Branch $branch, PurchaseOrder $po, User $user): PurchaseOrder
    {
        if ($po->status !== 'submitted') {
            throw new RuleViolation('po_not_submitted', 'Only a submitted purchase order can be approved.', 409);
        }
        $po->update(['status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now()]);
        Audit::record('purchasing.po_approved', $po, ['status' => 'submitted'], ['status' => 'approved', 'total' => $po->total], $branch->id);

        return $po;
    }

    public function reject(Branch $branch, PurchaseOrder $po, string $note): PurchaseOrder
    {
        if ($po->status !== 'submitted') {
            throw new RuleViolation('po_not_submitted', 'Only a submitted purchase order can be rejected.', 409);
        }
        $po->update(['status' => 'draft', 'rejection_note' => trim($note), 'submitted_by' => null, 'submitted_at' => null]);
        Audit::record('purchasing.po_rejected', $po, ['status' => 'submitted'], ['status' => 'draft', 'note' => trim($note)], $branch->id);

        return $po;
    }

    public function cancel(Branch $branch, PurchaseOrder $po): PurchaseOrder
    {
        if (! in_array($po->status, ['draft', 'submitted', 'approved'], true)) {
            throw new RuleViolation('po_not_cancellable', 'A purchase order with goods received cannot be cancelled.', 409);
        }
        $old = $po->status;
        $po->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        Audit::record('purchasing.po_cancelled', $po, ['status' => $old], ['status' => 'cancelled'], $branch->id);

        return $po;
    }

    // ---- Goods receipts ----

    /**
     * Receive goods against an approved or partly received PO (spec §6.11: atomic stock in). Refuses more than ordered (over_receipt).
     * unit_cost defaults to the PO line's cost per entered unit; it is converted to a base unit cost for history and standard_cost.
     *
     * @param  list<array{purchase_order_item_id:string, quantity:mixed, unit_id?:?string, unit_cost?:mixed}>  $lines
     */
    public function receive(Branch $branch, PurchaseOrder $po, array $data, string $userId): GoodsReceipt
    {
        if (! in_array($po->status, ['approved', 'partially_received'], true)) {
            throw new RuleViolation('po_not_receivable', 'Goods can only be received on an approved purchase order.', 409);
        }
        $poItems = InventoryService::db()->table('purchase_order_items')->where('purchase_order_id', $po->id)->lockForUpdate()->get()->keyBy('id');
        $items = InventoryItem::query()->whereIn('id', $poItems->pluck('inventory_item_id'))->get()->keyBy('id');
        $rows = [];
        foreach ($data['items'] as $in) {
            $line = $poItems->get($in['purchase_order_item_id']) ?? throw new RuleViolation('po_item_not_found', 'A line is not on this purchase order.', 422);
            $item = $items[$line->inventory_item_id];
            $unitId = $in['unit_id'] ?? $line->unit_id;
            $base = InventoryService::toBase($item, $unitId, $in['quantity']);
            if (! $base->isPositive()) {
                throw new RuleViolation('quantity_invalid', "Quantity for \"{$item->name}\" is too small.");
            }
            $left = InventoryService::qty($line->base_quantity)->minus(InventoryService::qty($line->received_base_quantity));
            if ($base->isGreaterThan($left)) {
                throw new RuleViolation('over_receipt', "\"{$item->name}\": only {$left} {$this->unitAbbr($item->base_unit_id)} left to receive on this order.", 422);
            }
            $qty = InventoryService::qty($in['quantity']);
            if (array_key_exists('unit_cost', $in) && $in['unit_cost'] !== null) {
                $cost = self::cost($in['unit_cost']);
            } else { // PO cost per PO unit → per entered unit
                $poPerBase = BigDecimal::of((string) $line->unit_cost)->multipliedBy(InventoryService::qty($line->quantity))
                    ->dividedBy(InventoryService::qty($line->base_quantity), 10, RoundingMode::HalfUp);
                $cost = self::cost($poPerBase->multipliedBy($base)->dividedBy($qty, 10, RoundingMode::HalfUp));
            }
            $lineTotal = self::money($qty->multipliedBy($cost));
            $baseCost = self::cost($lineTotal->toScale(10)->dividedBy($base, 10, RoundingMode::HalfUp));
            $batch = isset($in['batch_number']) ? trim((string) $in['batch_number']) : null;
            $rows[$item->id] = [$line, $item, $qty, $unitId, $base, $cost, $baseCost, $lineTotal, $batch ?: null, $in['expiry_date'] ?? null];
        }
        ksort($rows);

        $total = array_reduce($rows, fn ($c, $r) => $c->plus($r[7]), BigDecimal::zero());
        $grn = GoodsReceipt::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'location_id' => $po->location_id, 'supplier_id' => $po->supplier_id,
            'purchase_order_id' => $po->id, 'receipt_number' => InventoryService::nextNumber($branch->id, 'goods_receipt', 'GRN'),
            'received_date' => $data['received_date'] ?? now()->toDateString(), 'supplier_reference' => $data['supplier_reference'] ?? null,
            'note' => $data['note'] ?? null, 'status' => 'posted', 'total' => (string) self::money($total), 'received_by' => $userId]);
        $db = InventoryService::db();
        foreach ($rows as [$line, $item, $qty, $unitId, $base, $cost, $baseCost, $lineTotal, $batch, $expiry]) {
            $db->table('goods_receipt_items')->insert(['id' => (string) Str::uuid7(), 'goods_receipt_id' => $grn->id, 'purchase_order_item_id' => $line->id,
                'inventory_item_id' => $item->id, 'quantity' => (string) $qty, 'unit_id' => $unitId, 'base_quantity' => (string) $base,
                'unit_cost' => (string) $cost, 'base_unit_cost' => (string) $baseCost, 'line_total' => (string) $lineTotal, 'batch_number' => $batch, 'expiry_date' => $expiry, 'created_at' => now()]);
            $db->table('purchase_order_items')->where('id', $line->id)
                ->update(['received_base_quantity' => (string) InventoryService::qty($line->received_base_quantity)->plus($base), 'updated_at' => now()]);
            $db->table('purchase_cost_history')->insert(['id' => (string) Str::uuid7(), 'business_id' => $branch->business_id, 'branch_id' => $branch->id,
                'supplier_id' => $po->supplier_id, 'inventory_item_id' => $item->id, 'goods_receipt_id' => $grn->id, 'base_unit_cost' => (string) $baseCost,
                'base_quantity' => (string) $base, 'effective_at' => now()]);
            $this->inventory->move($branch->business_id, $branch->id, $po->location_id, $item->id, $base, 'purchase', 'goods_receipt', $grn->id, $grn->receipt_number, $userId, null, $baseCost);
            if ($item->standard_cost === null || ! BigDecimal::of((string) $item->standard_cost)->isEqualTo($baseCost)) {
                Audit::saveWithTrail($item->fill(['standard_cost' => (string) $baseCost]), $branch->id);
            }
        }
        $open = $db->table('purchase_order_items')->where('purchase_order_id', $po->id)->whereColumn('received_base_quantity', '<', 'base_quantity')->exists();
        $old = $po->status;
        $po->update(['status' => $open ? 'partially_received' : 'received']);
        Audit::record('purchasing.goods_received', $grn, ['po_status' => $old], ['receipt_number' => $grn->receipt_number, 'po_number' => $po->po_number,
            'po_status' => $po->status, 'items' => count($rows), 'total' => $grn->total, 'location_id' => $po->location_id], $branch->id);

        return $grn;
    }

    private function unitAbbr(string $unitId): string
    {
        return (string) InventoryService::db()->table('units_of_measure')->where('id', $unitId)->value('abbreviation');
    }

    // ---- Supplier invoices and payments ----

    public function createInvoice(Branch $branch, Supplier $supplier, ?PurchaseOrder $po, array $data, string $userId): SupplierInvoice
    {
        if ($po && $po->supplier_id !== $supplier->id) {
            throw new RuleViolation('po_supplier_mismatch', 'The purchase order belongs to another supplier.', 422);
        }
        if ($po && $po->status === 'cancelled') {
            throw new RuleViolation('po_cancelled', 'The purchase order is cancelled.', 409);
        }
        $number = trim($data['invoice_number']);
        if (SupplierInvoice::query()->where('supplier_id', $supplier->id)->where('status', '<>', 'cancelled')->whereRaw('lower(invoice_number) = lower(?)', [$number])->exists()) {
            throw new RuleViolation('invoice_number_taken', 'This supplier invoice number is already recorded.', 409);
        }
        $sub = self::money(BigDecimal::of((string) $data['subtotal']));
        $tax = self::money(BigDecimal::of((string) ($data['tax_total'] ?? 0)));
        if (! $sub->plus($tax)->isPositive()) {
            throw new RuleViolation('amount_invalid', 'The invoice total must be above zero.', 422);
        }
        $date = Carbon::parse($data['invoice_date'] ?? now()->toDateString());
        $due = isset($data['due_date']) ? Carbon::parse($data['due_date']) : $date->copy()->addDays($supplier->payment_terms_days);
        if ($due->lt($date)) {
            throw new RuleViolation('due_before_invoice', 'The due date cannot be before the invoice date.', 422);
        }
        $inv = SupplierInvoice::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'supplier_id' => $supplier->id, 'purchase_order_id' => $po?->id,
            'invoice_number' => $number, 'invoice_date' => $date->toDateString(), 'due_date' => $due->toDateString(), 'subtotal' => (string) $sub, 'tax_total' => (string) $tax,
            'total' => (string) $sub->plus($tax), 'amount_paid' => '0', 'status' => 'unpaid', 'note' => $data['note'] ?? null, 'created_by' => $userId]);
        Audit::record('purchasing.invoice_recorded', $inv, null, ['invoice_number' => $number, 'supplier_id' => $supplier->id, 'total' => $inv->total], $branch->id);

        return $inv;
    }

    public function pay(Branch $branch, SupplierInvoice $inv, array $data, string $userId): SupplierInvoice
    {
        if (! in_array($inv->status, ['unpaid', 'partially_paid'], true)) {
            throw new RuleViolation('invoice_not_payable', 'This invoice is already paid or cancelled.', 409);
        }
        $amount = self::money(BigDecimal::of((string) $data['amount']));
        $balance = BigDecimal::of((string) $inv->total)->minus(BigDecimal::of((string) $inv->amount_paid));
        if (! $amount->isPositive() || $amount->isGreaterThan($balance)) {
            throw new RuleViolation('payment_exceeds_balance', "The payment must be above zero and at most the balance of Rs {$balance}.", 422);
        }
        InventoryService::db()->table('supplier_payments')->insert(['id' => (string) Str::uuid7(), 'supplier_invoice_id' => $inv->id,
            'amount' => (string) $amount, 'payment_method' => $data['payment_method'], 'paid_at' => $data['paid_at'] ?? now()->toDateString(),
            'reference' => $data['reference'] ?? null, 'created_by' => $userId, 'created_at' => now()]);
        $paid = BigDecimal::of((string) $inv->amount_paid)->plus($amount);
        $old = $inv->status;
        $inv->update(['amount_paid' => (string) $paid, 'status' => $paid->isEqualTo(BigDecimal::of((string) $inv->total)) ? 'paid' : 'partially_paid']);
        Audit::record('purchasing.invoice_paid', $inv, ['status' => $old], ['amount' => (string) $amount, 'method' => $data['payment_method'],
            'status' => $inv->status, 'amount_paid' => (string) $paid], $branch->id);

        return $inv;
    }

    public function cancelInvoice(Branch $branch, SupplierInvoice $inv): SupplierInvoice
    {
        if ($inv->status !== 'unpaid') {
            throw new RuleViolation('invoice_has_payments', 'Only an invoice with no payments can be cancelled.', 409);
        }
        $inv->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        Audit::record('purchasing.invoice_cancelled', $inv, ['status' => 'unpaid'], ['status' => 'cancelled'], $branch->id);

        return $inv;
    }

    // ---- Supplier returns ----

    /**
     * Return goods to a supplier from a store: one `purchase_return` movement per item (refused when the store is short: insufficient_stock).
     * With a goods_receipt_id, each item must be on that GRN and is capped at received minus earlier returns; its cost is the GRN cost.
     * Without one, the cost is the item's last purchase cost from this supplier, else standard_cost.
     */
    public function returnGoods(Branch $branch, string $locationId, Supplier $supplier, ?GoodsReceipt $grn, string $reason, array $items, string $userId): SupplierReturn
    {
        if ($grn && ($grn->supplier_id !== $supplier->id || $grn->branch_id !== $branch->id)) {
            throw new RuleViolation('grn_not_found', 'Goods receipt not found for this supplier and branch.', 422);
        }
        $db = InventoryService::db();
        if ($grn) { // serialise returns against one GRN so the "left to return" sum below can't be raced (M11 review M1)
            GoodsReceipt::query()->whereKey($grn->id)->lockForUpdate()->first();
        }
        $rows = [];
        foreach ($this->lines($branch->business_id, $items) as $itemId => [$item, $qty, $unitId, $base]) {
            if ($grn) {
                $received = $db->table('goods_receipt_items')->where('goods_receipt_id', $grn->id)->where('inventory_item_id', $itemId)->first()
                    ?? throw new RuleViolation('item_not_on_grn', "\"{$item->name}\" is not on {$grn->receipt_number}.", 422);
                $returned = InventoryService::qty($db->table('supplier_return_items as i')->join('supplier_returns as r', 'r.id', '=', 'i.supplier_return_id')
                    ->where('r.goods_receipt_id', $grn->id)->where('i.inventory_item_id', $itemId)->sum('i.base_quantity') ?? 0);
                $left = InventoryService::qty($received->base_quantity)->minus($returned);
                if ($base->isGreaterThan($left)) {
                    throw new RuleViolation('return_exceeds_received', "\"{$item->name}\": only {$left} can still be returned from {$grn->receipt_number}.", 422);
                }
                $baseCost = self::cost($received->base_unit_cost);
            } else {
                $baseCost = self::cost($db->table('purchase_cost_history')->where('supplier_id', $supplier->id)->where('inventory_item_id', $itemId)
                    ->orderByDesc('effective_at')->orderByDesc('id')->value('base_unit_cost') ?? $item->standard_cost ?? 0);
            }
            InventoryService::requireOnHand($this->inventory->lockBalance($branch->business_id, $branch->id, $locationId, $itemId), $base, $item->name);
            $rows[$itemId] = [$item, $qty, $unitId, $base, $baseCost, self::money($base->multipliedBy($baseCost))];
        }
        $total = array_reduce($rows, fn ($c, $r) => $c->plus($r[5]), BigDecimal::zero());
        $ret = SupplierReturn::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'location_id' => $locationId, 'supplier_id' => $supplier->id,
            'goods_receipt_id' => $grn?->id, 'return_number' => InventoryService::nextNumber($branch->id, 'supplier_return', 'RTN'), 'reason' => trim($reason),
            'status' => 'posted', 'total' => (string) $total, 'created_by' => $userId]);
        foreach ($rows as [$item, $qty, $unitId, $base, $baseCost, $lineTotal]) {
            $db->table('supplier_return_items')->insert(['id' => (string) Str::uuid7(), 'supplier_return_id' => $ret->id, 'inventory_item_id' => $item->id,
                'quantity' => (string) $qty, 'unit_id' => $unitId, 'base_quantity' => (string) $base, 'base_unit_cost' => (string) $baseCost,
                'line_total' => (string) $lineTotal, 'created_at' => now()]);
            $this->inventory->move($branch->business_id, $branch->id, $locationId, $item->id, $base->negated(), 'purchase_return', 'supplier_return', $ret->id, $ret->return_number, $userId, null, $baseCost);
        }
        Audit::record('purchasing.goods_returned', $ret, null, ['return_number' => $ret->return_number, 'supplier_id' => $supplier->id,
            'goods_receipt_id' => $grn?->id, 'items' => count($rows), 'total' => $ret->total, 'location_id' => $locationId], $branch->id);

        return $ret;
    }
}
