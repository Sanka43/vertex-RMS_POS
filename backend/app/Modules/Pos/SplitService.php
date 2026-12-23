<?php

namespace App\Modules\Pos;

use App\Core\Audit\Audit;
use App\Core\Http\RuleViolation;
use App\Modules\Users\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Split an issued bill into parts (M10c §c2). Each money column of the bill is shared out in proportion to the
 * matching bill-line amounts in each part, rounded to cents, with the rounding remainder on the last part, so every
 * column of the parts sums exactly to the bill (delivery fee and tax rounding included).
 * Callers lock the order (with its version) and the bill first.
 */
class SplitService
{
    public const MAX_PARTS = 20;

    public function __construct(private PosService $pos) {}

    /** @param list<array{lines: list<array{bill_line_id:string, quantity:string|int|float}>, label?:?string}> $parts */
    public function byItem(Bill $bill, Order $order, array $parts, User $user): Collection
    {
        $lines = $bill->lines()->get()->keyBy('id');
        $covered = [];
        $plan = [];
        foreach ($parts as $i => $part) {
            $rows = [];
            foreach ($part['lines'] as $j => $row) {
                $line = $lines->get($row['bill_line_id']);
                if (! $line) {
                    throw ValidationException::withMessages(["parts.{$i}.lines.{$j}.bill_line_id" => 'This line is not on the bill.']);
                }
                if (isset($rows[$line->id])) {
                    throw ValidationException::withMessages(["parts.{$i}.lines.{$j}.bill_line_id" => 'This line is listed twice in one part.']);
                }
                $qty = BigDecimal::of((string) $row['quantity'])->toScale(3, RoundingMode::Unnecessary);
                $rows[$line->id] = $qty;
                $covered[$line->id] = ($covered[$line->id] ?? BigDecimal::zero())->plus($qty);
            }
            $plan[] = ['label' => $part['label'] ?? null, 'seat_no' => null, 'rows' => $rows];
        }
        foreach ($lines as $id => $line) {
            if (! ($covered[$id] ?? BigDecimal::zero())->isEqualTo(Money::of($line->quantity))) {
                throw new RuleViolation('split_lines_mismatch', "Every bill line must be shared out in full: {$line->description} is not.", 422,
                    ['bill_line_id' => $id]);
            }
        }

        return $this->create($bill, $order, $plan, $user, 'item');
    }

    /** One part per seat; lines without a seat are shared evenly between the seats. */
    public function bySeat(Bill $bill, Order $order, User $user): Collection
    {
        $lines = $bill->lines()->get()->keyBy('id');
        $seats = OrderLine::query()->whereIn('id', $lines->pluck('order_line_id'))->pluck('seat_no', 'id');
        $seatNos = $seats->filter()->unique()->sort()->values();
        if ($seatNos->count() < 2) {
            throw new RuleViolation('split_needs_seats', 'Give the lines at least two different seats to split by seat.');
        }
        $plan = $seatNos->mapWithKeys(fn ($s) => [$s => ['label' => "Seat {$s}", 'seat_no' => $s, 'rows' => []]])->all();
        $n = $seatNos->count();
        foreach ($lines as $line) {
            $seat = $seats[$line->order_line_id] ?? null;
            if ($seat !== null) {
                $plan[$seat]['rows'][$line->id] = Money::of($line->quantity)->toScale(3);

                continue;
            }
            $qty = Money::of($line->quantity)->toScale(3);
            $each = $qty->dividedBy($n, 3, RoundingMode::Down);
            foreach ($seatNos->values() as $k => $s) {
                $share = $k === $n - 1 ? $qty->minus($each->multipliedBy($n - 1)) : $each;
                if ($share->isPositive()) {
                    $plan[$s]['rows'][$line->id] = $share;
                }
            }
        }

        return $this->create($bill, $order, array_values($plan), $user, 'seat');
    }

    /** Undo a split that has no payments on it. */
    public function undo(Bill $bill, Order $order, User $user): void
    {
        $parts = $this->live($bill);
        if ($parts->isEmpty()) {
            throw new RuleViolation('bill_not_split', 'This bill is not split.', 409);
        }
        if ($parts->contains(fn (BillSplit $p) => Money::of($p->paid_total)->isPositive())) {
            throw new RuleViolation('split_has_payments', 'Void the payments on the parts before undoing the split.', 409);
        }
        BillSplit::query()->whereIn('id', $parts->pluck('id'))->update(['status' => 'void', 'updated_at' => now()]);
        Audit::record('bill_unsplit', $bill, ['parts' => $parts->count()], null, $bill->branch_id);
        $this->pos->saveOrder($order, 'bill_unsplit');
    }

    public function live(Bill $bill): Collection
    {
        return BillSplit::query()->where('bill_id', $bill->id)->where('status', '!=', 'void')->orderBy('part_no')->get();
    }

    private function create(Bill $bill, Order $order, array $plan, User $user, string $mode): Collection
    {
        if ($bill->status !== 'issued' || Money::of($bill->paid_total)->isPositive()) {
            throw new RuleViolation('bill_not_splittable', 'Only an issued bill with no payments can be split.', 409);
        }
        if ($this->live($bill)->isNotEmpty()) {
            throw new RuleViolation('bill_already_split', 'This bill is already split. Undo the split first.', 409);
        }
        if (count($plan) < 2 || count($plan) > self::MAX_PARTS) {
            throw new RuleViolation('split_part_count', 'A split needs 2 to '.self::MAX_PARTS.' parts.');
        }
        foreach ($plan as $i => $p) {
            if (! $p['rows']) {
                throw ValidationException::withMessages(["parts.{$i}.lines" => 'Each part needs at least one line.']);
            }
        }

        $lines = $bill->lines()->get()->keyBy('id');
        // Exact (unrounded) weight of each part per column, from the bill lines it holds.
        $source = [
            'subtotal' => fn (BillLine $l) => Money::of($l->net_amount)->plus(Money::of($l->discount_amount)),
            'discount_total' => fn (BillLine $l) => Money::of($l->discount_amount),
            'service_charge_total' => fn (BillLine $l) => Money::of($l->service_charge_amount),
            'tax_total' => fn (BillLine $l) => Money::of($l->tax_amount),
            'line_total' => fn (BillLine $l) => Money::of($l->total_amount),
        ];
        $weights = [];
        foreach ($source as $col => $fn) {
            $weights[$col] = array_map(fn ($p) => Money::sum(array_map(
                fn ($id) => $fn($lines[$id])->multipliedBy($p['rows'][$id])->dividedBy(Money::of($lines[$id]->quantity), 10, RoundingMode::HalfUp),
                array_keys($p['rows']))), $plan);
        }
        $fee = Money::of($bill->delivery_fee ?? '0');
        $preFee = Money::of($bill->grand_total)->minus($fee);
        $alloc = [
            'subtotal' => self::allocate(Money::of($bill->subtotal), $weights['subtotal'], $weights['line_total']),
            'discount_total' => self::allocate(Money::of($bill->discount_total), $weights['discount_total'], $weights['line_total']),
            'service_charge_total' => self::allocate(Money::of($bill->service_charge_total), $weights['service_charge_total'], $weights['line_total']),
            'tax_total' => self::allocate(Money::of($bill->tax_total), $weights['tax_total'], $weights['line_total']),
            'pre_fee' => self::allocate($preFee, $weights['line_total'], $weights['subtotal']),
            'delivery_fee' => self::allocate($fee, $weights['line_total'], $weights['subtotal']),
        ];

        $created = collect();
        foreach ($plan as $k => $p) {
            $grand = $alloc['pre_fee'][$k]->plus($alloc['delivery_fee'][$k]);
            $part = BillSplit::create([
                'bill_id' => $bill->id, 'branch_id' => $bill->branch_id, 'part_no' => $k + 1,
                'label' => mb_substr($p['label'] ?: 'Part '.($k + 1), 0, 40), 'seat_no' => $p['seat_no'], 'status' => 'issued',
                'subtotal' => (string) $alloc['subtotal'][$k], 'discount_total' => (string) $alloc['discount_total'][$k],
                'service_charge_total' => (string) $alloc['service_charge_total'][$k], 'tax_total' => (string) $alloc['tax_total'][$k],
                'delivery_fee' => (string) $alloc['delivery_fee'][$k], 'grand_total' => (string) $grand,
                'paid_total' => '0.00', 'balance_due' => (string) $grand, 'created_by' => $user->id,
            ]);
            foreach ($p['rows'] as $id => $qty) {
                $line = $lines[$id];
                BillSplitLine::create(['bill_split_id' => $part->id, 'bill_id' => $bill->id, 'bill_line_id' => $id, 'quantity' => (string) $qty,
                    'total_amount' => (string) Money::of($line->total_amount)->multipliedBy($qty)->dividedBy(Money::of($line->quantity), 2, RoundingMode::HalfUp)]);
            }
            $created->push($part);
        }
        Audit::record('bill_split', $bill, null, ['mode' => $mode, 'parts' => count($plan)], $bill->branch_id);
        $this->pos->saveOrder($order, 'bill_split');

        return $created;
    }

    /**
     * Share $total out by $weights (falling back to $fallback, then equal shares, when the weights sum to zero).
     * Cents rounded down, remainder on the last part: the result always sums exactly to $total.
     *
     * @param  list<BigDecimal>  $weights
     * @return list<BigDecimal>
     */
    public static function allocate(BigDecimal $total, array $weights, array $fallback = []): array
    {
        $sum = Money::sum($weights);
        if ($sum->isZero()) {
            $weights = $fallback && ! Money::sum($fallback)->isZero() ? $fallback : array_fill(0, count($weights), BigDecimal::one());
            $sum = Money::sum($weights);
        }
        $out = [];
        $given = BigDecimal::zero();
        $last = count($weights) - 1;
        foreach ($weights as $k => $w) {
            $share = $k === $last ? $total->minus($given)
                : $total->multipliedBy($w)->dividedBy($sum, 2, RoundingMode::Down); // Down: the remainder on the last part is never negative
            $out[] = $share->toScale(2);
            $given = $given->plus($share);
        }

        return $out;
    }
}
