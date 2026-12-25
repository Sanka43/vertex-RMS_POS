<?php

namespace App\Modules\Pos;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Bills (docs/m4-spec.md §5.2). */
class BillController
{
    public function __construct(private PosService $pos, private Presenter $present, private OrderActions $actions) {}

    /** Void a bill in place; the row is frozen from then on. */
    public static function voidBill(Bill $bill, ?string $userId, string $reason): void
    {
        $old = ['status' => $bill->status];
        $bill->fill(['status' => 'void', 'voided_by' => $userId, 'voided_at' => now(), 'void_reason' => $reason])->save();
        BillSplit::query()->where('bill_id', $bill->id)->where('status', '!=', 'void')->update(['status' => 'void', 'updated_at' => now()]); // M10c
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
            $bill = $this->actions->issueBill($branch, $model, $request->user());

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
