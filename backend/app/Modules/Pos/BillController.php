<?php

namespace App\Modules\Pos;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Kitchen\KitchenService;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Bills (docs/m4-spec.md §5.2). */
class BillController
{
    public function __construct(private PosService $pos, private Presenter $present, private KitchenService $kitchen) {}

    /** Void a bill in place; the row is frozen from then on. */
    public static function voidBill(Bill $bill, string $userId, string $reason): void
    {
        $old = ['status' => $bill->status];
        $bill->fill(['status' => 'void', 'voided_by' => $userId, 'voided_at' => now(), 'void_reason' => $reason])->save();
        Audit::record('voided', $bill, $old, ['status' => 'void', 'void_reason' => $reason], $bill->branch_id);
    }

    public static function findBill(Branch $branch, string $id, bool $lock = false): Bill
    {
        return Bill::query()->where('branch_id', $branch->id)->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
    }

    public function issue(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.manage', $branch);
        $data = $request->validate(['version' => ['required', 'integer']]);

        $bill = PosService::db()->transaction(function () use ($request, $branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $result = $this->pos->refreshTotals($branch, $model);
            if ($model->status !== 'open' || $result['models']->isEmpty()) {
                throw new RuleViolation('order_not_billable', 'Only an open order with at least one line can be billed.');
            }
            // M5 D3: lines still waiting for the kitchen are sent with the bill.
            $this->kitchen->send($branch, $model, $request->user());
            $t = $result['totals'];
            $date = $this->pos->businessDate($branch);

            $bill = Bill::create([
                'business_id' => $model->business_id, 'branch_id' => $branch->id, 'order_id' => $model->id,
                'bill_number' => PosService::formatNumber($date, $this->pos->nextNumber($branch, $date, 'last_bill_number'), 'B'),
                'status' => 'issued', 'subtotal' => (string) $t['subtotal'], 'discount_total' => (string) $t['discount_total'],
                'service_charge_total' => (string) $t['service_charge_total'], 'tax_total' => (string) $t['tax_total'],
                'tax_inclusive_total' => (string) $t['tax_inclusive_total'], 'grand_total' => (string) $t['grand_total'],
                'paid_total' => '0.00', 'balance_due' => (string) $t['grand_total'],
                'issued_by' => $request->user()->id, 'issued_at' => now(),
            ]);

            $result['models']->load('modifiers');
            foreach ($result['models'] as $id => $line) {
                $r = $result['lines'][$id];
                $mods = $line->modifiers->pluck('option_name')->all();
                BillLine::create([
                    'bill_id' => $bill->id, 'order_line_id' => $line->id,
                    'description' => mb_substr($line->item_name.($line->variant_name ? " ({$line->variant_name})" : '').($mods ? ' + '.implode(', ', $mods) : ''), 0, 255),
                    'quantity' => $line->quantity, 'unit_price' => (string) Money::of($line->unit_price)->plus(Money::of($line->modifiers_total)),
                    'discount_amount' => (string) Money::round($r['discount']), 'net_amount' => (string) Money::round($r['net']),
                    'service_charge_amount' => (string) Money::round($r['sc']), 'tax_amount' => (string) Money::round($r['tax']),
                    'total_amount' => (string) Money::round($r['total']),
                ]);
            }
            foreach ($result['taxes'] as $row) {
                BillTax::create(['bill_id' => $bill->id] + array_map(fn ($v) => $v instanceof BigDecimal ? (string) $v : $v, $row));
            }
            Audit::created($bill, $branch->id);

            $this->pos->transition($model, 'billed');
            $this->pos->saveOrder($model, 'billed');

            return $bill;
        });

        return ApiResponse::ok($this->present->bill($bill->refresh()), 'Bill issued', 201);
    }

    public function reopen(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.cancel', $branch);
        $data = $request->validate(['version' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:3', 'max:255']]);

        $model = PosService::db()->transaction(function () use ($request, $branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $bill = $model->liveBill();
            if ($model->status !== 'billed' || ! $bill || $bill->status !== 'issued'
                || $bill->payments()->where('status', 'completed')->exists()) {
                throw new RuleViolation('bill_not_reopenable', 'Only an issued bill with no payments can be reopened.');
            }
            self::voidBill($bill, $request->user()->id, $data['reason']);
            $this->pos->transition($model, 'open', $data['reason']);
            $this->pos->saveOrder($model, 'reopened');

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Order reopened');
    }

    public function show(Request $request, Branch $branch, string $bill): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.view', $branch);

        return ApiResponse::ok($this->present->bill(self::findBill($branch, $bill)));
    }
}
