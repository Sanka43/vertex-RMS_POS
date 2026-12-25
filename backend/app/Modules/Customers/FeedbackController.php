<?php

namespace App\Modules\Customers;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Feedback & service recovery (docs/m12-spec.md decision 3). Branch-scoped by customers.feedback. */
class FeedbackController
{
    public function __construct(private Access $access, private LoyaltyService $loyalty) {}

    private function present(CustomerFeedback $f): array
    {
        return $f->only(['id', 'business_id', 'branch_id', 'customer_id', 'order_id', 'rating', 'channel', 'comment', 'status',
            'recovery_action', 'goodwill_points', 'voucher_code', 'resolved_by', 'created_by']) + [
                'customer_name' => $f->customer_id ? CustomerService::displayName(Customer::query()->find($f->customer_id)) : null,
                'resolved_at' => $f->resolved_at?->toIso8601String(), 'created_at' => $f->created_at?->toIso8601String()];
    }

    private function find(Request $request, string $id, bool $lock = false): CustomerFeedback
    {
        $q = CustomerFeedback::query()->whereIn('branch_id', $this->access->branchIds($request->user(), 'customers.feedback'));

        return ($lock ? $q->lockForUpdate() : $q)->findOrFail($id);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['nullable', 'uuid'], 'status' => ['nullable', 'in:open,resolved'], 'customer_id' => ['nullable', 'uuid'],
            'rating_max' => ['nullable', 'integer', 'between:1,5'], 'per_page' => ['nullable', 'integer', 'between:1,100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $branches = $this->access->branchIds($request->user(), 'customers.feedback');
        if (($data['branch_id'] ?? null) && ! in_array($data['branch_id'], $branches, true)) {
            throw new AuthorizationException;
        }
        $page = CustomerFeedback::query()->whereIn('branch_id', isset($data['branch_id']) ? [$data['branch_id']] : $branches)
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($data['customer_id'] ?? null, fn ($q, $v) => $q->where('customer_id', $v))
            ->when($data['rating_max'] ?? null, fn ($q, $v) => $q->where('rating', '<=', $v))
            ->orderByDesc('created_at')->paginate($data['per_page'] ?? 25);

        return ApiResponse::ok($page->getCollection()->map(fn ($f) => $this->present($f))->all(), 'OK', 200,
            ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'uuid'], 'customer_id' => ['nullable', 'uuid'], 'order_id' => ['nullable', 'uuid'],
            'rating' => ['required', 'integer', 'between:1,5'], 'channel' => ['required', 'in:'.implode(',', CustomerFeedback::CHANNELS)],
            'comment' => ['nullable', 'string', 'max:2000']]);
        $branch = Branch::query()->findOrFail($data['branch_id']);
        $this->access->authorizeBranch($request->user(), 'customers.feedback', $branch);
        $customerId = $data['customer_id'] ?? null;
        if ($orderId = $data['order_id'] ?? null) {
            $order = DB::connection('tenant')->table('orders')->where('branch_id', $branch->id)->where('id', $orderId)->first(['id', 'customer_id']);
            if (! $order) {
                throw ValidationException::withMessages(['order_id' => 'The order is not in this branch.']);
            }
            $customerId ??= $order->customer_id;
        }
        if ($customerId && ! Customer::query()->where('business_id', $branch->business_id)->whereKey($customerId)->exists()) {
            throw ValidationException::withMessages(['customer_id' => 'The customer is not in this business.']);
        }
        $f = DB::connection('tenant')->transaction(function () use ($request, $branch, $data, $customerId) {
            $f = CustomerFeedback::create(['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'customer_id' => $customerId,
                'order_id' => $data['order_id'] ?? null, 'rating' => $data['rating'], 'channel' => $data['channel'],
                'comment' => $data['comment'] ?? null, 'created_by' => $request->user()->id]);
            Audit::record('feedback.created', $f, null, ['rating' => $f->rating, 'channel' => $f->channel], $branch->id);

            return $f;
        });

        return ApiResponse::ok($this->present($f->refresh()), 'Feedback recorded', 201);
    }

    /** Close with the recovery action; goodwill points go to the customer's ledger as an adjust row. */
    public function resolve(Request $request, string $feedback): JsonResponse
    {
        $data = $request->validate(['recovery_action' => ['required', 'string', 'min:3', 'max:1000'],
            'goodwill_points' => ['nullable', 'integer', 'min:0', 'max:1000000'], 'voucher_code' => ['nullable', 'string', 'max:40']]);
        $f = DB::connection('tenant')->transaction(function () use ($request, $feedback, $data) {
            $f = $this->find($request, $feedback, true);
            if ($f->status === 'resolved') {
                throw new RuleViolation('feedback_resolved', 'This feedback is already resolved.', 409);
            }
            $points = (int) ($data['goodwill_points'] ?? 0);
            if ($points > 0) {
                if (! $f->customer_id) {
                    throw new RuleViolation('customer_required', 'Goodwill points need a customer on the feedback.', 422);
                }
                $this->loyalty->enabledProgram($f->business_id);
            }
            $f->fill(['status' => 'resolved', 'recovery_action' => $data['recovery_action'], 'goodwill_points' => $points,
                'voucher_code' => $data['voucher_code'] ?? null, 'resolved_by' => $request->user()->id, 'resolved_at' => now()])->save();
            if ($points > 0) {
                $this->loyalty->post($f->customer_id, 'adjust', $points, ['feedback_id' => $f->id, 'reason' => 'Goodwill', 'created_by' => $request->user()->id]);
            }
            Audit::record('feedback.resolved', $f, ['status' => 'open'], ['status' => 'resolved', 'goodwill_points' => $points], $f->branch_id);

            return $f;
        });

        return ApiResponse::ok($this->present($f->refresh()), 'Feedback resolved');
    }
}
