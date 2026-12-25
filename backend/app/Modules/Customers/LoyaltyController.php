<?php

namespace App\Modules\Customers;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Pos\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Loyalty settings, a customer's points ledger and manual adjustments (docs/m12-spec.md decision 2). */
class LoyaltyController
{
    public function __construct(private CustomerService $customers, private LoyaltyService $loyalty, private Access $access) {}

    public static function presentProgram(?LoyaltyProgram $p, string $businessId): array
    {
        return [
            'business_id' => $businessId, 'is_enabled' => (bool) $p?->is_enabled,
            'earn_per_lkr' => Money::str($p?->earn_per_lkr ?? '100'), 'point_value_lkr' => Money::str($p?->point_value_lkr ?? '1'),
            'max_redeem_percent' => Money::str($p?->max_redeem_percent ?? '50'), 'min_redeem_points' => (int) ($p?->min_redeem_points ?? 0),
            'tiers' => $p ? $p->tiers()->get()->map(fn (LoyaltyTier $t) => ['id' => $t->id, 'name' => $t->name,
                'min_spend' => Money::str($t->min_spend), 'multiplier' => Money::str($t->multiplier)])->all() : [],
        ];
    }

    public function showProgram(Request $request): JsonResponse
    {
        $data = $request->validate(['business_id' => ['nullable', 'uuid']]);
        $business = $this->customers->business($request->user(), 'customers.view', $data['business_id'] ?? null);

        return ApiResponse::ok(self::presentProgram($this->loyalty->program($business), $business));
    }

    /** Saves the programme and replaces its tiers. */
    public function updateProgram(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['nullable', 'uuid'], 'is_enabled' => ['required', 'boolean'],
            'earn_per_lkr' => ['required', 'numeric', 'gt:0', 'max:1000000'], 'point_value_lkr' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'max_redeem_percent' => ['required', 'numeric', 'between:0,100'], 'min_redeem_points' => ['required', 'integer', 'min:0', 'max:100000000'],
            'tiers' => ['present', 'array', 'max:10'], 'tiers.*.name' => ['required', 'string', 'max:40', 'regex:/\S/', 'distinct'],
            'tiers.*.min_spend' => ['required', 'numeric', 'min:0', 'max:999999999999', 'distinct'],
            'tiers.*.multiplier' => ['required', 'numeric', 'between:1,10'],
        ]);
        $business = $this->customers->business($request->user(), 'loyalty.manage', $data['business_id'] ?? null);
        $this->access->authorize($request->user(), 'loyalty.manage', $business); // programme is business-wide

        $p = DB::connection('tenant')->transaction(function () use ($data, $business) {
            $p = LoyaltyProgram::query()->where('business_id', $business)->lockForUpdate()->first() ?? new LoyaltyProgram(['business_id' => $business]);
            $old = $p->exists ? self::presentProgram($p, $business) : null;
            $p->fill(['is_enabled' => $data['is_enabled'], 'earn_per_lkr' => Money::str($data['earn_per_lkr']),
                'point_value_lkr' => Money::str($data['point_value_lkr']), 'max_redeem_percent' => Money::str($data['max_redeem_percent']),
                'min_redeem_points' => $data['min_redeem_points']])->save();
            // Tiers are replaced; a customer's tier is set again on the next earn (FK sets it null meanwhile).
            LoyaltyTier::query()->where('loyalty_program_id', $p->id)->delete();
            foreach ($data['tiers'] as $t) {
                LoyaltyTier::create(['business_id' => $business, 'loyalty_program_id' => $p->id, 'name' => trim($t['name']),
                    'min_spend' => Money::str($t['min_spend']), 'multiplier' => Money::str($t['multiplier'])]);
            }
            Audit::record('loyalty.program_saved', $p, $old, self::presentProgram($p, $business));

            return $p;
        });

        return ApiResponse::ok(self::presentProgram($p->refresh(), $business), 'Loyalty settings saved');
    }

    public function ledger(Request $request, string $customer): JsonResponse
    {
        $data = $request->validate(['per_page' => ['nullable', 'integer', 'between:1,100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $c = $this->customers->find($request->user(), 'customers.view', $customer);
        $page = LoyaltyTransaction::query()->where('customer_id', $c->id)->orderByDesc('created_at')->orderByDesc('id')->paginate($data['per_page'] ?? 25);
        $tier = $c->loyalty_tier_id ? LoyaltyTier::query()->find($c->loyalty_tier_id) : null;

        return ApiResponse::ok([
            'points_balance' => (int) $c->points_balance,
            'tier' => $tier ? ['id' => $tier->id, 'name' => $tier->name, 'multiplier' => Money::str($tier->multiplier)] : null,
            'rolling_spend' => (string) $this->loyalty->rollingSpend($c->id),
            'transactions' => $page->getCollection()->map(fn (LoyaltyTransaction $t) => ['id' => $t->id, 'type' => $t->type, 'points' => $t->points,
                'balance_after' => $t->balance_after, 'order_id' => $t->order_id, 'feedback_id' => $t->feedback_id, 'reason' => $t->reason,
                'created_by' => $t->created_by, 'created_at' => $t->created_at?->toIso8601String()])->all(),
        ], 'OK', 200, ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function adjust(Request $request, string $customer): JsonResponse
    {
        $data = $request->validate(['points' => ['required', 'integer', 'not_in:0', 'between:-100000000,100000000'], 'reason' => ['required', 'string', 'min:3', 'max:255']]);
        $row = DB::connection('tenant')->transaction(function () use ($request, $customer, $data) {
            $c = $this->customers->find($request->user(), 'loyalty.manage', $customer, true);
            $this->access->authorize($request->user(), 'loyalty.manage', $c->business_id);
            if ($c->isAnonymised()) {
                throw new RuleViolation('customer_anonymised', 'This customer was anonymised and cannot be changed.', 409);
            }
            $this->loyalty->enabledProgram($c->business_id);
            $row = $this->loyalty->post($c->id, 'adjust', (int) $data['points'], ['reason' => $data['reason'], 'created_by' => $request->user()->id]);
            Audit::record('loyalty.adjusted', $c, null, ['points' => $row->points, 'balance_after' => $row->balance_after, 'reason' => $data['reason']]);

            return $row;
        });

        return ApiResponse::ok(['points_balance' => $row->balance_after, 'transaction_id' => $row->id], 'Points adjusted', 201);
    }
}
