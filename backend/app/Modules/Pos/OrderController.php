<?php

namespace App\Modules\Pos;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Customers\CustomerService;
use App\Modules\Customers\LoyaltyService;
use App\Modules\Kitchen\KitchenService;
use App\Modules\Tables\DiningTable;
use App\Modules\Tables\Floor;
use App\Modules\Users\User;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Orders and their lines (docs/m4-spec.md §5.1). */
class OrderController
{
    public function __construct(private PosService $pos, private Presenter $present, private Idempotency $idempotency, private KitchenService $kitchen, private OrderActions $actions, private CustomerService $customers) {}

    public static function lineRules(string $prefix = 'lines'): array
    {
        return [
            "{$prefix}.*.item_variant_id" => ['required', 'uuid'],
            "{$prefix}.*.quantity" => ['required', 'integer', 'between:1,999'],
            "{$prefix}.*.modifier_option_ids" => ['sometimes', 'array', 'max:20'],
            // Not `distinct`: with a nested wildcard it compares across all lines. PosService::addLines checks per line.
            "{$prefix}.*.modifier_option_ids.*" => ['uuid'],
            "{$prefix}.*.components" => ['sometimes', 'array', 'max:30'], // M10d d4.3
            "{$prefix}.*.components.*.group_id" => ['required', 'uuid'],
            "{$prefix}.*.components.*.item_variant_id" => ['required', 'uuid'],
            "{$prefix}.*.note" => ['nullable', 'string', 'max:255'],
            "{$prefix}.*.seat_no" => ['nullable', 'integer', 'between:1,99'], // M10c §c2
        ];
    }

    /** M10c §c1.2 pickup/delivery fields; $type is the field (store) or a fixed order type (update). */
    public static function fulfilmentRules(string $typeField, ?string $fixedType = null): array
    {
        $only = fn (string $t) => $fixedType === null ? "prohibited_unless:{$typeField},{$t}" : ($fixedType === $t ? 'sometimes' : 'prohibited');

        return [
            'pickup_at' => [$only('pickup'), 'nullable', 'date'],
            'delivery_address' => [$fixedType === null ? "required_if:{$typeField},delivery" : $only('delivery'), $only('delivery'), 'nullable', 'string', 'max:500'],
            'delivery_fee' => [$only('delivery'), 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000'],
        ];
    }

    public function index(Request $request, Branch $branch): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.view', $branch);
        $f = $request->validate([
            'status' => ['nullable', 'string', 'max:100'], 'order_type' => ['nullable', Rule::in(Order::TYPES)],
            'assigned_user_id' => ['nullable', 'uuid'], 'mine' => ['nullable', 'boolean'],
            'business_date' => ['nullable', 'date_format:Y-m-d'], 'table_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:60'], 'held' => ['nullable', 'boolean'], 'kitchen_status' => ['nullable', Rule::in(['ready'])], 'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $statuses = array_values(array_filter(explode(',', $f['status'] ?? '')));
        if (array_diff($statuses, Order::STATUSES)) {
            throw ValidationException::withMessages(['status' => 'The selected status is invalid.']);
        }

        $page = Order::query()->where('branch_id', $branch->id)->with('table')
            // M10d d2.6: the ready list spans business dates (a ticket can be ready past midnight) unless a date is given.
            ->when(isset($f['business_date']) || ($f['kitchen_status'] ?? null) !== 'ready',
                fn ($q) => $q->where('business_date', $f['business_date'] ?? $this->pos->businessDate($branch)))
            ->when($statuses, fn ($q) => $q->whereIn('status', $statuses))
            ->when($f['order_type'] ?? null, fn ($q, $t) => $q->where('order_type', $t))
            ->when(isset($f['held']), fn ($q) => filter_var($f['held'], FILTER_VALIDATE_BOOLEAN) ? $q->whereNotNull('held_at') : $q->whereNull('held_at'))
            ->when($f['table_id'] ?? null, fn ($q, $t) => $q->where('table_id', $t))
            // M10d d2.6: orders with a ticket ready but not yet served (served tickets are `completed`).
            ->when(($f['kitchen_status'] ?? null) === 'ready', fn ($q) => $q->whereNotIn('status', ['cancelled', 'refunded'])
                ->whereExists(fn ($e) => $e->selectRaw('1')->from('kitchen_tickets')->whereColumn('kitchen_tickets.order_id', 'orders.id')->where('kitchen_tickets.status', 'ready')))
            // M10c §c1.6: mine=1 wins over assigned_user_id.
            ->when(filter_var($f['mine'] ?? false, FILTER_VALIDATE_BOOLEAN) ? $request->user()->id : ($f['assigned_user_id'] ?? null),
                fn ($q, $u) => $q->where('assigned_user_id', $u))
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
            'order_type' => ['required', Rule::in(Order::TYPES)],
            // M10c §c1.1-2: only dine-in has a table; pickup and delivery need a contact; delivery needs an address.
            'table_id' => ['required_if:order_type,dine_in', 'prohibited_unless:order_type,dine_in', 'nullable', 'uuid'],
            'guest_count' => ['nullable', 'integer', 'between:1,99'],
            'note' => ['nullable', 'string', 'max:255'],
            'customer_name' => ['required_if:order_type,pickup,delivery', 'nullable', 'string', 'max:60'],
            'customer_phone' => ['required_if:order_type,pickup,delivery', 'nullable', 'string', 'max:20'],
            ...self::fulfilmentRules('order_type'),
            'customer_id' => ['nullable', 'uuid'],
            'lines' => ['sometimes', 'array', 'max:100'],
            ...self::lineRules(),
        ]);

        return $this->idempotency->run($request, 'orders.store:'.$branch->id, function () use ($request, $branch, $data) {
            $order = $this->actions->open($branch, $data);
            if ($data['customer_id'] ?? null) { // M8 POS link: the snapshot comes from the customer.
                $this->customers->attach($request->user(), $branch, $order, $data['customer_id']);
                $order->save();
            }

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
            'customer_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $type = Order::query()->where('branch_id', $branch->id)->whereKey($order)->value('order_type');
        $data += $request->validate(self::fulfilmentRules('order_type', $type ?? 'dine_in'));

        $model = PosService::db()->transaction(function () use ($request, $branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            // M8: a customer may also be attached to a billed order; every other change needs an open order.
            $onlyCustomer = array_keys($data) === ['version', 'customer_id'];
            $this->pos->requireStatus($model, $onlyCustomer ? ['open', 'billed'] : ['open'], 'order_not_open', 'Only open orders can be changed.');
            if (array_key_exists('customer_id', $data)) {
                $this->customers->attach($request->user(), $branch, $model, $data['customer_id']);
            }

            if (array_key_exists('table_id', $data) && $data['table_id'] !== $model->table_id) {
                if ($model->order_type !== 'dine_in') {
                    throw ValidationException::withMessages(['table_id' => 'Only a dine-in order has a table.']);
                }
                $this->pos->claimTable($branch, $data['table_id']);
                $this->pos->releaseTable($model->table_id);
                $model->table_id = $data['table_id'];
            }
            $model->fill(array_intersect_key($data, array_flip(['guest_count', 'note', 'customer_name', 'customer_phone', 'pickup_at', 'delivery_address'])));
            if (in_array($model->order_type, ['pickup', 'delivery'], true) && (! $model->customer_name || ! $model->customer_phone)) {
                throw ValidationException::withMessages(['customer_phone' => 'A pickup or delivery order needs a customer name and phone.']);
            }
            if ($model->order_type === 'delivery' && ! $model->delivery_address) {
                throw ValidationException::withMessages(['delivery_address' => 'A delivery order needs an address.']);
            }
            if (array_key_exists('delivery_fee', $data)) {
                $model->delivery_fee = (string) Money::round(Money::of($data['delivery_fee'] ?? '0'));
                $this->pos->refreshTotals($branch, $model);
            }
            $this->pos->saveOrder($model);

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Order updated');
    }

    /**
     * GET /branches/{branch}/waiters (M10c §c1.4): who an order can be assigned to here. Active users holding orders.manage
     * on this branch (tenant-, business- or branch-wide grant); id and name only.
     */
    public function waiters(Request $request, Branch $branch): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.view', $branch);
        $holders = PosService::db()->table('user_roles as ur')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.permission_code', 'orders.manage')
            ->where(fn ($q) => $q->whereNull('ur.business_id')->orWhere(fn ($w) => $w->where('ur.business_id', $branch->business_id)
                ->where(fn ($x) => $x->whereNull('ur.branch_id')->orWhere('ur.branch_id', $branch->id))))
            ->select('ur.user_id');
        $users = User::query()->whereIn('id', $holders)->where('status', 'active')
            ->orderBy('name')->orderBy('id')->get(['id', 'name']);

        return ApiResponse::ok($users->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->all());
    }

    /** PATCH /orders/{order}/assign (M10c §c1.4): set or clear the waiter. pos.order.assign; assignee in the same branch. */
    public function assign(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'pos.order.assign', $branch);
        $data = $request->validate(['version' => ['required', 'integer'], 'assigned_user_id' => ['present', 'nullable', 'uuid']]);

        $model = PosService::db()->transaction(function () use ($branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $this->actions->assign($branch, $model, $data['assigned_user_id']);

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Order assigned');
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
            $this->actions->voidLine($branch, $model, $row, $user, $data['reason']);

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
            $base = Money::sum($live->map(fn ($l) => Money::of($l->line_subtotal)->minus(Money::of($l->line_discount_amount))->minus(Money::of($l->promotion_discount))));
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
            $base = Money::of($row->line_subtotal)->minus(Money::of($row->promotion_discount)); // §c3: after the promotion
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
            app(LoyaltyService::class)->release($model, $request->user()->id); // M12a: held points go back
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
                    'pos_x' => $t->pos_x, 'pos_y' => $t->pos_y, 'width' => $t->width, 'height' => $t->height,
                    'shape' => $t->shape, 'rotation' => $t->rotation,
                    'open_order' => $o ? ['id' => $o->id, 'order_number' => $o->order_number, 'status' => $o->status,
                        'grand_total' => $o->grand_total, 'opened_at' => $o->opened_at?->toIso8601String()] : null];
            })->values()->all()]);

        return ApiResponse::ok($floors->all());
    }
}
