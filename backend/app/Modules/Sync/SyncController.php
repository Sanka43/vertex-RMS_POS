<?php

namespace App\Modules\Sync;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Business\TaxProfile;
use App\Modules\Menu\BranchMenuController;
use App\Modules\Pos\PosService;
use App\Modules\Tables\DiningTable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Offline POS sync API (spec §8, §11 `/sync/*`, docs/m6-spec.md). */
class SyncController
{
    public function __construct(private Access $access, private SyncService $sync) {}

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'uuid'], 'name' => ['nullable', 'string', 'max:80']]);
        $branch = Branch::query()->findOrFail($data['branch_id']);
        $this->access->authorizeBranch($request->user(), 'pos.offline', $branch);

        $device = SyncDevice::create([
            'business_id' => $branch->business_id, 'branch_id' => $branch->id, 'user_id' => $request->user()->id,
            'name' => $data['name'] ?? 'Web POS', 'status' => 'active',
        ]);
        Audit::created($device, $branch->id);

        return ApiResponse::ok(['device_id' => $device->id, 'branch_id' => $branch->id, 'name' => $device->name], 'Device registered', 201);
    }

    public function revoke(Request $request, string $device): JsonResponse
    {
        $model = SyncDevice::query()->findOrFail($device);
        $branch = Branch::query()->findOrFail($model->branch_id);
        if ($model->user_id !== $request->user()->id) {
            $this->access->authorizeBranch($request->user(), 'sync.conflicts.manage', $branch);
        }
        if ($model->status !== 'revoked') {
            $model->fill(['status' => 'revoked', 'revoked_by' => $request->user()->id, 'revoked_at' => now()])->save();
            Audit::record('revoked', $model, ['status' => 'active'], ['status' => 'revoked'], $branch->id);
        }

        return ApiResponse::ok(['device_id' => $model->id, 'status' => 'revoked'], 'Device revoked');
    }

    /** An active device the user may sync from, or 403 for the whole request (§8.3 "user access revoked"). */
    private function device(Request $request, string $id, bool $lock = false): array
    {
        $device = SyncDevice::query()->when($lock, fn ($q) => $q->lockForUpdate())->find($id);
        if (! $device) {
            throw new AuthorizationException('Unknown sync device.');
        }
        $branch = Branch::query()->findOrFail($device->branch_id);
        if ($device->status !== 'active') {
            throw new AuthorizationException('This device has been revoked.');
        }
        // A device belongs to the user who registered it (docs/decisions.md "Offline sync"); a shared till re-registers per login.
        if ($device->user_id !== $request->user()->id) {
            throw new RuleViolation('device_not_owned', 'This device is registered to another user. Register it again after signing in.', 403);
        }
        $this->access->authorizeBranch($request->user(), 'pos.offline', $branch);

        return [$device, $branch];
    }

    /**
     * Branch reference data for offline use. Always a full snapshot in this release; `cursor` is the server time
     * of the snapshot so a later release can send deltas without changing the contract.
     */
    public function pull(Request $request, BranchMenuController $menus): JsonResponse
    {
        $data = $request->validate(['device_id' => ['required', 'uuid'], 'cursor' => ['nullable', 'string', 'max:100']]);
        [$device, $branch] = $this->device($request, $data['device_id']);

        $menu = $menus->show(new Request(['available_only' => 1])->setUserResolver(fn () => $request->user()), $branch)->getData(true)['data'];
        $tables = DiningTable::query()->where('branch_id', $branch->id)->whereNull('archived_at')->orderBy('code')
            ->get(['id', 'floor_id', 'code', 'seats', 'status']);

        $device->forceFill(['last_sync_at' => now()])->save();

        return ApiResponse::ok([
            'branch_id' => $branch->id, 'device_id' => $device->id, 'full' => true, 'cursor' => now()->toIso8601ZuluString('microsecond'),
            'menu' => $menu,
            'tax_profiles' => $branch->taxProfiles()->where('is_active', true)->orderBy('tax_name')->get()
                ->map(fn (TaxProfile $t) => self::presentTax($t))->all(),
            'tables' => $tables,
            'payment_methods' => ['cash'],
            'cashier_limits' => ['discount_approval_percent' => (float) config('rms.pos.discount_approval_percent', 10)],
            'currency' => $branch->currency ?: config('rms.default_currency'),
            'timezone' => $branch->timezone ?: config('rms.default_timezone'),
        ]);
    }

    public function push(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'uuid'],
            'events' => ['required', 'array', 'min:1', 'max:100'],
            'events.*.event_uuid' => ['required', 'uuid', 'distinct'],
            'events.*.event_type' => ['required', 'string', 'max:40'],
            'events.*.user_id' => ['nullable', 'uuid'],
            'events.*.occurred_at' => ['nullable', 'date'],
            'events.*.payload' => ['present', 'array'],
        ]);

        // The device row lock serialises pushes from one device; events run in the order sent.
        $results = PosService::db()->transaction(function () use ($request, $data) {
            [$device, $branch] = $this->device($request, $data['device_id'], true);
            $results = [];
            foreach ($data['events'] as $event) {
                $results[] = $this->sync->apply($device, $branch, $request->user(), $event);
            }
            $device->forceFill(['last_sync_at' => now(), 'sync_version' => $device->sync_version + 1])->save();

            return $results;
        });

        return ApiResponse::ok(['results' => $results, 'cursor' => now()->toIso8601ZuluString('microsecond')], 'Sync processed');
    }

    public function conflicts(Request $request): JsonResponse
    {
        $f = $request->validate(['branch_id' => ['nullable', 'uuid'], 'status' => ['nullable', Rule::in(['open', 'accepted', 'voided', 'all'])]]);
        $branches = $this->access->branchIds($request->user(), 'sync.conflicts.manage');
        if ($f['branch_id'] ?? null) {
            $branches = array_values(array_intersect($branches, [$f['branch_id']]));
        }
        $status = $f['status'] ?? 'all';

        $rows = SyncConflict::query()->whereIn('branch_id', $branches)->with(['device', 'event'])
            ->when($status !== 'all', fn ($q) => $q->where('resolution_status', $status))
            ->orderByRaw("resolution_status = 'open' desc")->orderByDesc('created_at')->limit(200)->get();

        return ApiResponse::ok($rows->map(fn (SyncConflict $c) => self::present($c))->all());
    }

    public function resolve(Request $request, string $conflict): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['accept', 'void'])]]);

        $model = PosService::db()->transaction(function () use ($request, $conflict, $data) {
            $model = SyncConflict::query()->lockForUpdate()->findOrFail($conflict);
            $this->access->authorizeBranch($request->user(), 'sync.conflicts.manage', Branch::query()->findOrFail($model->branch_id));
            $this->sync->resolve($model, $data['action'], $request->user());

            return $model;
        });

        return ApiResponse::ok(self::present($model->refresh()->load(['device', 'event'])), 'Conflict resolved');
    }

    /**
     * M7 "Dismiss" (docs/m7-spec.md): hides a rejected event from the device review list. Never touches orders, payments or stock.
     * The user who pushed it may dismiss it; sync.conflicts.manage holders any event in their branch. Others get 404.
     */
    public function dismiss(Request $request, string $event_uuid): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'min:3', 'max:255']]);
        $user = $request->user();

        $model = PosService::db()->transaction(function () use ($event_uuid, $data, $user) {
            $model = SyncEvent::query()->where('event_uuid', $event_uuid)->lockForUpdate()->first();
            $branch = $model ? Branch::query()->find($model->branch_id) : null;
            $manager = $branch && $this->access->allows($user, 'sync.conflicts.manage', $branch->business_id, $branch->id);
            $own = $branch && $model->processed_by === $user->id && $this->access->allows($user, 'pos.offline', $branch->business_id, $branch->id);
            if (! $own && ! $manager) {
                throw (new ModelNotFoundException)->setModel(SyncEvent::class);
            }
            if ($model->dismissed_at) {
                return $model;
            }
            if ($model->status !== 'rejected') {
                throw new RuleViolation('event_not_dismissable', 'Only rejected events can be dismissed.', 409);
            }
            if ($model->event_type === 'payment.cash' && ! ($data['reason'] ?? null)) {
                throw new RuleViolation('reason_required', 'Give a reason: this cash payment was not recorded.', 422);
            }
            $model->forceFill(['dismissed_at' => now(), 'dismissed_by' => $user->id, 'dismiss_reason' => $data['reason'] ?? null])->save();
            Audit::record('sync.event_dismissed', $model, ['dismissed_at' => null],
                ['event_uuid' => $model->event_uuid, 'event_type' => $model->event_type, 'reason' => $model->dismiss_reason], $branch->id);

            return $model;
        });

        return ApiResponse::ok(['event_uuid' => $model->event_uuid, 'status' => $model->status, 'dismissed_at' => $model->dismissed_at?->toIso8601String(),
            'dismissed_by' => $model->dismissed_by, 'dismiss_reason' => $model->dismiss_reason], 'Event dismissed');
    }

    /** The tax profile fields a device needs to price offline; no timestamps or internal columns. */
    public static function presentTax(TaxProfile $t): array
    {
        return [
            'id' => $t->id, 'tax_name' => $t->tax_name, 'rate' => $t->rate, 'tax_type' => $t->tax_type,
            'is_inclusive' => $t->is_inclusive, 'is_active' => $t->is_active,
        ];
    }

    public static function present(SyncConflict $c): array
    {
        return [
            'id' => $c->id, 'branch_id' => $c->branch_id, 'order_id' => $c->order_id,
            'conflict_type' => $c->conflict_type, 'resolution_status' => $c->resolution_status,
            'device' => $c->device ? ['id' => $c->device->id, 'name' => $c->device->name] : null,
            'event_type' => $c->event?->event_type, 'event_uuid' => $c->event?->event_uuid,
            'server_version' => $c->server_version, 'client_version' => $c->client_version,
            'resolved_by' => $c->resolved_by, 'resolved_at' => $c->resolved_at?->toIso8601String(),
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }
}
