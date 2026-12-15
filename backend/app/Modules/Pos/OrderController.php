<?php

namespace App\Modules\Pos;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Kitchen\KitchenService;
use App\Modules\Tables\DiningTable;
use App\Modules\Tables\Floor;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Orders and their lines (docs/m4-spec.md §5.1). */
class OrderController
{
    public function __construct(private PosService $pos, private Presenter $present, private Idempotency $idempotency, private KitchenService $kitchen) {}

    public static function lineRules(string $prefix = 'lines'): array
    {
        return [
            "{$prefix}.*.item_variant_id" => ['required', 'uuid'],
            "{$prefix}.*.quantity" => ['required', 'integer', 'between:1,999'],
            "{$prefix}.*.modifier_option_ids" => ['sometimes', 'array', 'max:20'],
            // Not `distinct`: with a nested wildcard it compares across all lines. PosService::addLines checks per line.
            "{$prefix}.*.modifier_option_ids.*" => ['uuid'],
            "{$prefix}.*.note" => ['nullable', 'string', 'max:255'],
        ];
    }

    public function index(Request $request, Branch $branch): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.view', $branch);
        $f = $request->validate([
            'status' => ['nullable', 'string', 'max:100'], 'order_type' => ['nullable', Rule::in(['dine_in', 'takeaway'])],
            'business_date' => ['nullable', 'date_format:Y-m-d'], 'table_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:60'], 'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $statuses = array_values(array_filter(explode(',', $f['status'] ?? '')));
        if (array_diff($statuses, Order::STATUSES)) {
            throw ValidationException::withMessages(['status' => 'The selected status is invalid.']);
        }

        $page = Order::query()->where('branch_id', $branch->id)->with('table')
            ->where('business_date', $f['business_date'] ?? $this->pos->businessDate($branch))
            ->when($statuses, fn ($q) => $q->whereIn('status', $statuses))
            ->when($f['order_type'] ?? null, fn ($q, $t) => $q->where('order_type', $t))
            ->when($f['table_id'] ?? null, fn ($q, $t) => $q->where('table_id', $t))
            ->when(isset($f['search']) ? addcslashes($f['search'], '\\%_') : null, fn ($q, $s) => $q->where(fn ($w) => $w->where('order_number', 'ilike', "%{$s}%")
                ->orWhere('customer_name', 'ilike', "%{$s}%")->orWhere('customer_phone', 'ilike', "%{$s}%")))
            ->orderByDesc('opened_at')->orderByDesc('id')->paginate(50);

        return ApiResponse::ok(collect($page->items())->map(fn (Order $o) => $this->present->orderRow($o))->all(), meta: [
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
        ]);
    }

    public function show(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.view', $branch);

        return ApiResponse::ok($this->present->order(Order::query()->where('branch_id', $branch->id)->findOrFail($order)));
    }

    public function store(Request $request, Branch $branch): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.manage', $branch);
        $data = $request->validate([
            'order_type' => ['required', Rule::in(['dine_in', 'takeaway'])],
            'table_id' => ['required_if:order_type,dine_in', 'prohibited_if:order_type,takeaway', 'nullable', 'uuid'],
            'guest_count' => ['nullable', 'integer', 'between:1,99'],
            'note' => ['nullable', 'string', 'max:255'],
            'customer_name' => ['nullable', 'string', 'max:60'],
            'customer_phone' => ['nullable', 'string', 'max:20'],
            'lines' => ['sometimes', 'array', 'max:100'],
            ...self::lineRules(),
        ]);

        return $this->idempotency->run($request, 'orders.store:'.$branch->id, function () use ($branch, $data) {
            $date = $this->pos->businessDate($branch);
            $table = $data['order_type'] === 'dine_in' ? $this->pos->claimTable($branch, $data['table_id']) : null;

            $order = Order::create([
                'business_id' => $branch->business_id, 'branch_id' => $branch->id,
                'order_number' => PosService::formatNumber($date, $this->pos->nextNumber($branch, $date, 'last_order_number')),
                'business_date' => $date, 'order_type' => $data['order_type'], 'table_id' => $table?->id,
                'guest_count' => $data['guest_count'] ?? null, 'note' => $data['note'] ?? null,
                'customer_name' => $data['customer_name'] ?? null, 'customer_phone' => $data['customer_phone'] ?? null,
                'status' => 'open', 'currency_code' => $branch->currency ?: config('rms.default_currency'),
                'version' => 1, 'opened_by' => auth()->id(), 'opened_at' => now(),
            ]);
            $this->pos->history($order, null, 'open');
            Audit::created($order, $branch->id);

            if ($data['lines'] ?? []) {
                $this->pos->addLines($branch, $order, $data['lines']);
                $this->pos->refreshTotals($branch, $order);
                $order->save();
            }

            return ApiResponse::ok($this->present->order($order->refresh()), 'Order created', 201);
        });
    }

    public function update(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.manage', $branch);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'table_id' => ['sometimes', 'uuid'],
            'guest_count' => ['sometimes', 'nullable', 'integer', 'between:1,99'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'customer_name' => ['sometimes', 'nullable', 'string', 'max:60'],
            'customer_phone' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);

        $model = PosService::db()->transaction(function () use ($branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $this->pos->requireStatus($model, ['open'], 'order_not_open', 'Only open orders can be changed.');

            if (array_key_exists('table_id', $data) && $data['table_id'] !== $model->table_id) {
                if ($model->order_type !== 'dine_in') {
                    throw ValidationException::withMessages(['table_id' => 'A takeaway order has no table.']);
                }
                $this->pos->claimTable($branch, $data['table_id']);
                $this->pos->releaseTable($model->table_id);
                $model->table_id = $data['table_id'];
            }
            $model->fill(array_intersect_key($data, array_flip(['guest_count', 'note', 'customer_name', 'customer_phone'])));
            $this->pos->saveOrder($model);

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Order updated');
    }

    public function addLines(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.manage', $branch);
        $data = $request->validate(['version' => ['required', 'integer'], 'lines' => ['required', 'array', 'min:1', 'max:100'], ...self::lineRules()]);

        $model = PosService::db()->transaction(function () use ($branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $this->pos->requireStatus($model, ['open'], 'order_not_open', 'Lines can only be added to an open order.');
            if ($model->lines()->count() + count($data['lines']) > 500) {
                throw ValidationException::withMessages(['lines' => 'An order can have at most 500 lines.']);
            }
            $this->pos->addLines($branch, $model, $data['lines']);
            $this->pos->refreshTotals($branch, $model);
            $this->pos->saveOrder($model);

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Lines added', 201);
    }

    public function voidLine(Request $request, Branch $branch, string $order, string $line): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.manage', $branch);
        $data = $request->validate(['version' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:3', 'max:255']]);
        $user = $request->user();

        $model = PosService::db()->transaction(function () use ($branch, $order, $line, $data, $user) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $row = $model->lines()->lockForUpdate()->findOrFail($line);
            $this->pos->requireStatus($model, ['open'], 'order_not_open', 'Lines can only be voided on an open order.');
            if ($row->voided_at !== null) {
                throw new RuleViolation('line_already_voided', 'This line is already voided.');
            }
            // §3: someone else's line, older than the grace period, needs orders.cancel.
            $grace = (int) config('rms.pos.line_void_grace_minutes', 5);
            if ($row->added_by !== $user->id && $row->created_at->lt(now()->subMinutes($grace))) {
                $this->pos->authorize($user, 'orders.cancel', $branch);
            }

            $before = $this->pos->calculate($branch, $model)['totals'];
            $row->fill(['voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => $data['reason']]);
            Audit::record('line_voided', $row, null, ['void_reason' => $data['reason']], $branch->id);
            $row->save();
            $this->kitchen->cancelLines($branch, collect([$row->id]), $user); // M5 D8
            $this->pos->guardOrderDiscount($user, $branch, $before, $this->pos->refreshTotals($branch, $model)['totals']);
            $this->pos->saveOrder($model);

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Line voided');
    }

    private function discountRules(): array
    {
        return [
            'version' => ['required', 'integer'],
            'type' => ['present', 'nullable', Rule::in(['percent', 'fixed'])],
            'value' => ['required_with:type', 'nullable', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'reason' => ['required_with:type', 'nullable', 'string', 'min:3', 'max:255'],
        ];
    }

    /** Amount of a discount on $base, or a 422 when it is over 100% / over the base. */
    private function discountAmount(?string $type, $value, BigDecimal $base): BigDecimal
    {
        if ($type === null) {
            return BigDecimal::zero()->toScale(2);
        }
        $value = Money::of($value);
        if (($type === 'percent' && $value->isGreaterThan(100)) || ($type === 'fixed' && $value->isGreaterThan($base))) {
            throw new RuleViolation('discount_exceeds_limit', $type === 'percent' ? 'A percent discount cannot be over 100.' : 'The discount is more than the subtotal.');
        }

        return $type === 'percent' ? Money::mulDiv($base, $value, BigDecimal::of(100)) : Money::round($value);
    }

    public function discount(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'pos.discount', $branch);
        $data = $request->validate($this->discountRules());

        $model = PosService::db()->transaction(function () use ($request, $branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $this->pos->requireStatus($model, ['open'], 'order_not_open', 'Discounts can only change on an open order.');
            $live = $model->lines()->whereNull('voided_at')->get();
            $base = Money::sum($live->map(fn ($l) => Money::of($l->line_subtotal)->minus(Money::of($l->line_discount_amount))));
            $amount = $this->discountAmount($data['type'], $data['value'] ?? null, $base);
            $this->pos->authorizeDiscount($request->user(), $branch, $amount, $base);
            $before = $this->pos->calculate($branch, $model)['totals'];

            $model->fill(['discount_type' => $data['type'], 'discount_value' => $data['type'] ? Money::str($data['value']) : null,
                'discount_reason' => $data['type'] ? $data['reason'] : null]);
            $this->pos->guardOrderDiscount($request->user(), $branch, $before, $this->pos->refreshTotals($branch, $model)['totals']);
            $this->pos->saveOrder($model, 'discount_changed');

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Discount saved');
    }

    public function lineDiscount(Request $request, Branch $branch, string $order, string $line): JsonResponse
    {
        $this->pos->authorize($request->user(), 'pos.discount', $branch);
        $data = $request->validate($this->discountRules());

        $model = PosService::db()->transaction(function () use ($request, $branch, $order, $line, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $row = $model->lines()->lockForUpdate()->findOrFail($line);
            $this->pos->requireStatus($model, ['open'], 'order_not_open', 'Discounts can only change on an open order.');
            if ($row->voided_at !== null) {
                throw new RuleViolation('line_already_voided', 'This line is voided.');
            }
            $base = Money::of($row->line_subtotal);
            $amount = $this->discountAmount($data['type'], $data['value'] ?? null, $base);
            $this->pos->authorizeDiscount($request->user(), $branch, $amount, $base);
            $before = $this->pos->calculate($branch, $model)['totals'];

            $row->fill(['line_discount_type' => $data['type'], 'line_discount_value' => $data['type'] ? Money::str($data['value']) : null,
                'discount_reason' => $data['type'] ? $data['reason'] : null, 'line_discount_amount' => (string) $amount]);
            $old = array_intersect_key($row->getRawOriginal(), $row->getDirty());
            $new = $row->getDirty();
            $row->save();
            Audit::record('line_discount_changed', $row, $old, $new, $branch->id);
            $this->pos->guardOrderDiscount($request->user(), $branch, $before, $this->pos->refreshTotals($branch, $model)['totals']);
            $this->pos->saveOrder($model);

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Discount saved');
    }

    public function cancel(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.cancel', $branch);
        $data = $request->validate(['version' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:3', 'max:255']]);

        $model = PosService::db()->transaction(function () use ($request, $branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $bill = $model->liveBill();
            $hasPayments = $bill && $bill->payments()->where('status', 'completed')->exists();
            if (! in_array($model->status, ['open', 'billed'], true) || $hasPayments) {
                throw new RuleViolation('order_not_cancellable', 'This order can no longer be cancelled.');
            }
            if ($bill) {
                BillController::voidBill($bill, $request->user()->id, $data['reason']);
            }
            $this->pos->transition($model, 'cancelled', $data['reason']);
            $this->kitchen->cancelLines($branch, $model->lines()->pluck('id'), $request->user()); // M5 D8
            $model->fill(['cancelled_at' => now(), 'cancelled_by' => $request->user()->id, 'cancel_reason' => $data['reason']]);
            $this->pos->releaseTable($model->table_id);
            $this->pos->saveOrder($model, 'cancelled');

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Order cancelled');
    }

    /** §5.6: floors, tables and the live order on each. */
    public function tables(Request $request, Branch $branch): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.view', $branch);
        $live = Order::query()->where('branch_id', $branch->id)->whereIn('status', ['open', 'billed'])->whereNotNull('table_id')
            ->get(['id', 'table_id', 'order_number', 'grand_total', 'opened_at', 'status'])->keyBy('table_id');
        $tables = DiningTable::query()->where('branch_id', $branch->id)->whereNull('archived_at')
            ->orderBy('sort_order')->orderBy('code')->get()->groupBy('floor_id');

        $floors = Floor::query()->where('branch_id', $branch->id)->whereNull('archived_at')->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (Floor $f) => ['id' => $f->id, 'name' => $f->name, 'tables' => $tables->get($f->id, collect())->map(function (DiningTable $t) use ($live) {
                $o = $live->get($t->id);

                return ['id' => $t->id, 'code' => $t->code, 'seats' => $t->seats, 'status' => $t->status,
                    'open_order' => $o ? ['id' => $o->id, 'order_number' => $o->order_number, 'status' => $o->status,
                        'grand_total' => $o->grand_total, 'opened_at' => $o->opened_at?->toIso8601String()] : null];
            })->values()->all()]);

        return ApiResponse::ok($floors->all());
    }
}
