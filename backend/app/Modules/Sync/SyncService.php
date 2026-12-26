<?php

namespace App\Modules\Sync;

use App\Core\Audit\Audit;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Integrations\Notifier;
use App\Modules\Kitchen\KitchenService;
use App\Modules\Pos\Bill;
use App\Modules\Pos\Money;
use App\Modules\Pos\Order;
use App\Modules\Pos\OrderActions;
use App\Modules\Pos\OrderController;
use App\Modules\Pos\OrderLine;
use App\Modules\Pos\PosService;
use App\Modules\Pos\ShiftService;
use App\Modules\Users\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Applies pushed offline events (spec §8.2/§8.3, docs/m6-spec.md) through the same POS code the online API uses.
 * Each event commits on its own, so one failure never rolls back the events before it.
 */
class SyncService
{
    public const TYPES = ['order.created', 'order.item_added', 'order.item_voided', 'order.sent', 'order.held', 'order.resumed', 'payment.cash'];

    public function __construct(private PosService $pos, private OrderActions $actions, private KitchenService $kitchen, private ShiftService $shifts) {}

    public static function hash(string $type, array $payload): string
    {
        $sort = function ($v) use (&$sort) {
            if (! is_array($v)) {
                return $v;
            }
            if (! array_is_list($v)) {
                ksort($v);
            }

            return array_map($sort, $v);
        };

        return hash('sha256', json_encode([$type, $sort($payload)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @return array per-event result {event_uuid, status, server_id?, error_code?, conflict?} */
    public function apply(SyncDevice $device, Branch $branch, User $user, array $event): array
    {
        $uuid = $event['event_uuid'];
        $payload = $event['payload'] ?? [];
        $hash = self::hash($event['event_type'], $payload);

        if ($known = SyncEvent::query()->where('event_uuid', $uuid)->first()) {
            return $this->replay($known, $hash, $device);
        }

        try {
            return PosService::db()->transaction(fn () => $this->handle($device, $branch, $user, $event, $hash));
        } catch (UniqueConstraintViolationException) {
            // Another push stored the same event_uuid first.
            return $this->replay(SyncEvent::query()->where('event_uuid', $uuid)->firstOrFail(), $hash, $device);
        } catch (RuleViolation $e) {
            return $this->reject($device, $user, $event, $hash, $e->errorCode, $e->getMessage());
        } catch (ValidationException $e) {
            return $this->reject($device, $user, $event, $hash, 'validation_failed', collect($e->errors())->flatten()->first() ?? $e->getMessage());
        } catch (AuthorizationException) {
            return $this->reject($device, $user, $event, $hash, 'forbidden', 'You do not have permission for this action.');
        } catch (ModelNotFoundException) {
            return $this->reject($device, $user, $event, $hash, 'not_found', 'A record this event refers to was not found.');
        }
    }

    private function replay(SyncEvent $known, string $hash, SyncDevice $device): array
    {
        if ($known->request_hash !== $hash || $known->device_id !== $device->id) {
            return ['event_uuid' => $known->event_uuid, 'status' => 'rejected', 'error_code' => 'idempotency_mismatch',
                'message' => 'This event id was already used for a different event.'];
        }

        return ['status' => 'duplicate', 'original_status' => $known->status] + $this->resultOf($known);
    }

    private function resultOf(SyncEvent $e): array
    {
        $r = $e->result ?? [];

        return ['event_uuid' => $e->event_uuid, 'status' => $e->status, 'server_id' => $e->entity_id, 'error_code' => $e->error_code,
            'message' => $r['message'] ?? null, 'conflict' => $r['conflict'] ?? null];
    }

    private function reject(SyncDevice $device, User $user, array $event, string $hash, string $code, string $message): array
    {
        $row = $this->store($device, $user, $event, $hash, 'rejected', ['message' => $message, 'applied' => false], $code);

        return $this->resultOf($row);
    }

    private function store(SyncDevice $device, User $user, array $event, string $hash, string $status, array $result, ?string $code = null, ?string $entityType = null, ?string $entityId = null): SyncEvent
    {
        $payload = $event['payload'] ?? [];

        return SyncEvent::create([
            'device_id' => $device->id, 'branch_id' => $device->branch_id, 'event_uuid' => $event['event_uuid'],
            'event_type' => $event['event_type'], 'client_order_id' => is_string($payload['client_order_id'] ?? null) && Str::isUuid($payload['client_order_id']) ? $payload['client_order_id'] : null,
            'entity_type' => $entityType, 'entity_id' => $entityId, 'payload' => $payload, 'request_hash' => $hash,
            'status' => $status, 'result' => $result, 'error_code' => $code,
            'occurred_at' => $event['occurred_at'] ?? null, 'processed_by' => $user->id,
        ]);
    }

    private function handle(SyncDevice $device, Branch $branch, User $user, array $event, string $hash): array
    {
        // The event must be made by the signed-in user (docs/decisions.md "Offline sync"); a missing user_id is refused too.
        if (($event['user_id'] ?? null) !== $user->id) {
            throw new RuleViolation('user_mismatch', 'This event was recorded by a different user.');
        }
        // occurred_at: at most 5 minutes ahead (clock drift) and at most 7 days old.
        if (isset($event['occurred_at'])) {
            $at = Carbon::parse($event['occurred_at']);
            if ($at->gt(now()->addMinutes(5)) || $at->lt(now()->subDays(7))) {
                throw new RuleViolation('occurred_at_invalid', 'The event time is too far in the future or more than 7 days old.');
            }
        }
        $type = $event['event_type'];
        if (! in_array($type, self::TYPES, true)) {
            throw str_starts_with($type, 'payment.')
                ? new RuleViolation('cash_only_offline', 'Only cash payments can be taken offline.')
                : new RuleViolation('unsupported_event', "Unknown event type {$type}.");
        }
        $p = $this->validate($type, $event['payload'] ?? []);

        if ($type === 'order.created') {
            return $this->orderCreated($device, $branch, $user, $event, $hash, $p);
        }

        // Every other event depends on the order existing and on no open conflict for it (m6-spec: dependency_failed;
        // docs/decisions.md "Offline sync"). A rejection that leaves the order intact (e.g. line_already_voided) does not block.
        $order = Order::query()->where('branch_id', $branch->id)->where('client_order_id', $p['client_order_id'])->lockForUpdate()->first();
        // Only an open conflict whose change did not go in (version_conflict, held cash) blocks; price_changed applied the line.
        $blocked = $order && SyncConflict::query()->where('branch_id', $branch->id)->where('order_id', $order->id)->where('resolution_status', 'open')
            ->whereHas('event', fn ($q) => $q->whereRaw("(result->>'applied')::boolean = false"))->exists();
        if ($blocked || ! $order) {
            throw new RuleViolation('dependency_failed', 'An earlier event for this order was not applied.');
        }

        // Version check: the order must be as the last applied event (or last resolved conflict) left it (§8.3 "same order edited on multiple devices").
        $resolved = SyncConflict::query()->where('branch_id', $branch->id)->where('order_id', $order->id)->where('resolution_status', '!=', 'open')->select('event_id');
        $last = SyncEvent::query()->where('branch_id', $branch->id)->where('client_order_id', $p['client_order_id'])
            ->where(fn ($q) => $q->whereRaw("(result->>'applied')::boolean = true")->orWhereIn('id', $resolved))
            ->orderByDesc('id')->first();
        $expected = (int) ($last?->result['version'] ?? 0);
        if ($order->version !== $expected) {
            return $this->conflicted($device, $user, $event, $hash, $order, false, 'version_conflict',
                ['version' => $order->version, 'status' => $order->status], ['expected_version' => $expected], 'order', $order->id);
        }

        return match ($type) {
            'order.item_added' => $this->itemAdded($device, $branch, $user, $event, $hash, $p, $order),
            'order.item_voided' => $this->itemVoided($device, $branch, $user, $event, $hash, $p, $order),
            'order.held', 'order.resumed' => $this->hold($device, $branch, $user, $event, $hash, $p, $order, $type === 'order.held'),
            'order.sent' => $this->sent($device, $branch, $user, $event, $hash, $order),
            'payment.cash' => $this->cash($device, $branch, $user, $event, $hash, $p, $order),
        };
    }

    private function validate(string $type, array $payload): array
    {
        $money = ['numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'];
        $rules = ['client_order_id' => ['required', 'uuid']] + match ($type) {
            'order.created' => [
                'branch_id' => ['required', 'uuid'], 'order_type' => ['required', Rule::in(Order::TYPES)],
                'table_id' => ['required_if:order_type,dine_in', 'prohibited_unless:order_type,dine_in', 'nullable', 'uuid'],
                'guest_count' => ['nullable', 'integer', 'between:1,99'], 'note' => ['nullable', 'string', 'max:255'],
                'customer_name' => ['required_if:order_type,pickup,delivery', 'nullable', 'string', 'max:60'], 'customer_phone' => ['required_if:order_type,pickup,delivery', 'nullable', 'string', 'max:20'],
                ...OrderController::fulfilmentRules('order_type'),
                'tax_total' => ['nullable', ...$money], 'grand_total' => ['nullable', ...$money],
            ],
            'order.item_added' => [
                'client_line_id' => ['nullable', 'uuid'], 'menu_item_id' => ['required', 'uuid'], 'variant_id' => ['required', 'uuid'],
                'quantity' => ['required', 'integer', 'between:1,999'], 'unit_price' => ['required', ...$money],
                'modifier_option_ids' => ['sometimes', 'array', 'max:20'], 'modifier_option_ids.*' => ['uuid'],
                'components' => ['sometimes', 'array', 'max:30'], 'components.*.group_id' => ['required', 'uuid'], 'components.*.item_variant_id' => ['required', 'uuid'], // M10d d4.7
                'note' => ['nullable', 'string', 'max:255'],
            ],
            'order.item_voided' => ['client_line_id' => ['required', 'uuid'], 'reason' => ['nullable', 'string', 'min:3', 'max:255']],
            'order.sent' => [],
            'order.held' => ['label' => ['nullable', 'string', 'max:60']],
            'order.resumed' => [],
            'payment.cash' => [
                'amount' => ['required', ...$money, 'gt:0'], 'tendered' => ['nullable', ...$money],
                'tax_total' => ['nullable', ...$money], 'grand_total' => ['nullable', ...$money], 'shift_id' => ['nullable', 'uuid'],
            ],
        };

        return Validator::make($payload, $rules)->validate();
    }

    private function accepted(SyncDevice $device, User $user, array $event, string $hash, Order $order, string $entityType, string $entityId, array $extra = []): array
    {
        $row = $this->store($device, $user, $event, $hash, 'accepted', ['applied' => true, 'version' => $order->version, 'order_id' => $order->id] + $extra, null, $entityType, $entityId);

        return $this->resultOf($row) + ['order_id' => $order->id, 'order_number' => $order->order_number];
    }

    /** Store the event as a conflict and open a conflict row for a manager. $applied: whether the change itself went in. */
    private function conflicted(SyncDevice $device, User $user, array $event, string $hash, Order $order, bool $applied, string $conflictType, array $server, array $client, string $entityType, string $entityId, array $extra = []): array
    {
        $row = $this->store($device, $user, $event, $hash, 'conflict', ['applied' => $applied, 'version' => $order->version, 'order_id' => $order->id] + $extra, null, $entityType, $entityId);
        $conflict = SyncConflict::create([
            'device_id' => $device->id, 'event_id' => $row->id, 'branch_id' => $device->branch_id, 'order_id' => $order->id,
            'conflict_type' => $conflictType, 'server_version' => $server, 'client_version' => $client, 'resolution_status' => 'open',
        ]);
        Audit::created($conflict, $device->branch_id);
        app(Notifier::class)->event('order_failed', "Offline order {$order->order_number} needs review", "An offline change to order {$order->order_number} conflicted ({$conflictType}) and needs a manager.",
            ['conflict_id' => $conflict->id, 'order_id' => $order->id, 'order_number' => $order->order_number, 'conflict_type' => $conflictType], $device->branch_id);
        $row->result = $row->result + ['conflict' => ['id' => $conflict->id, 'conflict_type' => $conflictType, 'server_version' => $server, 'client_version' => $client]];
        $row->save();

        return $this->resultOf($row) + ['order_id' => $order->id, 'order_number' => $order->order_number];
    }

    private function orderCreated(SyncDevice $device, Branch $branch, User $user, array $event, string $hash, array $p): array
    {
        $this->pos->authorize($user, 'orders.manage', $branch);
        if ($p['branch_id'] !== $branch->id) {
            throw new RuleViolation('branch_mismatch', 'This device is registered to a different branch.');
        }
        if (Order::query()->where('client_order_id', $p['client_order_id'])->exists()) {
            throw new RuleViolation('order_already_synced', 'An order with this client id was already synced.');
        }
        $order = $this->actions->open($branch, $p);

        return $this->accepted($device, $user, $event, $hash, $order, 'order', $order->id);
    }

    /** M10c §c3.4: promotions run at the line's client time, capped at sync time (a future time counts as now). */
    /** Promotion pricing time: the client's occurred_at, capped at now and floored at the start of today's business date (branch timezone), so a backdated event cannot reach an ended promotion window. */
    private function pricedAt(Branch $branch, array $event): Carbon
    {
        $at = isset($event['occurred_at']) ? Carbon::parse($event['occurred_at']) : now();
        $floor = Carbon::parse($this->pos->businessDate($branch), $branch->timezone ?: config('rms.default_timezone'))->startOfDay();

        return $at->isFuture() ? now() : ($at->lt($floor) ? $floor : $at);
    }

    /**
     * Aegis M10c (Medium): a line cannot be backdated into a menu schedule or promotion window. Floor = the later of the
     * user's open shift start and the device's last successful sync; an earlier occurred_at goes to the conflict queue.
     *
     * @return array|null server side of the conflict, or null when the time is fine
     */
    private function backdated(SyncDevice $device, Branch $branch, User $user, array $event): ?array
    {
        if (! isset($event['occurred_at'])) {
            return null;
        }
        $at = Carbon::parse($event['occurred_at']);
        $shiftStart = $this->shifts->openFor($user, $branch)?->opened_at;
        $shiftStart = $shiftStart ? Carbon::parse($shiftStart) : null;
        $lastSync = $device->last_sync_at;
        $floor = collect([$shiftStart, $lastSync])->filter()->max();

        return $floor && $at->lt($floor) ? [
            'floor' => $floor->toIso8601String(),
            'shift_opened_at' => $shiftStart?->toIso8601String(),
            'last_sync_at' => $lastSync?->toIso8601String(),
        ] : null;
    }

    private function itemAdded(SyncDevice $device, Branch $branch, User $user, array $event, string $hash, array $p, Order $order): array
    {
        $this->pos->authorize($user, 'orders.manage', $branch);
        $this->pos->requireStatus($order, ['open'], 'order_not_open', 'Lines can only be added to an open order.');
        if ($backdated = $this->backdated($device, $branch, $user, $event)) {
            return $this->conflicted($device, $user, $event, $hash, $order, false, 'occurred_at_backdated', $backdated,
                ['occurred_at' => $event['occurred_at'], 'menu_item_id' => $p['menu_item_id'], 'variant_id' => $p['variant_id'], 'quantity' => $p['quantity']],
                'order', $order->id);
        }
        [$line] = $this->pos->addLines($branch, $order, [[
            'item_variant_id' => $p['variant_id'], 'quantity' => $p['quantity'],
            'modifier_option_ids' => $p['modifier_option_ids'] ?? [], 'note' => $p['note'] ?? null,
        ] + (array_key_exists('components', $p) ? ['components' => $p['components']] : [])], 'payload', [], $this->pricedAt($branch, $event));
        if ($line->menu_item_id !== $p['menu_item_id']) {
            throw ValidationException::withMessages(['payload.menu_item_id' => 'The variant does not belong to this menu item.']);
        }
        $this->pos->refreshTotals($branch, $order);
        $this->pos->saveOrder($order);

        // §8.3: bill the current branch price, and flag the difference instead of charging it silently.
        $server = Money::of($line->unit_price);
        if (! $server->isEqualTo(Money::of($p['unit_price']))) {
            return $this->conflicted($device, $user, $event, $hash, $order, true, 'price_changed',
                ['unit_price' => Money::str($server), 'item' => trim("{$line->item_name} {$line->variant_name}")],
                ['unit_price' => Money::str(Money::of($p['unit_price'])), 'quantity' => $p['quantity']], 'order_line', $line->id);
        }

        return $this->accepted($device, $user, $event, $hash, $order, 'order_line', $line->id);
    }

    private function itemVoided(SyncDevice $device, Branch $branch, User $user, array $event, string $hash, array $p, Order $order): array
    {
        $this->pos->authorize($user, 'orders.manage', $branch);
        $lineId = SyncEvent::query()->where('client_order_id', $p['client_order_id'])->where('event_type', 'order.item_added')
            ->whereRaw("payload->>'client_line_id' = ?", [$p['client_line_id']])->whereRaw("(result->>'applied')::boolean = true")->value('entity_id')
            ?? throw new RuleViolation('dependency_failed', 'The line to void was never synced.');
        $line = OrderLine::query()->where('order_id', $order->id)->lockForUpdate()->findOrFail($lineId);
        $this->actions->voidLine($branch, $order, $line, $user, $p['reason'] ?? 'Voided offline');

        return $this->accepted($device, $user, $event, $hash, $order, 'order_line', $line->id);
    }

    /** M10 §3: the hold flag syncs from offline devices (held_at = when it happened on the device). */
    private function hold(SyncDevice $device, Branch $branch, User $user, array $event, string $hash, array $p, Order $order, bool $hold): array
    {
        $this->pos->authorize($user, 'orders.manage', $branch);
        if ($this->stale($device, $event) !== null) {
            throw new RuleViolation('occurred_at_stale', 'The hold time is before this device last synced or more than 24 hours old.');
        }
        $this->pos->requireStatus($order, ['open'], 'order_not_holdable', 'Only an open order can be held.');
        if ($hold === ($order->held_at !== null)) {
            throw new RuleViolation($hold ? 'order_held' : 'order_not_held', $hold ? 'This order is already on hold.' : 'This order is not on hold.');
        }
        $order->fill($hold ? ['held_at' => $event['occurred_at'] ?? now(), 'held_by' => $user->id, 'hold_label' => $p['label'] ?? null]
            : ['held_at' => null, 'held_by' => null, 'hold_label' => null]);
        $this->pos->saveOrder($order, $hold ? 'held' : 'resumed');

        return $this->accepted($device, $user, $event, $hash, $order, 'order', $order->id);
    }

    private function sent(SyncDevice $device, Branch $branch, User $user, array $event, string $hash, Order $order): array
    {
        $this->pos->authorize($user, 'kds.send', $branch);
        $this->pos->requireStatus($order, ['open', 'billed'], 'order_not_sendable', 'Only open or billed orders can be sent to the kitchen.');
        $this->pos->requireNotHeld($order);
        // Nothing left to send (e.g. only non-kitchen items) is fine offline: the device sends what it believed was new.
        if ($this->kitchen->send($branch, $order, $user)) {
            $order->version++;
            $order->save();
        }

        return $this->accepted($device, $user, $event, $hash, $order, 'order', $order->id);
    }

    /** §8.3: offline cash is recorded with device and shift references; a total the server does not agree with is held for a manager. */
    private function cash(SyncDevice $device, Branch $branch, User $user, array $event, string $hash, array $p, Order $order): array
    {
        $this->pos->authorize($user, 'payments.take', $branch);
        $bill = match ($order->status) {
            'open' => $this->actions->issueBill($branch, $order, $user),
            'billed' => Bill::query()->where('order_id', $order->id)->where('status', 'issued')->lockForUpdate()->firstOrFail(),
            default => throw new RuleViolation('bill_not_payable', 'This order is already paid or cancelled.'),
        };

        $amount = Money::of($p['amount']);
        $clientTotal = Money::of($p['grand_total'] ?? $p['amount']);
        if (! $clientTotal->isEqualTo(Money::of($bill->grand_total)) || ! $amount->isEqualTo(Money::of($bill->balance_due))) {
            return $this->conflicted($device, $user, $event, $hash, $order, true, 'total_mismatch',
                ['grand_total' => $bill->grand_total, 'tax_total' => $bill->tax_total, 'balance_due' => $bill->balance_due, 'bill_id' => $bill->id],
                ['grand_total' => Money::str($clientTotal), 'tax_total' => isset($p['tax_total']) ? Money::str(Money::of($p['tax_total'])) : null,
                    'amount' => Money::str($amount), 'tendered' => isset($p['tendered']) ? Money::str(Money::of($p['tendered'])) : null, 'shift_id' => $p['shift_id'] ?? null],
                'bill', $bill->id, ['payment_held' => true]);
        }

        // Aegis M10a: the device clock cannot pick an old shift. A stale time goes to the user's current open shift and is flagged.
        $stale = $this->stale($device, $event);
        $at = isset($event['occurred_at']) ? Carbon::parse($event['occurred_at']) : null;
        $shiftId = $stale !== null ? $this->shifts->openFor($user, $branch)?->id : $this->shifts->forOffline($user, $branch, $at);
        [$payment] = $this->actions->takePayments($branch, $order, $bill, [['method' => 'cash', 'amount' => $p['amount'], 'tendered' => $p['tendered'] ?? null]], $user,
            ['device_id' => $device->id, 'shift_id' => $shiftId, 'is_offline' => true]);

        // The cash was taken, so it is recorded, but a manager sees it: never silently shiftless or on a guessed shift.
        if ($stale !== null || $shiftId === null) {
            return $this->conflicted($device, $user, $event, $hash, $order, true, $stale ?? 'offline_cash_no_shift',
                ['payment_id' => $payment->id, 'shift_id' => $shiftId, 'last_sync_at' => $device->last_sync_at?->toIso8601String()],
                ['occurred_at' => $event['occurred_at'] ?? null, 'amount' => Money::str($amount), 'shift_id' => $p['shift_id'] ?? null],
                'payment', $payment->id, ['bill_id' => $bill->id]);
        }

        return $this->accepted($device, $user, $event, $hash, $order, 'payment', $payment->id, ['bill_id' => $bill->id]);
    }

    /** 'occurred_at_stale' when the event time is before the device's last sync or more than 24h old; null when fine. */
    private function stale(SyncDevice $device, array $event): ?string
    {
        if (! isset($event['occurred_at'])) {
            return null;
        }
        $at = Carbon::parse($event['occurred_at']);
        $floor = now()->subHours(24);
        if ($device->last_sync_at !== null && $device->last_sync_at->gt($floor)) {
            $floor = $device->last_sync_at;
        }

        return $at->lt($floor) ? 'occurred_at_stale' : null;
    }

    /**
     * Resolve a conflict (m6-spec). accept: keep what the server did; for a held cash payment, record it now at the
     * server's balance. void: close it without further change (staff fix the order in the POS).
     */
    public function resolve(SyncConflict $conflict, string $action, User $user): void
    {
        if ($conflict->resolution_status !== 'open') {
            throw new RuleViolation('conflict_already_resolved', 'This conflict is already resolved.', 409);
        }
        $event = $conflict->event;
        if ($action === 'accept' && $conflict->conflict_type === 'total_mismatch' && ($event->result['payment_held'] ?? false)) {
            $branch = Branch::query()->findOrFail($conflict->branch_id);
            $order = $this->pos->lockOrder($branch, $conflict->order_id, null);
            $bill = Bill::query()->where('order_id', $order->id)->whereKey($conflict->server_version['bill_id'] ?? null)->lockForUpdate()->first();
            if (! $bill || $bill->status !== 'issued') {
                throw new RuleViolation('bill_not_payable', 'The bill is no longer open; settle it in the POS instead.');
            }
            $tendered = $conflict->client_version['tendered'] ?? null;
            $due = Money::of($bill->balance_due);
            $this->actions->takePayments($branch, $order, $bill, [[
                'method' => 'cash', 'amount' => (string) $due,
                'tendered' => $tendered !== null && Money::of($tendered)->isGreaterThanOrEqualTo($due) ? $tendered : null,
            ]], $user, ['device_id' => $conflict->device_id, 'shift_id' => $this->shifts->forOffline(User::query()->findOrFail($event->processed_by), $branch, $event->occurred_at), 'is_offline' => true]);
        }

        $old = ['resolution_status' => 'open'];
        $conflict->fill(['resolution_status' => $action === 'accept' ? 'accepted' : 'voided', 'resolved_by' => $user->id, 'resolved_at' => now()])->save();
        Audit::record('conflict_resolved', $conflict, $old, ['resolution_status' => $conflict->resolution_status], $conflict->branch_id);
    }
}
