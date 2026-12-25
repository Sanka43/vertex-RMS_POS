<?php

namespace App\Modules\Customers;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Modules\Pos\Money;
use App\Modules\Reports\Csv;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Customer segments (docs/m12-spec.md decision 4): saved rules evaluated on read. Campaign export = opted-in active
 * customers of a segment only (decision 1). Visits/spend are business-wide over paid orders, net of refunds.
 */
class SegmentController
{
    public function __construct(private CustomerService $customers) {}

    private function rules(): array
    {
        return ['name' => ['required', 'string', 'max:80', 'regex:/\S/'], 'promotion_id' => ['nullable', 'uuid'],
            'rules' => ['sometimes', 'array'], 'rules.tier_ids' => ['sometimes', 'array', 'max:20'], 'rules.tier_ids.*' => ['uuid'],
            'rules.last_visit_before' => ['sometimes', 'nullable', 'date'], 'rules.last_visit_after' => ['sometimes', 'nullable', 'date'],
            'rules.spend_min' => ['sometimes', 'nullable', 'numeric', 'min:0'], 'rules.spend_max' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'rules.visits_min' => ['sometimes', 'nullable', 'integer', 'min:0'], 'rules.visits_max' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'rules.opt_in' => ['sometimes', 'nullable', 'boolean']];
    }

    private const KEYS = ['tier_ids', 'last_visit_before', 'last_visit_after', 'spend_min', 'spend_max', 'visits_min', 'visits_max', 'opt_in'];

    private function present(CustomerSegment $s): array
    {
        return ['id' => $s->id, 'business_id' => $s->business_id, 'name' => $s->name, 'rules' => (object) $s->rules,
            'promotion_id' => $s->promotion_id, 'customer_count' => $this->query($s->business_id, $s->rules)->count(),
            'created_at' => $s->created_at?->toIso8601String()];
    }

    /** Active customers of the business matching the rules, with visit_count / total_spend / last_visit_on. */
    public function query(string $business, array $r): Builder
    {
        $stats = DB::connection('tenant')->table('orders')->where('business_id', $business)
            ->whereIn('status', ['paid', 'partially_refunded', 'refunded'])->whereNotNull('customer_id')->groupBy('customer_id')
            ->selectRaw('customer_id, count(*) AS visit_count, sum(grand_total - refunded_total) AS total_spend, max(business_date) AS last_visit_on');
        $q = DB::connection('tenant')->table('customers as c')->leftJoinSub($stats, 's', 's.customer_id', '=', 'c.id')
            ->where('c.business_id', $business)->where('c.status', 'active')
            ->select(['c.id', 'c.customer_code', 'c.first_name', 'c.last_name', 'c.phone', 'c.email', 'c.marketing_consent', 'c.points_balance', 'c.loyalty_tier_id',
                DB::raw('coalesce(s.visit_count, 0) AS visit_count'), DB::raw('coalesce(s.total_spend, 0) AS total_spend'), 's.last_visit_on']);
        if (! empty($r['tier_ids'])) {
            $q->whereIn('c.loyalty_tier_id', $r['tier_ids']);
        }
        if (! empty($r['last_visit_before'])) {
            $q->where(fn ($w) => $w->where('s.last_visit_on', '<', $r['last_visit_before'])->orWhereNull('s.last_visit_on'));
        }
        if (! empty($r['last_visit_after'])) {
            $q->where('s.last_visit_on', '>', $r['last_visit_after']);
        }
        if (isset($r['spend_min'])) {
            $q->whereRaw('coalesce(s.total_spend, 0) >= ?', [Money::str($r['spend_min'])]);
        }
        if (isset($r['spend_max'])) {
            $q->whereRaw('coalesce(s.total_spend, 0) <= ?', [Money::str($r['spend_max'])]);
        }
        if (isset($r['visits_min'])) {
            $q->whereRaw('coalesce(s.visit_count, 0) >= ?', [(int) $r['visits_min']]);
        }
        if (isset($r['visits_max'])) {
            $q->whereRaw('coalesce(s.visit_count, 0) <= ?', [(int) $r['visits_max']]);
        }
        if (isset($r['opt_in'])) {
            $q->where('c.marketing_consent', (bool) $r['opt_in']);
        }

        return $q;
    }

    private function find(Request $request, string $permission, string $id): CustomerSegment
    {
        return CustomerSegment::query()->whereIn('business_id', $this->customers->businessIds($request->user(), $permission))->findOrFail($id);
    }

    private function clean(array $data, string $business): array
    {
        if (($data['promotion_id'] ?? null) && ! DB::connection('tenant')->table('promotions')->where('business_id', $business)->where('id', $data['promotion_id'])->exists()) {
            throw ValidationException::withMessages(['promotion_id' => 'The promotion is not in this business.']);
        }

        return ['name' => trim($data['name']), 'promotion_id' => $data['promotion_id'] ?? null,
            'rules' => array_filter(array_intersect_key($data['rules'] ?? [], array_flip(self::KEYS)), fn ($v) => $v !== null && $v !== [])];
    }

    private function guardName(string $business, string $name, ?string $except = null): void
    {
        if (CustomerSegment::query()->where('business_id', $business)->where('name', $name)->when($except, fn ($q) => $q->whereKeyNot($except))->exists()) {
            throw ValidationException::withMessages(['name' => 'A segment with this name exists.']);
        }
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['business_id' => ['nullable', 'uuid']]);
        $business = $this->customers->business($request->user(), 'customers.view', $data['business_id'] ?? null);

        return ApiResponse::ok(CustomerSegment::query()->where('business_id', $business)->orderBy('name')->get()->map(fn ($s) => $this->present($s))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules() + ['business_id' => ['nullable', 'uuid']]);
        $business = $this->customers->business($request->user(), 'customers.campaigns', $data['business_id'] ?? null);
        $clean = $this->clean($data, $business);
        $this->guardName($business, $clean['name']);
        $s = CustomerSegment::create($clean + ['business_id' => $business, 'created_by' => $request->user()->id]);
        Audit::record('segment.created', $s, null, $clean);

        return ApiResponse::ok($this->present($s->refresh()), 'Segment saved', 201);
    }

    public function update(Request $request, string $segment): JsonResponse
    {
        $data = $request->validate($this->rules());
        $s = $this->find($request, 'customers.campaigns', $segment);
        $clean = $this->clean($data, $s->business_id);
        $this->guardName($s->business_id, $clean['name'], $s->id);
        $old = $s->only(['name', 'rules', 'promotion_id']);
        $s->update($clean);
        Audit::record('segment.updated', $s, $old, $clean);

        return ApiResponse::ok($this->present($s->refresh()), 'Segment saved');
    }

    public function destroy(Request $request, string $segment): JsonResponse
    {
        $s = $this->find($request, 'customers.campaigns', $segment);
        $s->delete();
        Audit::record('segment.deleted', $s, $s->only(['name', 'rules']), null);

        return ApiResponse::ok(null, 'Segment deleted');
    }

    /** Preview of matching customers (paged). */
    public function customers(Request $request, string $segment): JsonResponse
    {
        $data = $request->validate(['per_page' => ['nullable', 'integer', 'between:1,100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $s = $this->find($request, 'customers.view', $segment);
        $page = $this->query($s->business_id, $s->rules)->orderBy('c.first_name')->orderBy('c.customer_code')->paginate($data['per_page'] ?? 25);

        return ApiResponse::ok($page->getCollection()->map(fn ($c) => ['id' => $c->id, 'customer_code' => $c->customer_code,
            'name' => trim($c->first_name.' '.($c->last_name ?? '')), 'phone' => $c->phone, 'email' => $c->email,
            'marketing_consent' => (bool) $c->marketing_consent, 'points_balance' => (int) $c->points_balance,
            'visit_count' => (int) $c->visit_count, 'total_spend' => Money::str($c->total_spend), 'last_visit_on' => $c->last_visit_on])->all(),
            'OK', 200, ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    /** Campaign contacts: opted-in only, whatever the segment's own opt_in rule says. */
    public function export(Request $request, string $segment): Response
    {
        $s = $this->find($request, 'customers.campaigns', $segment);
        $rows = $this->query($s->business_id, $s->rules)->where('c.marketing_consent', true)->orderBy('c.customer_code')->get()
            ->map(fn ($c) => ['customer_code' => $c->customer_code, 'first_name' => $c->first_name, 'last_name' => $c->last_name,
                'phone' => $c->phone, 'email' => $c->email, 'points_balance' => (int) $c->points_balance])->all();
        Audit::record('segment.exported', $s, null, ['rows' => count($rows)]);
        $out = "\u{FEFF}".Csv::line(['Segment', $s->name, 'opted-in customers '.count($rows)]).Csv::line(['customer_code', 'first_name', 'last_name', 'phone', 'email', 'points_balance']);
        foreach ($rows as $r) {
            $out .= Csv::line(array_values($r));
        }

        return response($out, 200, ['Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="segment-'.preg_replace('/[^A-Za-z0-9-]+/', '-', $s->name).'.csv"']);
    }
}
