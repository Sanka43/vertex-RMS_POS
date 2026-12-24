<?php

namespace App\Modules\Inventory;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Pos\Idempotency;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * M11c suppliers and purchasing API (spec §6.11, docs/m11-spec.md decision 8, §c). Suppliers are business-wide (scope via branch_id);
 * documents are per branch. Branch scope checked like M7 (Access::authorizeBranch).
 */
class PurchasingController
{
    private const QTY = ['numeric', 'decimal:0,3', 'gt:0', 'max:99999999999'];

    private const COST = ['numeric', 'decimal:0,4', 'min:0', 'max:9999999999'];

    private const MONEY = ['numeric', 'decimal:0,2', 'min:0', 'max:999999999999'];

    public const METHODS = ['cash', 'bank_transfer', 'cheque', 'card'];

    public function __construct(private Access $access, private PurchasingService $purchasing, private Idempotency $idempotency) {}

    private function branch(Request $request, string $code, ?string $id = null): Branch
    {
        $id ??= $request->validate(['branch_id' => ['required', 'uuid']])['branch_id'];
        $branch = Branch::query()->findOrFail($id);
        $this->access->authorizeBranch($request->user(), $code, $branch);

        return $branch;
    }

    private static function db()
    {
        return InventoryService::db();
    }

    // ---- Suppliers ----

    public function suppliers(Request $request): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.view');
        $f = $request->validate(['q' => ['nullable', 'string', 'max:80'], 'status' => ['nullable', Rule::in(['active', 'inactive'])]]);

        return ApiResponse::ok(Supplier::query()->where('business_id', $b->business_id)
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('name', 'ilike', '%'.addcslashes($v, '%_\\').'%')
                ->orWhere('supplier_code', 'ilike', '%'.addcslashes($v, '%_\\').'%')))
            ->orderBy('name')->get()->map(fn ($s) => self::presentSupplier($s))->all());
    }

    private function supplierRules(bool $create): array
    {
        $r = $create ? 'required' : 'sometimes';

        return ['supplier_code' => [$r, 'string', 'min:1', 'max:30'], 'name' => [$r, 'string', 'min:2', 'max:120'],
            'contact_person' => ['nullable', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'], 'tax_number' => ['nullable', 'string', 'max:40'],
            'payment_terms_days' => ['sometimes', 'integer', 'between:0,365'], 'notes' => ['nullable', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])]];
    }

    private function uniqueCode(string $businessId, string $code, ?string $except = null): void
    {
        if (Supplier::query()->where('business_id', $businessId)->whereRaw('lower(supplier_code) = lower(?)', [trim($code)])->when($except, fn ($q) => $q->whereKeyNot($except))->exists()) {
            throw new RuleViolation('supplier_code_taken', 'Another supplier has this code.', 409);
        }
    }

    public function storeSupplier(Request $request): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.manage');
        $data = $request->validate($this->supplierRules(true));
        $this->uniqueCode($b->business_id, $data['supplier_code']);
        $s = self::db()->transaction(function () use ($b, $data) {
            $s = Supplier::create(['business_id' => $b->business_id, 'supplier_code' => trim($data['supplier_code']), 'name' => trim($data['name'])] + $data);
            Audit::created($s, $b->id);

            return $s;
        });

        return ApiResponse::ok(self::presentSupplier($s->fresh()), 'Supplier created', 201);
    }

    public function showSupplier(Request $request, string $supplier): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.view');
        $s = Supplier::query()->where('business_id', $b->business_id)->findOrFail($supplier);
        $owed = self::db()->table('supplier_invoices')->where('supplier_id', $s->id)->where('branch_id', $b->id)->whereIn('status', ['unpaid', 'partially_paid'])
            ->selectRaw('COALESCE(SUM(total - amount_paid), 0) as owed')->value('owed');

        return ApiResponse::ok(self::presentSupplier($s) + ['balance_due' => (string) BigDecimal::of((string) $owed)->toScale(2, RoundingMode::HalfUp)]);
    }

    public function updateSupplier(Request $request, string $supplier): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.manage');
        $s = Supplier::query()->where('business_id', $b->business_id)->findOrFail($supplier);
        $data = $request->validate($this->supplierRules(false));
        if (isset($data['supplier_code'])) {
            $this->uniqueCode($b->business_id, $data['supplier_code'], $s->id);
        }
        self::db()->transaction(fn () => Audit::saveWithTrail($s->fill($data), $b->id));

        return ApiResponse::ok(self::presentSupplier($s->fresh()), 'Supplier updated');
    }

    public static function presentSupplier(Supplier $s): array
    {
        return $s->only(['id', 'supplier_code', 'name', 'contact_person', 'phone', 'email', 'address', 'tax_number', 'payment_terms_days', 'notes', 'status']);
    }

    // ---- Purchase orders ----

    private function lineRules(): array
    {
        return ['items' => ['required', 'array', 'min:1', 'max:200'], 'items.*.inventory_item_id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity' => ['required', ...self::QTY], 'items.*.unit_id' => ['nullable', 'uuid'],
            'items.*.unit_cost' => ['required', ...self::COST], 'items.*.tax_amount' => ['nullable', ...self::MONEY]];
    }

    public function orders(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.view', $branch);
        $f = $request->validate(['status' => ['nullable', Rule::in(['draft', 'submitted', 'approved', 'partially_received', 'received', 'cancelled'])],
            'supplier_id' => ['nullable', 'uuid'], 'per_page' => ['nullable', 'integer', 'between:1,200']]);
        $page = PurchaseOrder::query()->where('branch_id', $b->id)
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['supplier_id'] ?? null, fn ($q, $v) => $q->where('supplier_id', $v))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($f['per_page'] ?? 50);

        return ApiResponse::ok(collect($page->items())->map(fn ($po) => $this->presentOrder($po, false))->all(), 'OK', 200,
            ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function storeOrder(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.manage', $branch);
        $data = $request->validate(['supplier_id' => ['required', 'uuid'], 'location_id' => ['nullable', 'uuid'], 'order_date' => ['nullable', 'date'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:order_date'], 'note' => ['nullable', 'string', 'max:255']] + $this->lineRules());

        return $this->idempotency->run($request, 'purchasing.po:'.$b->id, function () use ($request, $b, $data) {
            $supplier = PurchasingService::supplier($b->business_id, $data['supplier_id'], true);
            $po = $this->purchasing->createOrder($b, InventoryService::location($b, $data['location_id'] ?? null), $supplier, $data, $request->user()->id);

            return ApiResponse::ok($this->presentOrder($po->fresh()), 'Purchase order created', 201);
        });
    }

    public function showOrder(Request $request, string $branch, string $order): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.view', $branch);
        $po = PurchaseOrder::query()->where('branch_id', $b->id)->find($order) ?? throw new RuleViolation('po_not_found', 'Purchase order not found.', 404);

        return ApiResponse::ok($this->presentOrder($po));
    }

    public function updateOrder(Request $request, string $branch, string $order): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.manage', $branch);
        $rules = $this->lineRules();
        $rules['items'][0] = 'sometimes';
        $data = $request->validate(['supplier_id' => ['sometimes', 'uuid'], 'location_id' => ['nullable', 'uuid'], 'order_date' => ['sometimes', 'date'],
            'expected_date' => ['nullable', 'date'], 'note' => ['nullable', 'string', 'max:255']] + $rules);
        $po = self::db()->transaction(fn () => $this->purchasing->updateOrder(PurchasingService::lockOrder($b, $order), $data,
            isset($data['location_id']) ? InventoryService::location($b, $data['location_id']) : null));

        return ApiResponse::ok($this->presentOrder($po->fresh()), 'Purchase order updated');
    }

    public function submitOrder(Request $request, string $branch, string $order): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.manage', $branch);
        $po = self::db()->transaction(fn () => $this->purchasing->submit($b, PurchasingService::lockOrder($b, $order), $request->user()));

        return ApiResponse::ok($this->presentOrder($po->fresh()), $po->status === 'approved' ? 'Purchase order placed' : 'Sent for approval');
    }

    public function approveOrder(Request $request, string $branch, string $order): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.approve', $branch);
        $po = self::db()->transaction(fn () => $this->purchasing->approve($b, PurchasingService::lockOrder($b, $order), $request->user()));

        return ApiResponse::ok($this->presentOrder($po->fresh()), 'Purchase order approved');
    }

    public function rejectOrder(Request $request, string $branch, string $order): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.approve', $branch);
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:255']]);
        $po = self::db()->transaction(fn () => $this->purchasing->reject($b, PurchasingService::lockOrder($b, $order), $data['note']));

        return ApiResponse::ok($this->presentOrder($po->fresh()), 'Purchase order sent back to draft');
    }

    public function cancelOrder(Request $request, string $branch, string $order): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.manage', $branch);
        $po = self::db()->transaction(fn () => $this->purchasing->cancel($b, PurchasingService::lockOrder($b, $order)));

        return ApiResponse::ok($this->presentOrder($po->fresh()), 'Purchase order cancelled');
    }

    private function presentOrder(PurchaseOrder $po, bool $lines = true): array
    {
        $out = $po->only(['id', 'branch_id', 'location_id', 'supplier_id', 'po_number', 'status', 'note', 'subtotal', 'tax_total', 'total',
            'created_by', 'submitted_by', 'approved_by', 'rejection_note']) + [
                'supplier_name' => Supplier::query()->whereKey($po->supplier_id)->value('name'),
                'order_date' => (string) substr((string) $po->order_date, 0, 10), 'expected_date' => $po->expected_date ? substr((string) $po->expected_date, 0, 10) : null,
                'submitted_at' => $po->submitted_at, 'approved_at' => $po->approved_at, 'cancelled_at' => $po->cancelled_at, 'created_at' => $po->created_at,
            ];
        if ($lines) {
            $out['items'] = self::db()->table('purchase_order_items as l')->join('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')
                ->join('units_of_measure as u', 'u.id', '=', 'l.unit_id')->join('units_of_measure as bu', 'bu.id', '=', 'i.base_unit_id')
                ->where('l.purchase_order_id', $po->id)->orderBy('i.name')
                ->get(['l.id', 'l.inventory_item_id', 'i.name', 'i.item_code', 'l.quantity', 'l.unit_id', 'u.abbreviation as unit', 'l.base_quantity',
                    'bu.abbreviation as base_unit', 'l.unit_cost', 'l.tax_amount', 'l.line_total', 'l.received_base_quantity'])
                ->map(fn ($r) => (array) $r + ['remaining_base_quantity' => InventoryService::qty($r->base_quantity)->minus(InventoryService::qty($r->received_base_quantity))->__toString()])
                ->all();
            $out['receipts'] = self::db()->table('goods_receipts')->where('purchase_order_id', $po->id)->orderBy('created_at')
                ->get(['id', 'receipt_number', 'received_date', 'total'])->map(fn ($r) => (array) $r)->all();
        }

        return $out;
    }

    // ---- Goods receipts ----

    public function receive(Request $request, string $branch, string $order): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.receive', $branch);
        $data = $request->validate(['received_date' => ['nullable', 'date'], 'supplier_reference' => ['nullable', 'string', 'max:60'], 'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:200'], 'items.*.purchase_order_item_id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity' => ['required', ...self::QTY], 'items.*.unit_id' => ['nullable', 'uuid'], 'items.*.unit_cost' => ['nullable', ...self::COST],
            'items.*.batch_number' => ['nullable', 'string', 'max:40'], 'items.*.expiry_date' => ['nullable', 'date']]);

        return $this->idempotency->run($request, 'purchasing.grn:'.$b->id, function () use ($request, $b, $order, $data) {
            $grn = $this->purchasing->receive($b, PurchasingService::lockOrder($b, $order), $data, $request->user()->id);

            return ApiResponse::ok($this->presentReceipt($grn), 'Goods received', 201);
        });
    }

    public function receipts(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.view', $branch);
        $f = $request->validate(['supplier_id' => ['nullable', 'uuid'], 'purchase_order_id' => ['nullable', 'uuid'], 'per_page' => ['nullable', 'integer', 'between:1,200']]);
        $page = GoodsReceipt::query()->where('branch_id', $b->id)
            ->when($f['supplier_id'] ?? null, fn ($q, $v) => $q->where('supplier_id', $v))
            ->when($f['purchase_order_id'] ?? null, fn ($q, $v) => $q->where('purchase_order_id', $v))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($f['per_page'] ?? 50);

        return ApiResponse::ok(collect($page->items())->map(fn ($g) => $this->presentReceipt($g, false))->all(), 'OK', 200,
            ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function showReceipt(Request $request, string $branch, string $receipt): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.view', $branch);

        return ApiResponse::ok($this->presentReceipt(GoodsReceipt::query()->where('branch_id', $b->id)->findOrFail($receipt)));
    }

    private function presentReceipt(GoodsReceipt $g, bool $lines = true): array
    {
        $out = $g->only(['id', 'branch_id', 'location_id', 'supplier_id', 'purchase_order_id', 'receipt_number', 'supplier_reference', 'note', 'status', 'total', 'received_by', 'created_at'])
            + ['received_date' => substr((string) $g->received_date, 0, 10), 'po_number' => PurchaseOrder::query()->whereKey($g->purchase_order_id)->value('po_number'),
                'supplier_name' => Supplier::query()->whereKey($g->supplier_id)->value('name')];
        if ($lines) {
            $out['items'] = self::db()->table('goods_receipt_items as l')->join('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')
                ->join('units_of_measure as u', 'u.id', '=', 'l.unit_id')->where('l.goods_receipt_id', $g->id)->orderBy('i.name')
                ->get(['l.id', 'l.purchase_order_item_id', 'l.inventory_item_id', 'i.name', 'l.quantity', 'l.unit_id', 'u.abbreviation as unit', 'l.base_quantity',
                    'l.unit_cost', 'l.base_unit_cost', 'l.line_total', 'l.batch_number', 'l.expiry_date'])->map(fn ($r) => (array) $r)->all();
        }

        return $out;
    }

    // ---- Supplier invoices ----

    public function invoices(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.view', $branch);
        $f = $request->validate(['status' => ['nullable', Rule::in(['unpaid', 'partially_paid', 'paid', 'cancelled'])], 'supplier_id' => ['nullable', 'uuid'],
            'overdue' => ['nullable', 'boolean'], 'per_page' => ['nullable', 'integer', 'between:1,200']]);
        $page = SupplierInvoice::query()->where('branch_id', $b->id)
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['supplier_id'] ?? null, fn ($q, $v) => $q->where('supplier_id', $v))
            ->when(! empty($f['overdue']), fn ($q) => $q->whereIn('status', ['unpaid', 'partially_paid'])->where('due_date', '<', now()->toDateString()))
            ->orderBy('due_date')->orderByDesc('id')->paginate($f['per_page'] ?? 50);

        return ApiResponse::ok(collect($page->items())->map(fn ($i) => $this->presentInvoice($i, false))->all(), 'OK', 200,
            ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function storeInvoice(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.manage', $branch);
        $data = $request->validate(['supplier_id' => ['required', 'uuid'], 'purchase_order_id' => ['nullable', 'uuid'], 'invoice_number' => ['required', 'string', 'min:1', 'max:60'],
            'invoice_date' => ['nullable', 'date'], 'due_date' => ['nullable', 'date'], 'subtotal' => ['required', ...self::MONEY], 'tax_total' => ['nullable', ...self::MONEY],
            'note' => ['nullable', 'string', 'max:255']]);
        $inv = self::db()->transaction(function () use ($request, $b, $data) {
            $supplier = PurchasingService::supplier($b->business_id, $data['supplier_id']);
            $po = isset($data['purchase_order_id']) ? (PurchaseOrder::query()->where('branch_id', $b->id)->find($data['purchase_order_id'])
                ?? throw new RuleViolation('po_not_found', 'Purchase order not found.', 422)) : null;

            return $this->purchasing->createInvoice($b, $supplier, $po, $data, $request->user()->id);
        });

        return ApiResponse::ok($this->presentInvoice($inv->fresh()), 'Invoice recorded', 201);
    }

    private function lockInvoice(Branch $b, string $id): SupplierInvoice
    {
        return SupplierInvoice::query()->where('branch_id', $b->id)->lockForUpdate()->find($id)
            ?? throw new RuleViolation('invoice_not_found', 'Supplier invoice not found.', 404);
    }

    public function showInvoice(Request $request, string $branch, string $invoice): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.view', $branch);
        $inv = SupplierInvoice::query()->where('branch_id', $b->id)->find($invoice) ?? throw new RuleViolation('invoice_not_found', 'Supplier invoice not found.', 404);

        return ApiResponse::ok($this->presentInvoice($inv));
    }

    public function payInvoice(Request $request, string $branch, string $invoice): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.pay', $branch);
        $data = $request->validate(['amount' => ['required', ...self::MONEY, 'gt:0'], 'payment_method' => ['required', Rule::in(self::METHODS)],
            'paid_at' => ['nullable', 'date'], 'reference' => ['nullable', 'string', 'max:60']]);

        return $this->idempotency->run($request, 'purchasing.pay:'.$b->id, function () use ($request, $b, $invoice, $data) {
            $inv = $this->purchasing->pay($b, $this->lockInvoice($b, $invoice), $data, $request->user()->id);

            return ApiResponse::ok($this->presentInvoice($inv->fresh()), 'Payment recorded', 201);
        });
    }

    public function cancelInvoice(Request $request, string $branch, string $invoice): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.manage', $branch);
        $inv = self::db()->transaction(fn () => $this->purchasing->cancelInvoice($b, $this->lockInvoice($b, $invoice)));

        return ApiResponse::ok($this->presentInvoice($inv->fresh()), 'Invoice cancelled');
    }

    /** Reconciliation (spec §6.11): balance = total − paid; with a PO, compare to the received value (GRNs − returns on them). */
    private function presentInvoice(SupplierInvoice $i, bool $detail = true): array
    {
        $balance = (string) self::d($i->total)->minus(self::d($i->amount_paid))->toScale(2);
        $out = $i->only(['id', 'branch_id', 'supplier_id', 'purchase_order_id', 'invoice_number', 'subtotal', 'tax_total', 'total', 'amount_paid', 'status', 'note', 'created_by', 'created_at'])
            + ['invoice_date' => substr((string) $i->invoice_date, 0, 10), 'due_date' => substr((string) $i->due_date, 0, 10), 'balance' => $balance,
                'is_overdue' => in_array($i->status, ['unpaid', 'partially_paid'], true) && substr((string) $i->due_date, 0, 10) < now()->toDateString(),
                'supplier_name' => Supplier::query()->whereKey($i->supplier_id)->value('name')];
        if ($detail) {
            $out['payments'] = self::db()->table('supplier_payments')->where('supplier_invoice_id', $i->id)->orderBy('created_at')
                ->get(['id', 'amount', 'payment_method', 'paid_at', 'reference', 'created_by', 'created_at'])->map(fn ($r) => (array) $r)->all();
            if ($i->purchase_order_id) {
                $grns = self::db()->table('goods_receipts')->where('purchase_order_id', $i->purchase_order_id);
                $received = (string) (clone $grns)->sum('total');
                $returned = (string) self::db()->table('supplier_returns')->whereIn('goods_receipt_id', (clone $grns)->pluck('id'))->sum('total');
                $net = self::d($received)->minus(self::d($returned))->toScale(2);
                $out['reconciliation'] = ['received_value' => (string) self::d($received)->toScale(2), 'returned_value' => (string) self::d($returned)->toScale(2),
                    'net_received_value' => (string) $net, 'difference' => (string) self::d($i->subtotal)->minus($net)->toScale(2)];
            }
        }

        return $out;
    }

    // ---- Supplier returns ----

    public function returns(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.view', $branch);
        $f = $request->validate(['supplier_id' => ['nullable', 'uuid'], 'per_page' => ['nullable', 'integer', 'between:1,200']]);
        $page = SupplierReturn::query()->where('branch_id', $b->id)->when($f['supplier_id'] ?? null, fn ($q, $v) => $q->where('supplier_id', $v))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($f['per_page'] ?? 50);

        return ApiResponse::ok(collect($page->items())->map(fn ($r) => $this->presentReturn($r))->all(), 'OK', 200,
            ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function storeReturn(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.receive', $branch);
        $data = $request->validate(['supplier_id' => ['required', 'uuid'], 'goods_receipt_id' => ['nullable', 'uuid'], 'location_id' => ['nullable', 'uuid'],
            'reason' => ['required', 'string', 'min:3', 'max:255'], 'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.inventory_item_id' => ['required', 'uuid', 'distinct'], 'items.*.quantity' => ['required', ...self::QTY], 'items.*.unit_id' => ['nullable', 'uuid']]);

        return $this->idempotency->run($request, 'purchasing.return:'.$b->id, function () use ($request, $b, $data) {
            $supplier = PurchasingService::supplier($b->business_id, $data['supplier_id']);
            $grn = isset($data['goods_receipt_id']) ? (GoodsReceipt::query()->where('branch_id', $b->id)->find($data['goods_receipt_id'])
                ?? throw new RuleViolation('grn_not_found', 'Goods receipt not found for this supplier and branch.', 422)) : null;
            $loc = $grn && ! isset($data['location_id']) ? $grn->location_id : InventoryService::location($b, $data['location_id'] ?? null);
            $ret = $this->purchasing->returnGoods($b, $loc, $supplier, $grn, $data['reason'], $data['items'], $request->user()->id);

            return ApiResponse::ok($this->presentReturn($ret), 'Goods returned', 201);
        });
    }

    private function presentReturn(SupplierReturn $r): array
    {
        return $r->only(['id', 'branch_id', 'location_id', 'supplier_id', 'goods_receipt_id', 'return_number', 'reason', 'status', 'total', 'created_by', 'created_at'])
            + ['supplier_name' => Supplier::query()->whereKey($r->supplier_id)->value('name'),
                'items' => self::db()->table('supplier_return_items as l')->join('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')
                    ->join('units_of_measure as u', 'u.id', '=', 'l.unit_id')->where('l.supplier_return_id', $r->id)->orderBy('i.name')
                    ->get(['l.inventory_item_id', 'i.name', 'l.quantity', 'u.abbreviation as unit', 'l.base_quantity', 'l.base_unit_cost', 'l.line_total'])
                    ->map(fn ($x) => (array) $x)->all()];
    }

    // ---- Cost history and supplier comparison ----

    public function costHistory(Request $request, string $item): JsonResponse
    {
        $b = $this->branch($request, 'purchasing.view');
        $model = InventoryItem::query()->where('business_id', $b->business_id)->findOrFail($item);
        $rows = self::db()->table('purchase_cost_history as h')->join('suppliers as s', 's.id', '=', 'h.supplier_id')
            ->join('goods_receipts as g', 'g.id', '=', 'h.goods_receipt_id')
            ->where('h.inventory_item_id', $model->id)->where('h.branch_id', $b->id)->orderByDesc('h.effective_at')->orderByDesc('h.id')->limit(200)
            ->get(['h.supplier_id', 's.name as supplier_name', 'g.receipt_number', 'h.base_unit_cost', 'h.base_quantity', 'h.effective_at']);
        $suppliers = $rows->groupBy('supplier_id')->map(fn ($g) => [
            'supplier_id' => $g[0]->supplier_id, 'supplier_name' => $g[0]->supplier_name, 'last_unit_cost' => $g[0]->base_unit_cost, 'last_at' => $g[0]->effective_at,
            'min_unit_cost' => (string) BigDecimal::min(...$g->map(fn ($r) => self::d($r->base_unit_cost))->all()),
            'avg_unit_cost' => self::weightedAvg($g), 'receipts' => $g->count(),
        ])->sortBy(fn ($s) => (string) self::d($s['last_unit_cost'])->toScale(4)->multipliedBy(10000)->toBigInteger(), SORT_NUMERIC)->values()->all();

        return ApiResponse::ok(['inventory_item_id' => $model->id, 'standard_cost' => $model->standard_cost, 'history' => $rows->map(fn ($r) => (array) $r)->all(),
            'suppliers' => $suppliers]);
    }

    /** Quantity-weighted average base unit cost, 4 dp, decimal string maths. */
    private static function weightedAvg($rows): string
    {
        $qty = BigDecimal::zero();
        $value = BigDecimal::zero();
        foreach ($rows as $r) {
            $qty = $qty->plus(self::d($r->base_quantity));
            $value = $value->plus(self::d($r->base_quantity)->multipliedBy(self::d($r->base_unit_cost)));
        }

        return $qty->isZero() ? '0.0000' : (string) $value->dividedBy($qty, 4, RoundingMode::HalfUp);
    }

    private static function d(mixed $v): BigDecimal
    {
        return BigDecimal::of((string) ($v ?? '0'));
    }
}
