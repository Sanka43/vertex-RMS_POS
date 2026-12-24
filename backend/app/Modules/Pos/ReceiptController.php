<?php

namespace App\Modules\Pos;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Business\Business;
use Brick\Math\RoundingMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Receipt data for printing (docs/m4-spec.md §5.5). */
class ReceiptController
{
    public function __construct(private PosService $pos, private Presenter $present) {}

    public static function mask(?string $ref): ?string
    {
        return $ref === null ? null : '****'.mb_substr($ref, -4);
    }

    public function show(Request $request, Branch $branch, string $bill): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.view', $branch);
        $model = BillController::findBill($branch, $bill);
        $order = Order::query()->with('table')->findOrFail($model->order_id);
        $business = Business::query()->findOrFail($branch->business_id);

        $payments = $model->payments()->where('status', 'completed')->orderBy('received_at')->get()->map(fn (Payment $p) => $p->method === 'card'
            ? ['method' => 'card', 'amount' => $p->amount, 'reference' => self::mask($p->reference)]
            : ['method' => 'cash', 'amount' => $p->amount, 'tendered' => $p->tendered, 'change_due' => $p->change_due]);

        $parts = OrderLineComponent::query()->whereIn('order_line_id', $model->lines()->pluck('order_line_id'))->orderBy('created_at')->orderBy('id')->get()->groupBy('order_line_id');

        return ApiResponse::ok([
            'business' => ['name' => $business->legal_name ?: $business->name, 'registration_no' => $business->registration_number,
                'tax_no' => $business->tax_number],
            'branch' => ['name' => $branch->name, 'address' => $branch->address, 'phone' => $branch->phone],
            'bill' => ['bill_number' => $model->bill_number, 'order_number' => $order->order_number, 'order_type' => $order->order_type,
                'table_code' => $order->table?->code, 'issued_at' => $model->issued_at?->toIso8601String(),
                'cashier' => $this->present->user($model->issued_by)['name'] ?? null, 'status' => $model->status,
                'print_count' => $model->print_count, 'is_copy' => $model->print_count >= 1],
            'lines' => $model->lines()->get()->map(fn (BillLine $l) => ['description' => $l->description,
                // m11-spec decision 1: combo parts print indented under the combo line, without a price.
                'components' => ($parts[$l->order_line_id] ?? collect())->map(fn ($c) => ['name' => $c->name, 'variant_name' => $c->variant_name,
                    'quantity' => Money::of($c->quantity)->multipliedBy(Money::of($l->quantity))->strippedOfTrailingZeros()->__toString()])->values()->all(),
                'quantity' => Money::of($l->quantity)->strippedOfTrailingZeros()->__toString(), 'unit_price' => Money::str($l->unit_price),
                'total' => (string) Money::of($l->unit_price)->multipliedBy(Money::of($l->quantity))->toScale(2, RoundingMode::HalfUp),
                'promotion_name' => $l->promotion_name, 'promotion_discount' => Money::str($l->promotion_discount ?? '0')])->all(),
            'totals' => ['subtotal' => $model->subtotal, 'discount_total' => $model->discount_total, 'promotion_total' => Money::str($model->promotion_total ?? '0'), 'service_charge_total' => $model->service_charge_total,
                'tax_total' => $model->tax_total, 'tax_inclusive_total' => $model->tax_inclusive_total, 'grand_total' => $model->grand_total],
            'taxes' => $model->taxes()->get()->map(fn (BillTax $t) => ['name' => $t->tax_name.' '.Money::of($t->rate)->strippedOfTrailingZeros().'%'
                .($t->is_inclusive ? ' (incl.)' : ''), 'amount' => Money::str($t->tax_amount)])->all(),
            'payments' => $payments->all(),
            'refunds' => $order->refunds()->orderBy('refunded_at')->get()->map(fn (Refund $r) => ['amount' => $r->amount, 'method' => $r->method,
                'reference' => self::mask($r->reference), 'reason' => $r->reason, 'refunded_at' => $r->refunded_at?->toIso8601String()])->all(),
            'currency_code' => $order->currency_code, 'footer' => config('rms.pos.receipt_footer', 'Thank you!'),
        ]);
    }

    public function printed(Request $request, Branch $branch, string $bill): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.view', $branch);

        $count = PosService::db()->transaction(function () use ($request, $branch, $bill) {
            $model = BillController::findBill($branch, $bill, true);
            if ($model->status === 'void') {
                throw new RuleViolation('bill_void', 'A void bill cannot be printed.');
            }
            $reprint = $model->print_count >= 1;
            if ($reprint) {
                $this->pos->authorize($request->user(), 'receipts.reprint', $branch);
            }
            $old = $model->print_count;
            $model->print_count = $old + 1;
            $model->save();
            Audit::record($reprint ? 'receipt_reprinted' : 'receipt_printed', $model, ['print_count' => $old], ['print_count' => $model->print_count], $branch->id);

            return $model->print_count;
        });

        return ApiResponse::ok(['print_count' => $count]);
    }
}
