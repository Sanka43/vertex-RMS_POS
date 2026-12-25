<?php

namespace App\Modules\Customers;

use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Core\Licensing\Entitlements;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Pos\Money;
use App\Modules\Pos\PosService;
use App\Modules\Pos\Presenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POS points redemption on an open order (docs/m12-spec.md decision 2): a fixed LKR discount through the order totals path. */
class LoyaltyRedemptionController
{
    public function __construct(private PosService $pos, private Presenter $present, private LoyaltyService $loyalty,
        private Entitlements $entitlements, private TenantManager $tenants) {}

    private function licensed(): void
    {
        if (! $this->entitlements->allows($this->tenants->current(), 'customers')) {
            throw new RuleViolation('module_not_licensed', 'This feature is not included in your plan.', 403);
        }
    }

    public function store(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'loyalty.redeem', $branch);
        $this->licensed();
        $data = $request->validate(['version' => ['required', 'integer'], 'points' => ['required', 'integer', 'min:1', 'max:100000000']]);

        $model = PosService::db()->transaction(function () use ($request, $branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $this->pos->requireStatus($model, ['open'], 'order_not_open', 'Points can only be redeemed on an open order.');
            $this->pos->requireNotHeld($model);
            $this->loyalty->release($model, $request->user()->id);
            $t = $this->pos->refreshTotals($branch, $model)['totals'];
            $this->loyalty->redeem($model, (int) $data['points'], Money::of($t['subtotal'])->minus(Money::of($t['discount_total'])), $request->user()->id);
            $this->pos->refreshTotals($branch, $model);
            $this->pos->saveOrder($model, 'loyalty_redeemed');

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Points redeemed');
    }

    public function destroy(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->pos->authorize($request->user(), 'loyalty.redeem', $branch);
        $data = $request->validate(['version' => ['required', 'integer']]);

        $model = PosService::db()->transaction(function () use ($request, $branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $this->pos->requireStatus($model, ['open'], 'order_not_open', 'Points can only change on an open order.');
            $this->loyalty->release($model, $request->user()->id);
            $this->pos->refreshTotals($branch, $model);
            $this->pos->saveOrder($model, 'loyalty_released');

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Redemption removed');
    }
}
