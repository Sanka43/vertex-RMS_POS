<?php

namespace App\Modules\Online;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Modules\Business\Branch;
use App\Modules\Reservations\ReservationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Staff side of online ordering (docs/m13-spec.md §b decisions 1, 2, 5, 7): settings, zones, the order queue. Branch-scoped. */
class OnlineController
{
    public function __construct(private Access $access, private OnlineService $service, private OnlinePresenter $present) {}

    public function settings(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'online.view', $branch);

        return ApiResponse::ok($this->present->settings($branch, $this->service->settings($branch)));
    }

    /** PUT: creates the row on first save (public_slug required then). */
    public function updateSettings(Request $request, Branch $branch): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'online.manage', $branch);
        $s = $this->service->settings($branch);
        $data = $request->validate([
            'public_slug' => [$s ? 'sometimes' : 'required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])$/',
                Rule::unique('tenant.online_order_settings', 'public_slug')->ignore($branch->id, 'branch_id')],
            'enabled' => ['sometimes', 'boolean'], 'accepting_orders' => ['sometimes', 'boolean'],
            'pickup_enabled' => ['sometimes', 'boolean'], 'delivery_enabled' => ['sometimes', 'boolean'],
            'minimum_order' => ['sometimes', 'numeric', 'decimal:0,2', 'min:0', 'max:1000000'],
            'pickup_prep_minutes' => ['sometimes', 'integer', 'min:0', 'max:600'], 'delivery_minutes' => ['sometimes', 'integer', 'min:0', 'max:600'],
        ]);
        DB::connection('tenant')->transaction(function () use (&$s, $branch, $user, $data) {
            if (! $s) {
                $s = OnlineSettings::query()->create($data + ['branch_id' => $branch->id, 'business_id' => $branch->business_id, 'updated_by' => $user->id]);
                Audit::created($s, $branch->id);

                return;
            }
            $s->fill($data + ['updated_by' => $user->id]);
            Audit::saveWithTrail($s, $branch->id);
        });

        return ApiResponse::ok($this->present->settings($branch, $s->refresh()), 'Online ordering settings saved.');
    }

    public function zones(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'online.view', $branch);
        $data = $request->validate(['status' => ['nullable', Rule::in(DeliveryZone::STATUSES)]]);
        $rows = DeliveryZone::query()->where('branch_id', $branch->id)->when($data['status'] ?? null, fn ($q, $st) => $q->where('status', $st))
            ->orderBy('sort_order')->orderBy('name')->get();

        return ApiResponse::ok($rows->map(fn ($z) => $this->present->zone($z))->all());
    }

    public function storeZone(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'online.manage', $branch);
        $data = $request->validate($this->zoneRules(true));
        $this->uniqueName($branch, $data['name'], null);
        $z = DB::connection('tenant')->transaction(function () use ($branch, $data) {
            $z = DeliveryZone::query()->create($data + ['business_id' => $branch->business_id, 'branch_id' => $branch->id, 'status' => 'active']);
            Audit::created($z, $branch->id);

            return $z;
        });

        return ApiResponse::ok($this->present->zone($z->refresh()), 'Delivery zone added.', 201);
    }

    /** PATCH: edit, archive (status archived) or restore. Zones are never deleted (decision 2). */
    public function updateZone(Request $request, Branch $branch, string $zone): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'online.manage', $branch);
        $z = DeliveryZone::query()->where('branch_id', $branch->id)->findOrFail($zone);
        $data = $request->validate($this->zoneRules(false) + ['status' => ['sometimes', Rule::in(DeliveryZone::STATUSES)]]);
        if (($data['status'] ?? $z->status) === 'active') {
            $this->uniqueName($branch, $data['name'] ?? $z->name, $z->id);
        }
        DB::connection('tenant')->transaction(fn () => Audit::saveWithTrail($z->fill($data), $branch->id));

        return ApiResponse::ok($this->present->zone($z->refresh()), 'Delivery zone updated.');
    }

    /** Queue: open orders by default (oldest first), or by status / branch-local day. */
    public function orders(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'online.orders', $branch);
        $data = $request->validate(['status' => ['nullable', 'string', 'max:200'], 'date' => ['nullable', 'date_format:Y-m-d'],
            'fulfilment' => ['nullable', Rule::in(['pickup', 'delivery'])]]);
        $statuses = array_values(array_filter(explode(',', $data['status'] ?? '')));
        if (array_diff($statuses, OnlineOrder::STATUSES)) {
            throw ValidationException::withMessages(['status' => 'The selected status is invalid.']);
        }
        $q = OnlineOrder::query()->where('branch_id', $branch->id)->with('order', 'zone', 'rider')
            ->whereIn('online_status', $statuses ?: OnlineOrder::OPEN)
            ->when($data['fulfilment'] ?? null, fn ($q, $f) => $q->where('fulfilment', $f));
        if ($data['date'] ?? null) {
            [$from, $to] = ReservationService::day($branch, $data['date']);
            $q->where('created_at', '>=', $from)->where('created_at', '<', $to);
        }
        $rows = $q->orderBy('created_at')->limit(300)->get();

        return ApiResponse::ok($rows->map(fn ($o) => $this->present->order($o))->all(), meta: ['poll_seconds' => 20]);
    }

    public function show(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'online.orders', $branch);

        return ApiResponse::ok($this->present->order($this->find($branch, $order), true));
    }

    public function status(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'online.orders', $branch);
        $data = $request->validate(['status' => ['required', Rule::in(OnlineOrder::STATUSES)], 'reason' => ['nullable', 'string', 'min:3', 'max:255']]);
        $o = $this->service->transition($request->user(), $branch, $order, $data['status'], $data['reason'] ?? null);

        return ApiResponse::ok($this->present->order($this->find($branch, $o->id), true), 'Online order updated.');
    }

    public function rider(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'online.orders', $branch);
        $data = $request->validate(['employee_id' => ['present', 'nullable', 'uuid']]);
        $o = $this->service->assignRider($request->user(), $branch, $order, $data['employee_id']);

        return ApiResponse::ok($this->present->order($this->find($branch, $o->id), true), $data['employee_id'] ? 'Rider assigned.' : 'Rider removed.');
    }

    private function find(Branch $branch, string $id): OnlineOrder
    {
        return OnlineOrder::query()->where('branch_id', $branch->id)->with('order', 'zone', 'rider', 'events')->findOrFail($id);
    }

    private function zoneRules(bool $create): array
    {
        $r = $create ? 'required' : 'sometimes';

        return [
            'name' => [$r, 'string', 'max:80', 'regex:/\S/'], 'delivery_fee' => [$r, 'numeric', 'decimal:0,2', 'min:0', 'max:100000'],
            'minimum_order' => ['sometimes', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:1000000'],
            'boundary_description' => ['sometimes', 'nullable', 'string', 'max:500'], 'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
        ];
    }

    private function uniqueName(Branch $branch, string $name, ?string $except): void
    {
        $taken = DeliveryZone::query()->where('branch_id', $branch->id)->where('status', 'active')
            ->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])->when($except, fn ($q) => $q->where('id', '<>', $except))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'An active zone already has this name.']);
        }
    }
}
