<?php

namespace App\Modules\Inventory;

use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Pos\Idempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * M11d inventory+ API (docs/m11-spec.md slice d): transfers, production, expiring batches, theoretical vs actual usage,
 * movement report. Branch scope via Access::authorizeBranch on {branch}; receiving a transfer needs inventory.transfer on the
 * destination branch, sending and cancelling on the source.
 */
class StockFlowController
{
    private const QTY = ['numeric', 'decimal:0,3', 'gt:0', 'max:99999999999'];

    public function __construct(private Access $access, private StockFlowService $flow, private Idempotency $idempotency) {}

    private static function db()
    {
        return InventoryService::db();
    }

    private function branch(Request $request, string $code, string $id): Branch
    {
        $branch = Branch::query()->findOrFail($id);
        $this->access->authorizeBranch($request->user(), $code, $branch);

        return $branch;
    }

    private function itemRules(): array
    {
        return ['items' => ['required', 'array', 'min:1', 'max:200'], 'items.*.inventory_item_id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity' => ['required', ...self::QTY], 'items.*.unit_id' => ['nullable', 'uuid']];
    }

    private function locationOf(Branch $b, Request $request): ?string
    {
        $id = $request->validate(['location_id' => ['nullable', 'uuid']])['location_id'] ?? null;

        return $id === null ? null : InventoryService::location($b, $id);
    }

    // ---- Transfers ----

    public function transfers(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view', $branch);
        $f = $request->validate(['direction' => ['nullable', Rule::in(['in', 'out'])], 'status' => ['nullable', Rule::in(['in_transit', 'received', 'cancelled'])],
            'per_page' => ['nullable', 'integer', 'between:1,100']]);
        $page = StockTransfer::query()
            ->when(($f['direction'] ?? null) === 'in', fn ($q) => $q->where('to_branch_id', $b->id)->where('from_branch_id', '<>', $b->id))
            ->when(($f['direction'] ?? null) === 'out', fn ($q) => $q->where('from_branch_id', $b->id))
            ->when(! isset($f['direction']), fn ($q) => $q->where(fn ($w) => $w->where('from_branch_id', $b->id)->orWhere('to_branch_id', $b->id)))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($f['per_page'] ?? 25);

        return ApiResponse::ok(collect($page->items())->map(fn ($t) => $this->presentTransfer($t, false))->all(), 'OK', 200,
            ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function showTransfer(Request $request, string $branch, string $transfer): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view', $branch);
        $t = StockTransfer::query()->where(fn ($q) => $q->where('from_branch_id', $b->id)->orWhere('to_branch_id', $b->id))->find($transfer)
            ?? throw new RuleViolation('transfer_not_found', 'Transfer not found.', 404);

        return ApiResponse::ok($this->presentTransfer($t));
    }

    /** Send stock from a store of {branch}: to another store of the same branch (posted at once) or to another branch (in transit). */
    public function storeTransfer(Request $request, string $branch): JsonResponse
    {
        $from = $this->branch($request, 'inventory.transfer', $branch);
        $data = $request->validate($this->itemRules() + ['from_location_id' => ['nullable', 'uuid'], 'to_branch_id' => ['nullable', 'uuid'],
            'to_location_id' => ['nullable', 'uuid'], 'note' => ['nullable', 'string', 'max:255']]);
        $to = $from;
        if (($data['to_branch_id'] ?? $from->id) !== $from->id) {
            $to = Branch::query()->where('business_id', $from->business_id)->find($data['to_branch_id']);
            if (! $to || $to->status !== 'active') {
                throw new RuleViolation('transfer_branch_invalid', 'Choose an active branch of this business to transfer to.', 422);
            }
        } elseif (empty($data['to_location_id'])) {
            throw new RuleViolation('transfer_same_store', 'Choose a different store to transfer to.', 422);
        }

        return $this->idempotency->run($request, 'inventory.transfer:'.$from->id, function () use ($request, $from, $to, $data) {
            $t = $this->flow->transfer($from, InventoryService::location($from, $data['from_location_id'] ?? null), $to,
                InventoryService::location($to, $data['to_location_id'] ?? null), $data['note'] ?? null, $data['items'], $request->user()->id);

            return ApiResponse::ok($this->presentTransfer($t->fresh()), $t->status === 'received' ? 'Stock moved' : 'Transfer sent', 201);
        });
    }

    public function receiveTransfer(Request $request, string $branch, string $transfer): JsonResponse
    {
        $b = $this->branch($request, 'inventory.transfer', $branch);
        $t = self::db()->transaction(fn () => $this->flow->receiveTransfer($b, StockFlowService::lockTransfer($b, $transfer), $request->user()->id));

        return ApiResponse::ok($this->presentTransfer($t->fresh()), 'Transfer received');
    }

    public function cancelTransfer(Request $request, string $branch, string $transfer): JsonResponse
    {
        $b = $this->branch($request, 'inventory.transfer', $branch);
        $t = self::db()->transaction(fn () => $this->flow->cancelTransfer($b, StockFlowService::lockTransfer($b, $transfer), $request->user()->id));

        return ApiResponse::ok($this->presentTransfer($t->fresh()), 'Transfer cancelled');
    }

    private function presentTransfer(StockTransfer $t, bool $lines = true): array
    {
        $names = self::db()->table('branches')->whereIn('id', [$t->from_branch_id, $t->to_branch_id])->pluck('name', 'id');
        $stores = self::db()->table('inventory_locations')->whereIn('id', [$t->from_location_id, $t->to_location_id])->pluck('name', 'id');
        $out = $t->only(['id', 'transfer_number', 'status', 'note', 'total_cost', 'from_branch_id', 'from_location_id', 'to_branch_id', 'to_location_id',
            'created_by', 'received_by', 'cancelled_by']) + [
                'from_branch_name' => $names[$t->from_branch_id] ?? null, 'to_branch_name' => $names[$t->to_branch_id] ?? null,
                'from_location_name' => $stores[$t->from_location_id] ?? null, 'to_location_name' => $stores[$t->to_location_id] ?? null,
                'is_internal' => $t->from_branch_id === $t->to_branch_id, 'created_at' => $t->created_at?->toIso8601String(),
                'received_at' => $t->received_at?->toIso8601String(), 'cancelled_at' => $t->cancelled_at?->toIso8601String()];
        if ($lines) {
            $out['items'] = self::db()->table('stock_transfer_items as l')->join('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')
                ->join('units_of_measure as u', 'u.id', '=', 'l.unit_id')->where('l.stock_transfer_id', $t->id)->orderBy('i.name')
                ->get(['l.id', 'l.inventory_item_id', 'i.name', 'l.quantity', 'l.unit_id', 'u.abbreviation as unit', 'l.base_quantity', 'l.base_unit_cost'])
                ->map(fn ($r) => (array) $r)->all();
        }

        return $out;
    }

    // ---- Production ----

    public function production(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view', $branch);
        $page = ProductionRecord::query()->where('branch_id', $b->id)->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($request->validate(['per_page' => ['nullable', 'integer', 'between:1,100']])['per_page'] ?? 25);

        return ApiResponse::ok(collect($page->items())->map(fn ($p) => $this->presentProduction($p, false))->all(), 'OK', 200,
            ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function showProduction(Request $request, string $branch, string $record): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view', $branch);

        return ApiResponse::ok($this->presentProduction(ProductionRecord::query()->where('branch_id', $b->id)->find($record)
            ?? throw new RuleViolation('production_not_found', 'Production record not found.', 404)));
    }

    /** Record production of a prep recipe: recipe_id is a version id or a family id (its active version); quantity in the output item's base unit. */
    public function storeProduction(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.production', $branch);
        $data = $request->validate(['recipe_id' => ['required', 'uuid'], 'quantity' => ['required', ...self::QTY], 'location_id' => ['nullable', 'uuid'],
            'note' => ['nullable', 'string', 'max:255']]);

        return $this->idempotency->run($request, 'inventory.production:'.$b->id, function () use ($request, $b, $data) {
            $recipe = self::db()->table('recipes')->where('business_id', $b->business_id)->where('id', $data['recipe_id'])->first()
                ?? self::db()->table('recipes')->where('business_id', $b->business_id)->where('family_id', $data['recipe_id'])->where('status', 'active')->first()
                ?? throw new RuleViolation('recipe_not_found', 'Recipe not found.', 404);
            $rec = $this->flow->produce($b, InventoryService::location($b, $data['location_id'] ?? null), $recipe, InventoryService::qty($data['quantity']),
                $data['note'] ?? null, $request->user()->id);

            return ApiResponse::ok($this->presentProduction($rec), 'Production recorded', 201);
        });
    }

    private function presentProduction(ProductionRecord $p, bool $lines = true): array
    {
        $out = $p->only(['id', 'branch_id', 'location_id', 'production_number', 'recipe_id', 'output_item_id', 'output_quantity', 'total_cost', 'output_unit_cost', 'note', 'created_by'])
            + ['recipe_name' => self::db()->table('recipes')->where('id', $p->recipe_id)->value('name'),
                'output_item_name' => self::db()->table('inventory_items')->where('id', $p->output_item_id)->value('name'), 'created_at' => $p->created_at?->toIso8601String()];
        if ($lines) {
            $out['inputs'] = self::db()->table('production_record_inputs as l')->join('inventory_items as i', 'i.id', '=', 'l.inventory_item_id')
                ->join('units_of_measure as u', 'u.id', '=', 'i.base_unit_id')->where('l.production_record_id', $p->id)->orderBy('i.name')
                ->get(['l.inventory_item_id', 'i.name', 'u.abbreviation as unit', 'l.base_quantity', 'l.base_unit_cost', 'l.line_cost'])->map(fn ($r) => (array) $r)->all();
        }

        return $out;
    }

    // ---- Reports ----

    public function expiring(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view', $branch);
        $days = (int) ($request->validate(['days' => ['nullable', 'integer', 'between:0,365']])['days'] ?? 30);

        return ApiResponse::ok($this->flow->expiring($b, $this->locationOf($b, $request) ?? InventoryService::defaultLocationId($b->business_id, $b->id), $days));
    }

    private function range(Request $request, Branch $b): array
    {
        $f = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);
        [$start, $end] = StockFlowService::range($f['from'] ?? null, $f['to'] ?? null, $b->timezone ?: config('app.timezone'));
        if ($start->diffInDays($end) > 366) {
            throw new RuleViolation('range_too_long', 'Choose a date range of at most one year.', 422);
        }

        return [$start, $end];
    }

    public function usageVariance(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view', $branch);
        [$start, $end] = $this->range($request, $b);

        return ApiResponse::ok($this->flow->usageVariance($b, $this->locationOf($b, $request), $start, $end)
            + ['from' => $start->toDateString(), 'to' => $end->copy()->subDay()->toDateString()]);
    }

    public function movementReport(Request $request, string $branch): JsonResponse
    {
        $b = $this->branch($request, 'inventory.view', $branch);
        [$start, $end] = $this->range($request, $b);

        return ApiResponse::ok($this->flow->movementReport($b, $this->locationOf($b, $request), $start, $end)
            + ['from' => $start->toDateString(), 'to' => $end->copy()->subDay()->toDateString()]);
    }
}
