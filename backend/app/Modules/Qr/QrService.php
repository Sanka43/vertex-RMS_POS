<?php

namespace App\Modules\Qr;

use App\Core\Audit\Audit;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Kitchen\KitchenService;
use App\Modules\Menu\BranchMenuPrice;
use App\Modules\Menu\ItemVariant;
use App\Modules\Pos\Money;
use App\Modules\Pos\Order;
use App\Modules\Pos\OrderLine;
use App\Modules\Pos\PosService;
use App\Modules\Users\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** QR order submit, staff approval and the 30-min expiry (docs/m10b-security.md §6, §7). Money via Pos\Money (BigDecimal). */
class QrService
{
    public const EXPIRE_MINUTES = 30;

    /** Aegis M1 hard cap on one QR order (LKR); branches may set lower. */
    public const MAX_ORDER_VALUE = '50000.00';

    public function __construct(private PosService $pos, private KitchenService $kitchen, private QrPresenter $present) {}

    /**
     * §6: server-side prices only, nothing partial, idempotent on (session, submit_id). Returns the public response data.
     *
     * @param  array{submit_id:string, lines:list<array>, note?:?string}  $data
     */
    public function submit(Branch $branch, QrSession $session, array $data): array
    {
        $existing = QrOrder::query()->where('qr_session_id', $session->id)->where('submit_id', $data['submit_id'])->value('response');
        if ($existing !== null) {
            return is_array($existing) ? $existing : json_decode($existing, true);
        }

        return PosService::db()->transaction(function () use ($branch, $session, $data) {
            $id = (string) Str::uuid7();
            // The unique index decides a race: the loser waits for the winner's commit, inserts nothing and replays its answer.
            $inserted = PosService::db()->selectOne(
                'INSERT INTO qr_orders (id, branch_id, table_id, qr_session_id, submit_id, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, now(), now()) ON CONFLICT (qr_session_id, submit_id) DO NOTHING RETURNING id',
                [$id, $branch->id, $session->table_id, $session->id, $data['submit_id']]
            );
            if ($inserted === null) {
                return QrOrder::query()->where('qr_session_id', $session->id)->where('submit_id', $data['submit_id'])->firstOrFail()->response;
            }

            $order = Order::query()->where('branch_id', $branch->id)->where('table_id', $session->table_id)
                ->where('status', 'open')->lockForUpdate()->first();
            if (! $order) {
                throw new RuleViolation('qr_table_not_seated', 'Please ask staff to seat you.', 423);
            }

            $inputs = $this->resolveLines($branch, $data['lines']);
            $approve = ! $branch->qr_requires_approval;
            $lines = collect($this->pos->addLines($branch, $order, $inputs, 'lines', [
                'source' => 'qr', 'qr_order_id' => $id, 'approved_at' => $approve ? now() : null,
            ], channel: 'qr'));
            $total = Money::sum($lines->map(fn (OrderLine $l) => Money::of($l->line_subtotal)));
            if ($total->isGreaterThan(Money::of($branch->qr_max_order_value))) {
                throw new RuleViolation('qr_order_too_large', 'This order is too large to send from your phone. Please ask staff.', 422,
                    ['max' => Money::str($branch->qr_max_order_value)]);
            }

            if ($approve) {
                $this->pos->refreshTotals($branch, $order);
                if ($order->held_at === null) {
                    $this->kitchen->send($branch, $order, null);
                }
            }
            if ($order->note === null && ($data['note'] ?? null)) {
                $order->note = $data['note'];
            }
            $this->pos->saveOrder($order, 'qr_lines_added');

            $qrOrder = QrOrder::query()->findOrFail($id);
            $response = $this->present->submitted($qrOrder->setRelation('lines', OrderLine::query()->whereIn('id', $lines->pluck('id'))->with('modifiers', 'components')->get()), $data['submit_id']);
            $qrOrder->forceFill(['order_id' => $order->id, 'line_count' => $lines->count(), 'total' => Money::str($total), 'response' => $response])->save();
            // Staff hint on the branch kitchen channel (ids only, no prices); clients refetch the inbox or the order.
            $this->kitchen->broadcast($branch, 'qr.order.submitted', fn () => ['qr_order_id' => $qrOrder->id, 'order_id' => $order->id,
                'table_id' => $session->table_id, 'line_count' => $lines->count(), 'needs_approval' => ! $approve]);
            Log::info('qr.submit', ['qr_session_id' => $session->id, 'table_id' => $session->table_id, 'ip' => request()->ip(),
                'lines' => $lines->count(), 'value' => Money::str($total), 'approved' => $approve]);

            return $response;
        });
    }

    /** Map public lines to PosService input. Unknown / hidden / unavailable items: one 422 listing them (§6). */
    public function resolveLines(Branch $branch, array $lines, string $code = 'qr_item_unavailable'): array
    {
        $variants = ItemVariant::query()
            ->whereIn('menu_item_id', array_column($lines, 'menu_item_id'))
            ->whereHas('item', fn ($q) => $q->where('business_id', $branch->business_id)->whereNull('archived_at')
                ->whereHas('category', fn ($c) => $c->whereNull('archived_at')))
            ->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get();
        $unavailable = BranchMenuPrice::query()->where('branch_id', $branch->id)->where('is_available', false)
            ->whereIn('item_variant_id', $variants->pluck('id'))->pluck('item_variant_id')->flip();
        $variants = $variants->reject(fn ($v) => $unavailable->has($v->id));

        $bad = [];
        $inputs = [];
        foreach ($lines as $line) {
            $variant = ($line['variant_id'] ?? null)
                ? $variants->first(fn ($v) => $v->id === $line['variant_id'] && $v->menu_item_id === $line['menu_item_id'])
                : $variants->firstWhere('menu_item_id', $line['menu_item_id']);
            if (! $variant) {
                $bad[] = $line['menu_item_id'];

                continue;
            }
            $inputs[] = ['item_variant_id' => $variant->id, 'quantity' => (int) $line['qty'],
                'modifier_option_ids' => array_values($line['modifier_ids'] ?? []), 'note' => $line['note'] ?? null]
                + (isset($line['components']) ? ['components' => array_values($line['components'])] : []);
        }
        if ($bad) {
            throw new RuleViolation($code, 'Some items are not available right now.', 422, ['menu_item_ids' => array_values(array_unique($bad))]);
        }

        return $inputs;
    }

    /** §6: strip tags and control characters, cap at 200 chars. */
    public static function cleanNote(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }
        $clean = trim(preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', strip_tags($note)) ?? '');
        $clean = str_replace(['<', '>'], '', $clean);

        return $clean === '' ? null : mb_substr($clean, 0, 200);
    }

    /**
     * §7: approve or reject pending lines of one QR order (all pending when $lineIds is null).
     * 409 qr_lines_already_handled / qr_order_expired (data.expired_at).
     */
    public function decide(Branch $branch, User $user, string $qrOrderId, ?array $lineIds, bool $approve, ?string $reason = null): QrOrder
    {
        return PosService::db()->transaction(function () use ($branch, $user, $qrOrderId, $lineIds, $approve, $reason) {
            $qrOrder = QrOrder::query()->where('branch_id', $branch->id)->lockForUpdate()->find($qrOrderId);
            if (! $qrOrder || $qrOrder->order_id === null) {
                throw new RuleViolation('qr_order_not_found', 'This QR order no longer exists.', 404);
            }
            $order = $this->pos->lockOrder($branch, $qrOrder->order_id, null);
            $all = OrderLine::withTrashed()->where('qr_order_id', $qrOrder->id)->lockForUpdate()->get()->keyBy('id');
            if ($lineIds !== null && array_diff($lineIds, $all->keys()->all())) {
                throw ValidationException::withMessages(['line_ids' => 'Some lines are not part of this QR order.']);
            }
            $targets = $lineIds === null ? $all : $all->only($lineIds);
            $this->expireStale($targets);

            $pending = $targets->filter(fn (OrderLine $l) => $l->approved_at === null && $l->deleted_at === null);
            $handled = $targets->diffKeys($pending);
            if ($pending->isEmpty() || ($lineIds !== null && $handled->isNotEmpty())) {
                $this->refuseHandled($handled->isEmpty() ? $all : $handled);
            }

            $now = now();
            if ($approve) {
                $this->pos->requireStatus($order, ['open'], 'order_not_open', 'This order is no longer open.');
                foreach ($pending as $line) {
                    $line->forceFill(['approved_at' => $now, 'approved_by' => $user->id])->save();
                    Audit::record('qr_line_approved', $line, null, ['approved_by' => $user->id], $branch->id);
                }
                $this->pos->refreshTotals($branch, $order);
                if ($order->held_at === null) {
                    $this->kitchen->send($branch, $order, $user);
                }
            } else {
                foreach ($pending as $line) {
                    $line->forceFill(['rejected_reason' => $reason ?: 'Rejected', 'rejected_by' => $user->id, 'deleted_at' => $now])->save();
                    Audit::record('qr_line_rejected', $line, null, ['rejected_reason' => $line->rejected_reason], $branch->id);
                }
            }
            $this->pos->saveOrder($order, $approve ? 'qr_approved' : 'qr_rejected');

            return $qrOrder;
        });
    }

    /** Lines past 30 min are expired on the spot, so a late approve sees the same answer as after the job ran. */
    private function expireStale(Collection $lines): void
    {
        $cutoff = now()->subMinutes(self::EXPIRE_MINUTES);
        foreach ($lines as $line) {
            if ($line->approved_at === null && $line->deleted_at === null && $line->created_at->lte($cutoff)) {
                $line->forceFill(['expired_at' => now(), 'deleted_at' => now(), 'rejected_reason' => 'Timed out'])->save();
            }
        }
    }

    private function refuseHandled(Collection $lines): never
    {
        $expired = $lines->first(fn (OrderLine $l) => $l->expired_at !== null);
        if ($expired) {
            throw new RuleViolation('qr_order_expired', 'This order timed out. Ask the table to send it again.', 409,
                ['expired_at' => $expired->expired_at->toIso8601String()]);
        }
        $by = $lines->map(fn (OrderLine $l) => $l->approved_by ?? $l->rejected_by)->filter()->first();
        $name = $by ? User::query()->whereKey($by)->value('name') : null;

        throw new RuleViolation('qr_lines_already_handled', $name ? "Already handled by {$name}." : 'Already handled.', 409,
            ['handled_by' => $name]);
    }

    /** §7 auto-expire for the current tenant. Returns the number of lines expired. */
    public static function expirePending(): int
    {
        return PosService::db()->table('order_lines')->where('source', 'qr')->whereNull('approved_at')->whereNull('deleted_at')
            ->where('created_at', '<=', now()->subMinutes(self::EXPIRE_MINUTES))
            ->update(['expired_at' => now(), 'deleted_at' => now(), 'rejected_reason' => 'Timed out', 'updated_at' => now()]);
    }
}
