<?php

namespace App\Modules\Pos;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Payments, split tender (docs/m4-spec.md §5.3). */
class PaymentController
{
    public function __construct(private PosService $pos, private Presenter $present, private Idempotency $idempotency) {}

    public function store(Request $request, Branch $branch, string $bill): JsonResponse
    {
        $this->pos->authorize($request->user(), 'payments.take', $branch);
        $data = $request->validate([
            'version' => ['required', 'integer'],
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
            if ($billModel->status !== 'issued') {
                throw new RuleViolation('bill_not_payable', 'This bill is already paid or void.');
            }

            $balance = Money::of($billModel->balance_due);
            $total = Money::sum(array_map(fn ($p) => Money::of($p['amount']), $data['payments']));
            if ($total->isGreaterThan($balance)) {
                throw new RuleViolation('payment_exceeds_balance', "Payments total {$total} but only {$balance} is due.");
            }

            $created = [];
            foreach ($data['payments'] as $p) {
                $amount = Money::round(Money::of($p['amount']));
                $cash = $p['method'] === 'cash';
                $tendered = $cash ? Money::round(Money::of($p['tendered'] ?? $amount)) : null;
                if ($cash && $tendered->isLessThan($amount)) {
                    throw new RuleViolation('tendered_too_low', 'Cash tendered is less than the amount.');
                }
                $payment = Payment::create([
                    'business_id' => $billModel->business_id, 'branch_id' => $branch->id, 'order_id' => $order->id, 'bill_id' => $billModel->id,
                    'method' => $p['method'], 'amount' => (string) $amount,
                    'tendered' => $tendered ? (string) $tendered : null, 'change_due' => $tendered ? (string) $tendered->minus($amount) : null,
                    'reference' => $cash ? null : $p['reference'], 'status' => 'completed',
                    'received_by' => $request->user()->id, 'received_at' => now(),
                ]);
                Audit::created($payment, $branch->id);
                $created[] = $payment;
            }

            $this->applyTotals($billModel, $order, $total, $request->user()->id);

            return ApiResponse::ok([
                'bill' => $this->present->bill($billModel->refresh()),
                'payments' => array_map(fn (Payment $p) => $this->present->payment($p->refresh()), $created),
                'order_status' => $order->status,
            ], 'Payment taken', 201);
        });
    }

    /** Move paid totals by $delta (negative on void); settle the bill and order when nothing is due. */
    private function applyTotals(Bill $bill, Order $order, BigDecimal $delta, string $userId): void
    {
        $oldBill = ['paid_total' => $bill->paid_total, 'balance_due' => $bill->balance_due, 'status' => $bill->status];
        $paid = Money::of($bill->paid_total)->plus($delta);
        $bill->paid_total = (string) $paid;
        $bill->balance_due = (string) Money::of($bill->grand_total)->minus($paid);
        if (Money::of($bill->balance_due)->isZero()) {
            $bill->status = 'paid';
        }
        $bill->save();
        Audit::record('payment_applied', $bill, $oldBill, ['paid_total' => $bill->paid_total, 'balance_due' => $bill->balance_due, 'status' => $bill->status], $bill->branch_id);

        $order->paid_total = (string) Money::of($order->paid_total)->plus($delta);
        if ($bill->status === 'paid') {
            $this->pos->transition($order, 'paid');
            $order->fill(['closed_at' => now(), 'closed_by' => $userId]);
            $this->pos->releaseTable($order->table_id);
        }
        $this->pos->saveOrder($order, $bill->status === 'paid' ? 'paid' : 'payment_taken');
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
            $this->applyTotals($bill, $order, Money::of($model->amount)->negated(), $request->user()->id);

            return [$model, $bill];
        });

        return ApiResponse::ok(['payment' => $this->present->payment($result[0]->refresh()), 'bill' => $this->present->bill($result[1]->refresh())], 'Payment voided');
    }
}
