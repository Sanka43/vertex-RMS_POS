<?php

namespace App\Modules\Pos;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Payments, split tender (docs/m4-spec.md §5.3). */
class PaymentController
{
    public function __construct(private PosService $pos, private Presenter $present, private Idempotency $idempotency, private OrderActions $actions) {}

    public function store(Request $request, Branch $branch, string $bill): JsonResponse
    {
        $this->pos->authorize($request->user(), 'payments.take', $branch);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'split_id' => ['nullable', 'uuid'], // M10c §c2: required when the bill is split
            'payments' => ['required', 'array', 'min:1', 'max:10'],
            'payments.*.method' => ['required', Rule::in(['cash', 'card'])],
            'payments.*.amount' => ['required', 'numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2'],
            'payments.*.reference' => ['required_if:payments.*.method,card', 'nullable', 'string', 'between:1,40'],
            'payments.*.tendered' => ['prohibited_unless:payments.*.method,cash', 'nullable', 'numeric', 'max:9999999999.99', 'decimal:0,2'],
        ]);

        return $this->idempotency->run($request, 'payments.store:'.$bill, function () use ($request, $branch, $bill, $data) {
            // Lock order before bill, the same order cancel/reopen use, so concurrent writes cannot deadlock.
            $order = $this->pos->lockOrder($branch, BillController::findBill($branch, $bill)->order_id, $data['version']);
            $billModel = BillController::findBill($branch, $bill, true);
            $created = $this->actions->takePayments($branch, $order, $billModel, $data['payments'], $request->user(), [], $data['split_id'] ?? null);

            return ApiResponse::ok([
                'bill' => $this->present->bill($billModel->refresh()),
                'payments' => array_map(fn (Payment $p) => $this->present->payment($p->refresh()), $created),
                'order_status' => $order->status,
            ], 'Payment taken', 201);
        });
    }

    public function void(Request $request, Branch $branch, string $payment): JsonResponse
    {
        $this->pos->authorize($request->user(), 'pos.payment.void', $branch);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        $result = PosService::db()->transaction(function () use ($request, $branch, $payment, $data) {
            // Lock order → bill → payment, the same order as every other order write (no deadlocks).
            $orderId = Payment::query()->where('branch_id', $branch->id)->findOrFail($payment)->order_id;
            $order = $this->pos->lockOrder($branch, $orderId, null);
            $model = Payment::query()->where('branch_id', $branch->id)->lockForUpdate()->findOrFail($payment);
            $bill = BillController::findBill($branch, $model->bill_id, true);
            if ($model->status === 'void') {
                throw new RuleViolation('payment_already_void', 'This payment is already void.');
            }
            if ($bill->status !== 'issued') {
                throw new RuleViolation('bill_already_paid', 'Payments on a paid or void bill cannot be voided.');
            }
            $model->fill(['status' => 'void', 'voided_by' => $request->user()->id, 'voided_at' => now(), 'void_reason' => $data['reason']])->save();
            Audit::record('voided', $model, ['status' => 'completed'], ['status' => 'void', 'void_reason' => $data['reason']], $branch->id);
            $this->actions->applyTotals($bill, $order, Money::of($model->amount)->negated(), $request->user()->id, $model->bill_split_id);

            return [$model, $bill];
        });

        return ApiResponse::ok(['payment' => $this->present->payment($result[0]->refresh()), 'bill' => $this->present->bill($result[1]->refresh())], 'Payment voided');
    }
}
