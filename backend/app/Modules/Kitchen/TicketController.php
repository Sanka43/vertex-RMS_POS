<?php

namespace App\Modules\Kitchen;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Pos\Idempotency;
use App\Modules\Pos\Order;
use App\Modules\Pos\PosService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Send to kitchen (§5.2) and the KDS ticket routes (§5.3). */
class TicketController
{
    public function __construct(private Access $access, private PosService $pos, private KitchenService $kitchen,
        private KitchenPresenter $present, private Idempotency $idempotency) {}

    public function send(Request $request, Branch $branch, string $order): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kds.send', $branch);
        $data = $request->validate(['version' => ['required', 'integer'], 'priority' => ['sometimes', Rule::in(['normal', 'rush'])],
            'hold' => ['sometimes', 'boolean']]);

        return $this->idempotency->run($request, 'kitchen.send:'.$branch->id, function () use ($request, $branch, $order, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $this->pos->requireStatus($model, ['open', 'billed'], 'order_not_sendable', 'Only open or billed orders can be sent to the kitchen.');
            $this->pos->requireNotHeld($model);
            $sent = $this->kitchen->send($branch, $model, $request->user(), $data['priority'] ?? 'normal', (bool) ($data['hold'] ?? false))
                ?? throw new RuleViolation('nothing_to_send', 'There are no new lines to send to the kitchen.');
            $model->version++;
            $model->save(); // the batch audit row is written by KitchenService::send

            $stations = $sent['tickets']->mapWithKeys(fn ($t) => [$t->id => $t->station->name]);
            $byLine = $sent['tickets']->flatMap(fn ($t) => $t->items()->pluck('order_line_id')->mapWithKeys(fn ($id) => [$id => $t->station->name]));

            return ApiResponse::ok([
                'send_batch_id' => $sent['send_batch_id'], 'ticket_number' => $sent['ticket_number'], 'order_version' => $model->version,
                'tickets' => $sent['tickets']->map(fn ($t) => ['id' => $t->id, 'station_id' => $t->station_id, 'station_name' => $stations[$t->id], 'status' => $t->status,
                    'item_count' => $t->items()->count()])->values()->all(),
                'lines' => $sent['lines']->map(fn ($l) => ['id' => $l->id, 'kitchen_status' => $l->kitchen_status, 'station_name' => $byLine[$l->id] ?? null])->values()->all(),
            ], 'Sent to kitchen', 201);
        });
    }

    public function index(Request $request, Branch $branch): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kds.view', $branch);
        $serverTime = now();
        $f = $request->validate([
            'station_id' => ['nullable', 'uuid'], 'order_id' => ['nullable', 'uuid'], 'status' => ['nullable', 'string', 'max:100'],
            'updated_since' => ['nullable', 'date'], 'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $statuses = array_values(array_filter(explode(',', $f['status'] ?? '')));
        if (array_diff($statuses, KitchenTicket::STATUSES)) {
            throw ValidationException::withMessages(['status' => 'The selected status is invalid.']);
        }
        $since = isset($f['updated_since']) ? Carbon::parse($f['updated_since']) : null;

        $page = KitchenTicket::query()->where('branch_id', $branch->id)->with(['items', 'station'])
            ->when($f['station_id'] ?? null, fn ($q, $s) => $q->where('station_id', $s))
            ->when($f['order_id'] ?? null, fn ($q, $o) => $q->where('order_id', $o))
            // D12: polling sees every change since the last call, whatever the status; otherwise today's active tickets.
            ->when($since, fn ($q) => $q->where('updated_at', '>=', $since),
                fn ($q) => $q->where('business_date', $this->pos->businessDate($branch))->whereIn('status', $statuses ?: KitchenTicket::ACTIVE))
            ->when($since && $statuses, fn ($q) => $q->whereIn('status', $statuses))
            ->orderByRaw("CASE WHEN priority = 'rush' THEN 0 ELSE 1 END")->orderBy('received_at')->orderBy('id')->paginate(50);

        return ApiResponse::ok(collect($page->items())->map(fn ($t) => $this->present->ticket($t))->all(), meta: [
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'server_time' => $serverTime->format('Y-m-d\TH:i:s.uP'),
        ]);
    }

    public function show(Request $request, Branch $branch, string $ticket): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kds.view', $branch);

        return ApiResponse::ok($this->present->ticket($this->find($branch, $ticket)->load('items', 'station')));
    }

    public function bump(Request $request, Branch $branch, string $ticket): JsonResponse
    {
        return $this->ticketStep($request, $branch, $ticket, 1);
    }

    public function recall(Request $request, Branch $branch, string $ticket): JsonResponse
    {
        return $this->ticketStep($request, $branch, $ticket, -1);
    }

    public function bumpItem(Request $request, Branch $branch, string $item): JsonResponse
    {
        return $this->itemStep($request, $branch, $item, 1);
    }

    public function recallItem(Request $request, Branch $branch, string $item): JsonResponse
    {
        return $this->itemStep($request, $branch, $item, -1);
    }

    public function priority(Request $request, Branch $branch, string $ticket): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kds.update', $branch);
        $data = $request->validate(['priority' => ['required', Rule::in(['normal', 'rush'])]]);

        $model = PosService::db()->transaction(function () use ($request, $branch, $ticket, $data) {
            $model = $this->find($branch, $ticket, lock: true);
            if ($model->priority !== $data['priority']) {
                $model->priority = $data['priority'];
                $this->kitchen->event($model, null, $data['priority'] === 'rush' ? 'rush_on' : 'rush_off', null, null, $request->user());
                $this->kitchen->sync($branch, $model, priorityChanged: true);
            }

            return $model;
        });

        return ApiResponse::ok($this->present->ticket($model->refresh()->load('items', 'station')), 'Priority saved');
    }

    /** c4: release a held ticket to the board (kds.send). */
    public function fire(Request $request, Branch $branch, string $ticket): JsonResponse
    {
        return $this->holdOrFire($request, $branch, $ticket, 'kds.send', fn ($m) => $this->kitchen->fire($branch, $m, $request->user()), 'Fired');
    }

    /** c4: put a not-started ticket back on hold (kds.update). */
    public function hold(Request $request, Branch $branch, string $ticket): JsonResponse
    {
        return $this->holdOrFire($request, $branch, $ticket, 'kds.update', fn ($m) => $this->kitchen->hold($branch, $m, $request->user()), 'Held');
    }

    /** c4: count a KOT print; a count above 1 means the slip prints "REPRINT". */
    public function kotPrinted(Request $request, Branch $branch, string $ticket): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kds.view', $branch);
        $model = PosService::db()->transaction(function () use ($branch, $ticket) {
            $model = KitchenTicket::query()->where('branch_id', $branch->id)->lockForUpdate()->findOrFail($ticket);
            $model->increment('kot_print_count');
            Audit::record('kitchen_ticket.kot_printed', $model, null, ['count' => $model->kot_print_count], $branch->id);

            return $model;
        });

        return ApiResponse::ok($this->present->ticket($model->refresh()->load('items', 'station')), 'KOT printed');
    }

    private function holdOrFire(Request $request, Branch $branch, string $ticket, string $permission, \Closure $action, string $message): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), $permission, $branch);
        $model = PosService::db()->transaction(function () use ($branch, $ticket, $action) {
            $model = $this->find($branch, $ticket, lock: true);
            $action($model);

            return $model;
        });

        return ApiResponse::ok($this->present->ticket($model->refresh()->load('items', 'station')), $message);
    }

    /** D5: whole ticket. Bump moves the items at the lowest live status; recall the ones at the highest. */
    private function ticketStep(Request $request, Branch $branch, string $ticket, int $dir): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kds.update', $branch);

        $model = PosService::db()->transaction(function () use ($request, $branch, $ticket, $dir) {
            $model = $this->find($branch, $ticket, lock: true);
            $live = $model->items()->where('status', '!=', 'cancelled')->get();
            if ($live->isEmpty()) {
                throw new RuleViolation('invalid_kitchen_transition', 'Every item on this ticket was cancelled.');
            }
            $rank = fn ($i) => array_search($i->status, KitchenTicketItem::FLOW, true);
            $target = $dir > 0 ? $live->min($rank) : $live->max($rank);
            foreach ($live->filter(fn ($i) => $rank($i) === $target) as $item) {
                $this->kitchen->step($branch, $model, $item, $dir, $request->user());
            }
            $this->kitchen->sync($branch, $model);

            return $model;
        });

        return ApiResponse::ok($this->present->ticket($model->refresh()->load('items', 'station')), $dir > 0 ? 'Bumped' : 'Recalled');
    }

    /** D15: lock the ticket, then compare the client's from_status. */
    private function itemStep(Request $request, Branch $branch, string $item, int $dir): JsonResponse
    {
        $this->access->authorizeBranch($request->user(), 'kds.update', $branch);
        $data = $request->validate(['from_status' => ['required', Rule::in(KitchenTicketItem::FLOW)]]);
        $ticketId = KitchenTicketItem::query()->whereKey($item)
            ->whereHas('ticket', fn ($q) => $q->where('branch_id', $branch->id))->value('ticket_id') ?? abort(404);

        $model = PosService::db()->transaction(function () use ($request, $branch, $item, $ticketId, $dir, $data) {
            $model = $this->find($branch, $ticketId, lock: true);
            $row = $model->items()->findOrFail($item);
            if ($row->status !== $data['from_status']) {
                throw new RuleViolation('kitchen_status_conflict', "This item is now {$row->status}. Reload and try again.", 409);
            }
            $this->kitchen->step($branch, $model, $row, $dir, $request->user());
            $this->kitchen->sync($branch, $model);

            return $model;
        });

        return ApiResponse::ok($this->present->ticket($model->refresh()->load('items', 'station')), $dir > 0 ? 'Bumped' : 'Recalled');
    }

    /**
     * Writers lock the order before the ticket, the same order as send / void line / cancel order
     * (order, ticket, line). Locking the ticket first deadlocks with a concurrent line void.
     */
    private function find(Branch $branch, string $id, bool $lock = false): KitchenTicket
    {
        if ($lock) {
            $orderId = KitchenTicket::query()->where('branch_id', $branch->id)->whereKey($id)->value('order_id') ?? abort(404);
            Order::query()->whereKey($orderId)->lockForUpdate()->first();
        }

        return KitchenTicket::query()->where('branch_id', $branch->id)->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
    }
}
