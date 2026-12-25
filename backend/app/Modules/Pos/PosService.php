<?php

namespace App\Modules\Pos;

use App\Core\Audit\Audit;
use App\Core\Authorization\Access;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Business\TaxProfile;
use App\Modules\Menu\BranchMenuPrice;
use App\Modules\Menu\ComboGroup;
use App\Modules\Menu\ComboGroupChoice;
use App\Modules\Menu\ItemVariant;
use App\Modules\Menu\MenuScheduleService;
use App\Modules\Menu\ModifierOption;
use App\Modules\Promotions\PromotionEngine;
use App\Modules\Qr\QrSessions;
use App\Modules\Tables\DiningTable;
use App\Modules\Users\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Shared order work: locking, numbering, line snapshots, totals, tables, history. Call inside a tenant transaction. */
class PosService
{
    public function __construct(private Access $access, private TaxCalculator $calculator) {}

    public static function db(): Connection
    {
        return DB::connection('tenant');
    }

    public function businessDate(Branch $branch): string
    {
        return Carbon::now($branch->timezone ?: config('rms.default_timezone'))->toDateString();
    }

    /** D5: next number from the (branch, day) sequence row; the upsert holds the row lock until commit. */
    public const SEQUENCES = ['last_order_number', 'last_bill_number', 'last_ticket_number'];

    public function nextNumber(Branch $branch, string $date, string $column): int
    {
        if (! in_array($column, self::SEQUENCES, true)) {
            throw new \InvalidArgumentException("Unknown sequence {$column}.");
        }
        $columns = implode(', ', self::SEQUENCES);
        $starts = array_map(fn ($c) => $c === $column ? 1 : 0, self::SEQUENCES);
        $row = self::db()->selectOne(
            "INSERT INTO branch_order_sequences (branch_id, business_date, {$columns}) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (branch_id, business_date) DO UPDATE SET {$column} = branch_order_sequences.{$column} + 1
             RETURNING {$column} AS n",
            [$branch->id, $date, ...$starts]
        );

        return (int) $row->n;
    }

    public static function formatNumber(string $date, int $n, string $prefix = ''): string
    {
        return $prefix.str_replace('-', '', $date).'-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }

    /** D15: lock the order (through the branch, so another branch's id is a 404) and check the client's version. */
    public function lockOrder(Branch $branch, string $orderId, ?int $version): Order
    {
        $order = Order::query()->where('branch_id', $branch->id)->lockForUpdate()->findOrFail($orderId);

        if ($version !== null && $version !== $order->version) {
            throw new RuleViolation('order_version_conflict', 'This order was changed by someone else. Reload and try again.', 409);
        }

        return $order;
    }

    /** M10 ยง3: a held order is not sent to the kitchen or billed until resumed. */
    public function requireNotHeld(Order $order): void
    {
        if ($order->held_at !== null) {
            throw new RuleViolation('order_held', 'This order is on hold. Resume it first.');
        }
    }

    public function requireStatus(Order $order, array $statuses, string $code, string $message): void
    {
        if (! in_array($order->status, $statuses, true)) {
            throw new RuleViolation($code, $message);
        }
    }

    public function history(Order $order, ?string $from, string $to, ?string $reason = null): void
    {
        self::db()->table('order_status_history')->insert([
            'id' => (string) Str::uuid7(), 'order_id' => $order->id, 'from_status' => $from,
            'to_status' => $to, 'reason' => $reason, 'changed_by' => auth()->id(), 'changed_at' => now(),
        ]);
    }

    /** Change status, record history and audit. Caller saves other fields on the same model first or after. */
    public function transition(Order $order, string $to, ?string $reason = null): void
    {
        $from = $order->status;
        $order->status = $to;
        $this->history($order, $from, $to, $reason);
    }

    /** Save the order with version+1 and an audit row of what changed. */
    public function saveOrder(Order $order, string $action = 'updated'): void
    {
        $order->version = $order->version + 1;
        $dirty = $order->getDirty();
        $old = array_intersect_key($order->getRawOriginal(), $dirty);
        $order->save();
        Audit::record($action, $order, $old, $dirty, $order->branch_id);
    }

    // ---- Tables (D13) ----

    /** Lock and check a table for a new dine-in order. Ids from another branch are a validation error (ยง4). */
    public function claimTable(Branch $branch, string $tableId, string $field = 'table_id'): DiningTable
    {
        $table = DiningTable::query()->where('branch_id', $branch->id)->lockForUpdate()->find($tableId);

        if (! $table) {
            throw ValidationException::withMessages([$field => 'The selected table is invalid.']);
        }
        $busy = Order::query()->where('table_id', $table->id)->whereIn('status', ['open', 'billed'])->exists();
        if ($table->archived_at !== null || $table->status !== 'available' || $busy) {
            throw new RuleViolation('table_unavailable', "Table {$table->code} is not available.");
        }
        $this->setTableStatus($table, 'occupied');

        return $table;
    }

    public function releaseTable(?string $tableId): void
    {
        if ($tableId === null) {
            return;
        }
        // M10b ง4: bill paid, cancel, transfer and merge all free the table, which ends its QR sessions.
        QrSessions::closeForTable($tableId, 'table_released');
        $table = DiningTable::query()->lockForUpdate()->find($tableId);
        if ($table && $table->status === 'occupied') {
            $this->setTableStatus($table, 'available');
        }
    }

    private function setTableStatus(DiningTable $table, string $status): void
    {
        $table->status = $status;
        Audit::saveWithTrail($table, $table->branch_id);
    }

    // ---- Lines (D4) ----

    /**
     * Validate and snapshot new lines. Rule errors: item_unavailable, modifier_selection_invalid.
     *
     * @return list<OrderLine>
     */
    public function addLines(Branch $branch, Order $order, array $inputs, string $prefix = 'lines', array $attributes = [], ?CarbonInterface $pricedAt = null, string $channel = 'pos'): array
    {
        $variantIds = array_values(array_unique(array_column($inputs, 'item_variant_id')));
        $variants = ItemVariant::query()->whereIn('id', $variantIds)
            ->whereHas('item', fn ($q) => $q->where('business_id', $branch->business_id))
            ->with(['item.category', 'item.modifierGroups.options', 'item.comboGroups.choices.variant.item.category'])->get()->keyBy('id');
        $overrides = BranchMenuPrice::query()->where('branch_id', $branch->id)->whereIn('item_variant_id', $variantIds)->get()->keyBy('item_variant_id');
        $taxLinks = self::db()->table('menu_item_tax_profiles')->where('branch_id', $branch->id)
            ->whereIn('menu_item_id', $variants->pluck('menu_item_id')->unique()->all())
            ->orderBy('tax_profile_id')->get()->groupBy('menu_item_id');

        $optionIds = collect($inputs)->pluck('modifier_option_ids')->flatten()->filter()->unique()->values()->all();
        $knownOptions = ModifierOption::query()->whereIn('id', $optionIds)
            ->whereHas('group', fn ($q) => $q->where('business_id', $branch->business_id))->pluck('id')->flip();

        $errors = [];
        foreach ($inputs as $i => $input) {
            if (! $variants->has($input['item_variant_id'])) {
                $errors["{$prefix}.{$i}.item_variant_id"] = 'The selected item variant is invalid.';
            }
            $seen = [];
            foreach ($input['modifier_option_ids'] ?? [] as $j => $id) {
                if (isset($seen[$id])) {
                    $errors["{$prefix}.{$i}.modifier_option_ids.{$j}"] = 'This modifier option is chosen twice.';
                }
                $seen[$id] = true;
                if (! $knownOptions->has($id)) {
                    $errors["{$prefix}.{$i}.modifier_option_ids.{$j}"] = 'The selected modifier option is invalid.';
                }
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        // M10c งc3: promotions are chosen here only; client prices and discounts are never read.
        $promotions = new PromotionEngine($branch, $variants->pluck('menu_item_id')->unique()->values()->all(),
            $variants->pluck('item.category_id')->filter()->unique()->values()->all(), $pricedAt);

        // M10c cc7: the item's schedule at the same time promotions use (sync passes the client's clamped time).
        $offSchedule = array_flip(app(MenuScheduleService::class)->unavailable($branch, $variants->pluck('menu_item_id')->unique()->values()->all(), $pricedAt));

        $created = [];
        foreach ($inputs as $input) {
            $variant = $variants->get($input['item_variant_id']);
            $item = $variant->item;
            $override = $overrides->get($variant->id);

            if ($item->archived_at !== null || $item->category?->archived_at !== null || ! $variant->is_active || ($override && ! $override->is_available)) {
                throw new RuleViolation('item_unavailable', "{$item->name} ({$variant->name}) is not available at this branch.");
            }

            // M10d งd3.6: POS (and sync) refuse QR-only items; QR refuses POS-only items.
            if (! $item->onChannel($channel)) {
                throw new RuleViolation('item_not_on_channel', "{$item->name} is not offered on this channel.", 422);
            }

            if (isset($offSchedule[$item->id])) {
                throw new RuleViolation('item_not_scheduled', "{$item->name} is not available at this time.", 422);
            }

            $chosen = $this->chooseModifiers($item, $input['modifier_option_ids'] ?? []);
            // M10d d4.3: a combo's price is its own variant price plus the chosen upgrades; client prices are never read.
            $components = $this->chooseComponents($branch, $item, $input, $pricedAt, $channel);
            $unit = Money::of($override?->price ?? $variant->base_price)->plus(Money::sum(array_map(fn ($c) => $c['choice']->price_delta, $components)));
            $modsTotal = Money::sum(array_map(fn ($m) => $m['option']->price_delta, $chosen));
            $qty = (int) $input['quantity'];
            $lineSubtotal = $unit->plus($modsTotal)->multipliedBy($qty);
            self::guardAmount($lineSubtotal, "{$item->name} ร— {$qty}");

            $promo = $promotions->best($item->id, $item->category_id, $unit->plus($modsTotal), $qty);
            $line = $order->lines()->create([
                'menu_item_id' => $item->id, 'item_variant_id' => $variant->id,
                'item_name' => $item->name, 'variant_name' => $variant->name, 'sku' => $item->sku,
                'quantity' => $qty, 'unit_price' => Money::str($unit), 'modifiers_total' => Money::str($modsTotal),
                'line_subtotal' => Money::str($lineSubtotal),
                'tax_profile_ids' => $taxLinks->get($item->id, collect())->pluck('tax_profile_id')->values()->all(),
                'note' => $input['note'] ?? null, 'seat_no' => $input['seat_no'] ?? null, 'added_by' => auth()->id(),
                'promotion_id' => $promo['promotion']->id ?? null, 'promotion_name' => $promo['promotion']->name ?? null,
                'promotion_discount' => Money::str($promo['discount'] ?? BigDecimal::zero()),
            ] + $attributes);
            foreach ($chosen as $m) {
                $line->modifiers()->create(['modifier_option_id' => $m['option']->id, 'group_name' => $m['group']->name,
                    'option_name' => $m['option']->name, 'price_delta' => $m['option']->price_delta, 'quantity' => 1]);
            }
            foreach ($components as $c) {
                $line->components()->create(['combo_group_id' => $c['group']->id, 'group_name' => $c['group']->name,
                    'menu_item_id' => $c['variant']->menu_item_id, 'item_variant_id' => $c['variant']->id,
                    'name' => $c['variant']->item->name, 'variant_name' => $c['variant']->name,
                    'price_delta' => $c['choice']->price_delta, 'quantity' => 1]);
            }
            Audit::record('line_added', $line, null, $line->attributesToArray() + ['modifier_option_ids' => array_values($input['modifier_option_ids'] ?? [])]
                + ($components ? ['components' => array_map(fn ($c) => ['group_id' => $c['group']->id, 'item_variant_id' => $c['variant']->id], $components)] : []), $branch->id);
            $created[] = $line;
        }

        return $created;
    }

    /**
     * M10d d4.4: combo components. Missing `components` means the defaults. Each group within min..max, each choice
     * offered in its group, each component item active, available at the branch and on schedule at $pricedAt.
     *
     * @return list<array{group: ComboGroup, choice: ComboGroupChoice, variant: ItemVariant}>
     */
    private function chooseComponents(Branch $branch, $item, array $input, ?CarbonInterface $pricedAt, string $channel): array
    {
        $sent = $input['components'] ?? null;
        if (! $item->isCombo()) {
            if ($sent) {
                throw new RuleViolation('combo_selection_invalid', "{$item->name} is not a combo.", 422);
            }

            return [];
        }
        $groups = $item->comboGroups;
        if ($sent === null) {
            $sent = $groups->flatMap(fn ($g) => $g->choices->where('is_default', true)
                ->map(fn ($c) => ['group_id' => $g->id, 'item_variant_id' => $c->item_variant_id]))->values()->all();
        }

        $details = [];
        $picked = [];
        $seen = [];
        foreach ($sent as $k => $row) {
            $group = $groups->firstWhere('id', $row['group_id'] ?? null);
            $choice = $group?->choices->firstWhere('item_variant_id', $row['item_variant_id'] ?? null);
            if (! $choice) {
                $details["components.{$k}"] = 'This choice is not offered in that group.';

                continue;
            }
            if (isset($seen[$group->id.$choice->item_variant_id])) {
                $details["components.{$k}"] = 'This choice is picked twice.';

                continue;
            }
            $seen[$group->id.$choice->item_variant_id] = true;
            $picked[] = ['group' => $group, 'choice' => $choice, 'variant' => $choice->variant];
        }
        foreach ($groups as $group) {
            $n = count(array_filter($picked, fn ($p) => $p['group']->id === $group->id));
            if ($n < $group->min_select || $n > $group->max_select) {
                $details[$group->id] = $group->min_select === $group->max_select
                    ? "{$group->name}: choose {$group->min_select}." : "{$group->name}: choose {$group->min_select} to {$group->max_select}.";
            }
        }

        $variantIds = array_map(fn ($p) => $p['variant']->id, $picked);
        $closed = BranchMenuPrice::query()->where('branch_id', $branch->id)->whereIn('item_variant_id', $variantIds)
            ->where('is_available', false)->pluck('item_variant_id')->flip();
        $offSchedule = array_flip(app(MenuScheduleService::class)->unavailable($branch, array_map(fn ($p) => $p['variant']->menu_item_id, $picked), $pricedAt));
        foreach ($picked as $p) {
            $v = $p['variant'];
            if ($v->item->isCombo() || $v->item->archived_at !== null || $v->item->category?->archived_at !== null || ! $v->is_active || $closed->has($v->id)) {
                $details[$p['group']->id] = "{$v->item->name} is not available.";
            } elseif (! $v->item->onChannel($channel)) {
                $details[$p['group']->id] = "{$v->item->name} is not offered on this channel.";
            } elseif (isset($offSchedule[$v->menu_item_id])) {
                $details[$p['group']->id] = "{$v->item->name} is not available at this time.";
            }
        }
        if ($details) {
            throw new RuleViolation('combo_selection_invalid', "Check the choices for {$item->name}.", 422, ['groups' => $details]);
        }

        return $picked;
    }

    /** M3 D9: every linked live group within min..max; options must be active and linked to the item. */
    private function chooseModifiers($item, array $optionIds): array
    {
        $chosen = [];
        $byGroup = [];
        $groups = $item->modifierGroups->whereNull('archived_at');

        foreach ($optionIds as $id) {
            $group = $groups->first(fn ($g) => $g->options->contains('id', $id));
            $option = $group?->options->firstWhere('id', $id);
            if (! $option || ! $option->is_active) {
                throw new RuleViolation('modifier_selection_invalid', "A chosen option is not offered on {$item->name}.");
            }
            $chosen[] = ['group' => $group, 'option' => $option];
            $byGroup[$group->id] = ($byGroup[$group->id] ?? 0) + 1;
        }
        foreach ($groups as $group) {
            $n = $byGroup[$group->id] ?? 0;
            if ($n < $group->min_select || $n > $group->max_select) {
                throw new RuleViolation('modifier_selection_invalid', "{$group->name}: choose {$group->min_select} to {$group->max_select}.");
            }
        }

        return $chosen;
    }

    // ---- Totals ----

    /** Money columns are numeric(12,2): refuse anything bigger with a 422 instead of a database overflow (500). */
    public static function guardAmount(BigDecimal $amount, string $what): void
    {
        if ($amount->isGreaterThan(Money::MAX)) {
            throw new RuleViolation('amount_too_large', "{$what} is more than the largest amount the system can hold.");
        }
    }

    /** Active tax profiles of the branch, by id. */
    public function profiles(Branch $branch): array
    {
        return TaxProfile::query()->where('branch_id', $branch->id)->where('is_active', true)->get()->keyBy('id')->all();
    }

    public function calculate(Branch $branch, Order $order): array
    {
        // M10b H5: QR lines waiting for approval are not on the total (rejected ones are soft-deleted).
        $lines = $order->lines()->whereNull('voided_at')->whereNotNull('approved_at')->get()->keyBy('id');
        $result = $this->calculator->calculate(
            // งc3: the promotion is a line discount, so service charge and tax apply to the price after it.
            $lines->map(fn (OrderLine $l) => ['gross' => $l->line_subtotal,
                'line_discount' => Money::of($l->line_discount_amount)->plus(Money::of($l->promotion_discount ?? '0')),
                'tax_profile_ids' => $l->tax_profile_ids ?? []])->all(),
            $this->profiles($branch),
            $order->order_type,
            ['type' => $order->discount_type, 'value' => $order->discount_value, 'loyalty' => $order->loyalty_discount ?? '0'],
        );
        $result['models'] = $lines;
        $result['totals']['promotion_total'] = Money::round(Money::sum($lines->map(fn (OrderLine $l) => Money::of($l->promotion_discount ?? '0'))->all()));
        // M10c c1.2: the delivery fee is its own untaxed bill line, added after tax.
        $fee = Money::round(Money::of($order->delivery_fee ?? '0'));
        $result['totals']['delivery_fee'] = $fee;
        $result['totals']['grand_total'] = Money::round(Money::of($result['totals']['grand_total'])->plus($fee));

        return $result;
    }

    /** Estimate totals on an open order (ยง5.1). */
    public function refreshTotals(Branch $branch, Order $order): array
    {
        $result = $this->calculate($branch, $order);
        foreach (['subtotal', 'discount_total', 'service_charge_total', 'tax_total', 'grand_total'] as $k) {
            self::guardAmount(Money::of($result['totals'][$k]), 'The order total');
            $order->{$k} = (string) $result['totals'][$k];
        }

        return $result;
    }

    // ---- Permission helpers ----

    public function authorize(User $user, string $code, Branch $branch): void
    {
        $this->access->authorizeBranch($user, $code, $branch);
    }

    public function allows(User $user, string $code, Branch $branch): bool
    {
        return $this->access->allows($user, $code, $branch->business_id, $branch->id);
    }

    /** D8: above the limit needs pos.discount.approve (403), not a rule code. */
    public function authorizeDiscount(User $user, Branch $branch, BigDecimal $amount, BigDecimal $base): void
    {
        if ($base->isZero()) {
            return;
        }
        $limit = Money::of(config('rms.pos.discount_approval_percent', 10));
        $percent = $amount->multipliedBy(100)->dividedBy($base, 4, RoundingMode::HalfUp);
        if ($percent->isGreaterThan($limit) && ! $this->allows($user, 'pos.discount.approve', $branch)) {
            throw new AuthorizationException('Discounts above '.$limit.'% need approval.');
        }
    }

    /**
     * D8 on the whole order: line discounts + order discount together, as a percent of the subtotal.
     * Raising that above the limit (by stacking discounts or voiding lines under a fixed discount) needs pos.discount.approve.
     */
    public function guardOrderDiscount(User $user, Branch $branch, array $before, array $after): void
    {
        // งc3: promotions are the business's own prices, not a cashier discount, so they are left out of D8.
        $percent = function (array $t) {
            $promo = Money::of($t['promotion_total'] ?? '0');
            $base = Money::of($t['subtotal'])->minus($promo);

            // M12a: a loyalty redemption is the customer's own points, not a cashier discount.
            return $base->isZero() ? BigDecimal::zero()
                : Money::of($t['discount_total'])->minus($promo)->minus(Money::of($t['loyalty_total'] ?? '0'))->multipliedBy(100)->dividedBy($base, 4, RoundingMode::HalfUp);
        };
        $limit = Money::of(config('rms.pos.discount_approval_percent', 10));
        $new = $percent($after);
        if ($new->isGreaterThan($limit) && $new->isGreaterThan($percent($before)) && ! $this->allows($user, 'pos.discount.approve', $branch)) {
            throw new AuthorizationException('Discounts above '.$limit.'% of the order need approval.');
        }
    }
}
