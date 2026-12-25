<?php

namespace App\Modules\Tables;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Menu\MenuScope;
use App\Modules\Pos\OrderActions;
use App\Modules\Reservations\Reservation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TableController
{
    public function __construct(private Access $access) {}

    public function index(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'tables.view', $branch);
        $filters = $request->validate(['floor_id' => ['nullable', 'uuid'], 'status' => ['nullable', Rule::in(DiningTable::STATUSES)]]);

        $page = DiningTable::query()->where('branch_id', $branch->id)->with('floor:id,name')
            ->unless($request->boolean('include_archived') && $this->access->allows($request->user(), 'tables.manage', $branch->business_id, $branch->id), fn ($q) => $q->whereNull('archived_at'))
            ->when($filters['floor_id'] ?? null, fn ($q, $id) => $q->where('floor_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderBy('sort_order')->orderBy('code')
            ->paginate(50);

        // M13a decision 3: the next pending/confirmed reservation within 2h for floor tiles, only to reservation viewers.
        $next = $this->access->allows($request->user(), 'reservations.view', $branch->business_id, $branch->id)
            ? Reservation::query()->whereIn('table_id', array_map(fn ($t) => $t->id, $page->items()))->whereIn('status', ['pending', 'confirmed'])
                ->where('starts_at', '>=', now()->subMinutes(30))->where('starts_at', '<=', now()->addHours(2))
                ->orderBy('starts_at')->get(['id', 'table_id', 'starts_at', 'guest_name'])->unique('table_id')->keyBy('table_id')
            : collect();
        $items = array_map(fn (DiningTable $t) => $t->toArray() + ['next_reservation' => ($r = $next[$t->id] ?? null)
            ? ['id' => $r->id, 'starts_at' => $r->starts_at->toIso8601String(), 'guest_name' => $r->guest_name] : null], $page->items());

        return ApiResponse::ok($items, meta: MenuScope::pageMeta($page));
    }

    public function store(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'tables.manage', $branch);
        $data = $this->validated($request, $branch, null);
        $this->assertFloorOpen($data['floor_id']);

        $table = DB::connection('tenant')->transaction(function () use ($branch, $data) {
            $table = DiningTable::create($data + ['branch_id' => $branch->id]);
            Audit::created($table, $branch->id);

            return $table;
        });

        return ApiResponse::ok($this->present($table), 'Table created', 201);
    }

    public function update(Request $request, Branch $branch, string $table): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'tables.manage', $branch);
        $table = $this->find($branch, $table);
        $data = $this->validated($request, $branch, $table);

        if (isset($data['floor_id']) && $data['floor_id'] !== $table->floor_id) {
            $this->assertFloorOpen($data['floor_id']);
        }

        $table->fill($data);
        Audit::saveWithTrail($table, $branch->id);

        return ApiResponse::ok($this->present($table), 'Table updated');
    }

    public function status(Request $request, Branch $branch, string $table): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'tables.manage', $branch);
        $table = $this->find($branch, $table);
        $data = $request->validate(['status' => ['required', Rule::in(DiningTable::STATUSES)]]);

        if ($table->archived_at !== null) {
            throw new RuleViolation('parent_archived', 'The table is archived.');
        }

        $table->status = $data['status'];
        Audit::saveWithTrail($table, $branch->id);

        return ApiResponse::ok($this->present($table), 'Table updated');
    }

    public function archive(Request $request, Branch $branch, string $table): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'tables.manage', $branch);
        $table = $this->find($branch, $table);

        if (! in_array($table->status, ['available', 'out_of_service'], true)) {
            throw new RuleViolation('table_in_use', 'Only available or out-of-service tables can be archived.');
        }

        $table->archived_at ??= now();
        Audit::saveWithTrail($table, $branch->id);

        return ApiResponse::ok($this->present($table), 'Table archived');
    }

    public function restore(Request $request, Branch $branch, string $table): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'tables.manage', $branch);
        $table = $this->find($branch, $table);
        $this->assertFloorOpen($table->floor_id);
        $table->archived_at = null;
        Audit::saveWithTrail($table, $branch->id);

        return ApiResponse::ok($this->present($table), 'Table restored');
    }

    private function find(Branch $branch, string $id): DiningTable
    {
        return DiningTable::query()->where('branch_id', $branch->id)->findOrFail($id);
    }

    private function present(DiningTable $table): DiningTable
    {
        return $table->refresh()->load('floor:id,name');
    }

    private function assertFloorOpen(string $floorId): void
    {
        if (Floor::query()->whereKey($floorId)->whereNotNull('archived_at')->exists()) {
            throw new RuleViolation('parent_archived', 'The floor is archived.');
        }
    }

    private function validated(Request $request, Branch $branch, ?DiningTable $table): array
    {
        if ($request->has('code') && is_string($request->input('code'))) {
            $request->merge(['code' => Str::upper($request->input('code'))]);
        }
        $required = $table ? 'sometimes' : 'required';

        $data = $request->validate([
            // Another branch's floor is "invalid" (422), never 403/404.
            'floor_id' => [$required, 'uuid', Rule::exists('tenant.floors', 'id')->where('branch_id', $branch->id)],
            'code' => [$required, 'alpha_dash', 'max:20', Rule::unique('tenant.dining_tables', 'code')->where('branch_id', $branch->id)->ignore($table?->id)],
            'seats' => [$required, 'integer', 'between:1,50'],
            'sort_order' => ['sometimes', 'integer', 'between:0,9999'],
            // M10c: default waiter for new dine-in orders on this table; checked against the branch in update/store.
            'assigned_user_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        if ($data['assigned_user_id'] ?? null) {
            app(OrderActions::class)->assignee($branch, $data['assigned_user_id'], 'assigned_user_id');
        }

        return $data;
    }
}
