<?php

namespace App\Modules\Pos;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Customers\LoyaltyService;
use App\Modules\Inventory\InventoryService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Refunds (docs/m4-spec.md §5.4). */
class RefundController
{
    public function __construct(private PosService $pos, private Presenter $present, private Idempotency $idempotency, private InventoryService $inventory, private ShiftService $shifts) {}

    public function index(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.view', $branch);
        $model = Order::query()->where('branch_id', $branch->id)->findOrFail($order);

        return ApiResponse::ok($model->refunds()->with('lines')->orderBy('refunded_at')->get()->map(fn (Refund $r) => $this->present->refund($r))->all());
    }

    public function store(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'pos.refund', $branch);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'method' => ['required', Rule::in(['cash', 'card'])],
            'reference' => ['required_if:method,card', 'nullable', 'string', 'between:1,40'],
            'lines' => ['required_without:amount', 'prohibits:amount', 'array', 'min:1', 'max:500'],
            'lines.*.bill_line_id' => ['required', 'uuid', 'distinct'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'lines.*.restock' => ['sometimes', 'boolean'],
            'amount' => ['required_without:lines', 'numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2'],
        ]);

        return $this->idempotency->run($request, 'refunds.store:'.$order, function () use ($request, $branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, null);
            if (! in_array($model->status, ['paid', 'partially_refunded'], true)) {
                throw new RuleViolation('order_not_refundable', 'Only paid orders can be refunded.');
            }
            $bill = Bill::query()->where('order_id', $model->id)->where('status', 'paid')->lockForUpdate()->firstOrFail();

            $lineRows = [];
            $restock = [];
            if (isset($data['lines'])) {
                $billLines = $bill->lines()->get()->keyBy('id');
                $done = RefundLine::query()->where('bill_id', $bill->id)->selectRaw('bill_line_id, sum(quantity) as q')
                    ->groupBy('bill_line_id')->pluck('q', 'bill_line_id');
                foreach ($data['lines'] as $i => $in) {
                    $bl = $billLines->get($in['bill_line_id']);
                    if (! $bl) {
                        throw ValidationException::withMessages(["lines.$i.bill_line_id" => 'This line is not on the bill.']);
                    }
                    $left = BigDecimal::of($bl->quantity)->minus(BigDecimal::of($done->get($bl->id, 0)));
                    if (BigDecimal::of($in['quantity'])->isGreaterThan($left)) {
                        throw new RuleViolation('refund_quantity_exceeded', "Only {$left->strippedOfTrailingZeros()} of \"{$bl->description}\" can still be refunded.");
                    }
                    $amount = Money::of($bl->total_amount)->multipliedBy($in['quantity'])
                        ->dividedBy(BigDecimal::of($bl->quantity), 2, RoundingMode::HalfUp);
                    $lineRows[] = ['bill_line_id' => $bl->id, 'quantity' => $in['quantity'], 'amount' => $amount];
                    if ($in['restock'] ?? false) {
                        $restock[$bl->order_line_id] = ($restock[$bl->order_line_id] ?? 0) + (int) $in['quantity'];
                    }
                }
                $total = Money::sum(array_column($lineRows, 'amount'));
            } else {
                $total = Money::round(Money::of($data['amount']));
            }

            $left = Money::of($model->paid_total)->minus(Money::of($model->refunded_total));
            if ($total->isGreaterThan($left)) {
                throw new RuleViolation('refund_exceeds_paid', "Only {$left} can still be refunded.");
            }
            if ($total->isZero()) {
                throw new RuleViolation('refund_exceeds_paid', 'Nothing to refund.');
            }

            // M10 H1: cash refunds come out of the user's open shift; card refunds join it when there is one.
            $shift = $data['method'] === 'cash' ? $this->shifts->requireOpen($request->user(), $branch) : $this->shifts->openFor($request->user(), $branch);
            $refund = Refund::create([
                'business_id' => $model->business_id, 'branch_id' => $branch->id, 'order_id' => $model->id, 'bill_id' => $bill->id,
                'amount' => (string) $total, 'method' => $data['method'], 'reference' => $data['method'] === 'card' ? $data['reference'] : null,
                'reason' => $data['reason'], 'refunded_by' => $request->user()->id, 'refunded_at' => now(), 'shift_id' => $shift?->id,
            ]);
            foreach ($lineRows as $row) {
                RefundLine::create(['refund_id' => $refund->id, 'bill_id' => $bill->id] + array_map('strval', $row));
            }
            Audit::created($refund, $branch->id);
            // M7: "Return to stock" lines only; a refund by amount never restocks.
            $this->inventory->restockRefund($refund, $restock, $request->user()->id);

            $model->refunded_total = (string) Money::of($model->refunded_total)->plus($total);
            $to = Money::of($model->refunded_total)->isEqualTo(Money::of($model->paid_total)) ? 'refunded' : 'partially_refunded';
            if ($to !== $model->status) {
                $this->pos->transition($model, $to, $data['reason']);
            }
            $this->pos->saveOrder($model, 'refunded');
            app(LoyaltyService::class)->reverseForRefund($model, $request->user()->id); // M12a decision 2

            return ApiResponse::ok([
                'refund' => $this->present->refund($refund->load('lines')),
                'order_status' => $model->status, 'refunded_total' => $model->refunded_total,
            ], 'Refund recorded', 201);
        });
    }
}
