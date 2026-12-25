<?php

namespace App\Modules\Customers;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Pos\Money;
use App\Modules\Users\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Customer book (spec §6.12 limited by §17.1, docs/m8-spec.md "Customers"). Per business; never deleted. */
class CustomerController
{
    private const PAID = "('paid','partially_refunded','refunded')";

    public function __construct(private CustomerService $customers, private Access $access) {}

    private function rules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'first_name' => [$req, 'string', 'max:60', 'regex:/\S/'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:60'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'date_of_birth' => ['sometimes', 'nullable', 'date', 'before:today'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['sometimes', 'in:active,inactive'],
        ];
    }

    /** Visits/spend over paid orders (net of refunds), limited to branches where the caller holds customers.view. */
    private function stats(User $user, array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        return DB::connection('tenant')->table('orders')
            ->whereIn('customer_id', $customerIds)->whereIn('branch_id', $this->access->branchIds($user, 'customers.view'))
            ->whereRaw('status IN '.self::PAID)->groupBy('customer_id')
            ->selectRaw('customer_id, count(*) AS visit_count, sum(grand_total - refunded_total) AS total_spend, max(business_date) AS last_visit_on')
            ->get()->keyBy('customer_id')->all();
    }

    private function present(Customer $c, ?object $s = null, bool $full = false): array
    {
        $out = ['id' => $c->id, 'business_id' => $c->business_id, 'customer_code' => $c->customer_code, 'first_name' => $c->first_name,
            'last_name' => $c->last_name, 'phone' => $c->phone, 'email' => $c->email, 'status' => $c->status,
            'marketing_consent' => $c->marketing_consent, 'points_balance' => (int) $c->points_balance, 'loyalty_tier_id' => $c->loyalty_tier_id,
            'visit_count' => (int) ($s->visit_count ?? 0), 'total_spend' => Money::str($s->total_spend ?? '0'), 'last_visit_on' => $s->last_visit_on ?? null];

        return $full ? $out + ['date_of_birth' => $c->date_of_birth?->toDateString(), 'notes' => $c->notes,
            'consent_updated_at' => $c->consent_updated_at?->toIso8601String(), 'opt_in_at' => $c->opt_in_at?->toIso8601String(),
            'opt_out_at' => $c->opt_out_at?->toIso8601String(), 'consent_source' => $c->consent_source, 'anonymised_at' => $c->anonymised_at?->toIso8601String(),
            'created_at' => $c->created_at?->toIso8601String()] : $out;
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'in:active,inactive,anonymised'],
            'business_id' => ['nullable', 'uuid'], 'per_page' => ['nullable', 'integer', 'between:1,100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $business = $this->customers->business($request->user(), 'customers.view', $data['business_id'] ?? null);

        $q = Customer::query()->where('business_id', $business);
        if ($data['status'] ?? null) {
            $q->where('status', $data['status']);
        }
        if ($s = trim($data['q'] ?? '')) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $phone = null;
            try {
                $phone = CustomerService::normalisePhone($s);
            } catch (RuleViolation) {
            }
            // Phones are stored as +94…, so a part-typed local number (077 12…) is matched in that form.
            $typed = preg_replace('/[\s\-().]/', '', $s);
            $partial = preg_match('/^\+?\d{3,}$/', $typed) ? '%'.preg_replace('/^0/', '+94', $typed).'%' : null;
            $q->where(fn ($w) => $w->whereRaw("(first_name || ' ' || coalesce(last_name, '')) ILIKE ?", [$like])
                ->orWhere('email', 'ilike', $like)->orWhere('customer_code', 'ilike', $like)->orWhere('phone', 'like', $like)
                ->when($partial, fn ($w) => $w->orWhere('phone', 'like', $partial))
                ->when($phone, fn ($w) => $w->orWhere('phone', $phone)));
        }
        $page = $q->orderBy('first_name')->orderBy('customer_code')->paginate($data['per_page'] ?? 25);
        $stats = $this->stats($request->user(), $page->getCollection()->pluck('id')->all());

        return ApiResponse::ok($page->getCollection()->map(fn (Customer $c) => $this->present($c, $stats[$c->id] ?? null))->all(), 'OK', 200,
            ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function show(Request $request, string $customer): JsonResponse
    {
        $user = $request->user();
        $c = $this->customers->find($user, 'customers.view', $customer);
        $orders = DB::connection('tenant')->table('orders as o')->join('branches as br', 'br.id', '=', 'o.branch_id')
            ->where('o.customer_id', $c->id)->whereIn('o.branch_id', $this->access->branchIds($user, 'customers.view'))
            ->orderByDesc('o.business_date')->orderByDesc('o.created_at')->limit(20)
            ->get(['o.id', 'o.order_number', 'o.business_date', 'o.status', 'o.grand_total', 'o.refunded_total', 'o.branch_id', 'br.name as branch_name'])
            ->map(fn ($o) => ['id' => $o->id, 'order_number' => $o->order_number, 'business_date' => $o->business_date, 'status' => $o->status,
                'branch_id' => $o->branch_id, 'branch_name' => $o->branch_name, 'total' => Money::str($o->grand_total), 'refunded' => Money::str($o->refunded_total)]);

        // M13a decision 5: last 20 reservations at branches where the caller may see reservations.
        $reservations = DB::connection('tenant')->table('reservations as r')->join('branches as br', 'br.id', '=', 'r.branch_id')
            ->where('r.customer_id', $c->id)->whereIn('r.branch_id', $this->access->branchIds($user, 'reservations.view'))
            ->orderByDesc('r.starts_at')->limit(20)
            ->get(['r.id', 'r.starts_at', 'r.party_size', 'r.status', 'r.branch_id', 'br.name as branch_name'])
            ->map(fn ($r) => ['id' => $r->id, 'starts_at' => Carbon::parse($r->starts_at)->toIso8601String(), 'party_size' => (int) $r->party_size,
                'status' => $r->status, 'branch_id' => $r->branch_id, 'branch_name' => $r->branch_name])->all();

        return ApiResponse::ok($this->present($c, $this->stats($user, [$c->id])[$c->id] ?? null, true) + [
            'can_anonymise' => ! $c->isAnonymised() && $this->access->allows($user, 'customers.erase', $c->business_id),
            'recent_orders' => $orders->all(),
            'recent_reservations' => $reservations,
        ]);
    }

    /** phone_taken (409) carries the existing id so the POS can attach that customer instead. */
    private function guardUnique(string $business, ?string $phone, ?string $email, ?string $exceptId = null): void
    {
        $base = fn () => Customer::query()->where('business_id', $business)->where('status', '<>', 'anonymised')
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId));
        if ($phone && ($id = $base()->where('phone', $phone)->value('id'))) {
            throw new RuleViolation('phone_taken', 'A customer with this phone number exists.', 409, ['customer_id' => $id]);
        }
        if ($email && $base()->whereRaw('lower(email) = lower(?)', [$email])->exists()) {
            throw new RuleViolation('email_taken', 'A customer with this email exists.', 409);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true) + ['business_id' => ['nullable', 'uuid'], 'marketing_consent' => ['sometimes', 'boolean'],
            'consent_source' => ['sometimes', 'in:pos,qr,admin,import']]);
        $business = $this->customers->business($request->user(), 'customers.manage', $data['business_id'] ?? null);
        $data['phone'] = CustomerService::normalisePhone($data['phone'] ?? null);
        $data['first_name'] = trim($data['first_name']);

        $c = DB::connection('tenant')->transaction(function () use ($data, $business, $request) {
            // Serialise creates per business on the sequence row, so the uniqueness check and the insert cannot race.
            $code = CustomerSequence::next($business);
            $this->guardUnique($business, $data['phone'], $data['email'] ?? null);
            $consent = (bool) ($data['marketing_consent'] ?? false);
            $c = Customer::create(array_intersect_key($data, array_flip(['first_name', 'last_name', 'phone', 'email', 'date_of_birth', 'notes', 'status']))
                + ['business_id' => $business, 'customer_code' => $code, 'created_by' => $request->user()->id,
                    'marketing_consent' => $consent, 'consent_updated_at' => $consent ? now() : null,
                    'opt_in_at' => $consent ? now() : null, 'consent_source' => $consent ? ($data['consent_source'] ?? 'pos') : null]);
            Audit::record('customer.created', $c, null, $c->only(['customer_code', 'status', 'marketing_consent']));

            return $c;
        });

        return ApiResponse::ok($this->present($c->refresh(), null, true), 'Customer created', 201);
    }

    public function update(Request $request, string $customer): JsonResponse
    {
        $data = $request->validate($this->rules(false));
        if (array_key_exists('phone', $data)) {
            $data['phone'] = CustomerService::normalisePhone($data['phone']);
        }
        if (isset($data['first_name'])) {
            $data['first_name'] = trim($data['first_name']);
        }
        $c = DB::connection('tenant')->transaction(function () use ($request, $customer, $data) {
            $c = $this->customers->find($request->user(), 'customers.manage', $customer, true);
            if ($c->isAnonymised()) {
                throw new RuleViolation('customer_anonymised', 'This customer was anonymised and cannot be changed.', 409);
            }
            DB::connection('tenant')->table('business_customer_sequences')->where('business_id', $c->business_id)->lockForUpdate()->first();
            $this->guardUnique($c->business_id, $data['phone'] ?? null, $data['email'] ?? null, $c->id);
            $c->fill($data);
            $dirty = $c->getDirty();
            if ($dirty) {
                $old = array_intersect_key($c->getRawOriginal(), $dirty);
                $c->save();
                // Only field names are logged: personal values stay out of the audit log (anonymise must clear them).
                Audit::record('customer.updated', $c, ['fields' => array_keys($old)], ['fields' => array_keys($dirty)]);
            }

            return $c;
        });

        return ApiResponse::ok($this->present($c->refresh(), $this->stats($request->user(), [$c->id])[$c->id] ?? null, true), 'Customer updated');
    }

    public function consent(Request $request, string $customer): JsonResponse
    {
        $data = $request->validate(['marketing_consent' => ['required', 'boolean'], 'consent_source' => ['sometimes', 'in:pos,qr,admin,import']]);
        $c = DB::connection('tenant')->transaction(function () use ($request, $customer, $data) {
            $c = $this->customers->find($request->user(), 'customers.manage', $customer, true);
            if ($c->isAnonymised()) {
                throw new RuleViolation('customer_anonymised', 'This customer was anonymised and cannot be changed.', 409);
            }
            if ($c->marketing_consent !== (bool) $data['marketing_consent']) {
                $old = $c->marketing_consent;
                // M12a decision 1: opt-out is immediate; each change keeps its own time and source.
                $in = (bool) $data['marketing_consent'];
                $c->update(['marketing_consent' => $in, 'consent_updated_at' => now(), 'consent_source' => $data['consent_source'] ?? 'admin']
                    + ($in ? ['opt_in_at' => now()] : ['opt_out_at' => now()]));
                Audit::record('customer.consent_changed', $c, ['marketing_consent' => $old], ['marketing_consent' => $c->marketing_consent, 'consent_source' => $c->consent_source]);
            }

            return $c;
        });

        return ApiResponse::ok($this->present($c->refresh(), null, true), 'Consent updated');
    }

    /** Irreversible: clears personal fields and the order snapshots; money rows stay. */
    public function anonymise(Request $request, string $customer): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $c = DB::connection('tenant')->transaction(function () use ($request, $customer, $data) {
            $c = $this->customers->find($request->user(), 'customers.erase', $customer, true);
            // The customer belongs to the whole business, so a grant for one branch is not enough.
            $this->access->authorize($request->user(), 'customers.erase', $c->business_id);
            if ($c->isAnonymised()) {
                throw new RuleViolation('customer_anonymised', 'This customer is already anonymised.', 409);
            }
            $orders = CustomerService::erase(DB::connection('tenant'), $c->id);
            $this->customers->scrubReplays($c->id);
            Audit::record('customer.anonymised', $c, null, ['reason' => $data['reason'], 'orders_cleared' => $orders]);

            return $c;
        });

        return ApiResponse::ok($this->present($c->refresh(), null, true), 'Customer anonymised');
    }
}
