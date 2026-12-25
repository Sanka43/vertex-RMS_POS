<?php

namespace App\Modules\Qr;

use App\Modules\Business\Branch;
use App\Modules\Menu\BranchMenuPrice;
use App\Modules\Menu\ComboController;
use App\Modules\Menu\MenuCategory;
use App\Modules\Menu\MenuImageService;
use App\Modules\Menu\MenuScheduleService;
use App\Modules\Pos\Money;
use App\Modules\Pos\OrderLine;
use App\Modules\Promotions\PromotionEngine;
use App\Modules\Tables\DiningTable;
use Illuminate\Support\Collection;

/**
 * JSON shapes. Public ones are an allow-list (docs/m10b-security.md §8): never cost, stock, sku, user, tenant/branch/table/order ids.
 * tests/Security/M10b snapshot locks the public key set.
 */
class QrPresenter
{
    // ---- Public ----

    public function menu(Branch $branch, DiningTable $table): array
    {
        return [
            'branch' => ['name' => $branch->name, 'currency' => $branch->currency, 'open' => $branch->status === 'active'],
            'table' => ['name' => $table->code],
            'categories' => $this->categories($branch, 'qr'),
        ];
    }

    /** Public menu categories for one channel (`qr`, M13b `online`): active, scheduled-now items with branch prices and availability. */
    public function categories(Branch $branch, string $channel): array
    {
        $prices = BranchMenuPrice::query()->where('branch_id', $branch->id)->get()->keyBy('item_variant_id');
        $categories = MenuCategory::query()->where('business_id', $branch->business_id)->whereNull('archived_at')
            ->with(['items' => fn ($q) => $q->whereNull('archived_at')->whereJsonContains('channels', $channel)->orderBy('sort_order')->orderBy('name')
                ->with(['variants', 'modifierGroups.options', 'comboGroups.choices.variant.item'])])
            ->orderBy('sort_order')->orderBy('name')->get();
        // M10c §c3: what a promotion running now would take off one unit (the server still decides when the line is added).
        // M10c §c7: items outside their schedule are hidden from the public menu.
        $off = array_flip(app(MenuScheduleService::class)->unavailable($branch, $categories->flatMap->items->pluck('id')->all()));
        $categories->each(fn ($c) => $c->setRelation('items', $c->items->reject(fn ($i) => isset($off[$i->id]))->values()));
        $items = $categories->flatMap->items;
        $promotions = new PromotionEngine($branch, $items->pluck('id')->all(), $categories->pluck('id')->all());

        return $categories->map(fn ($c) => [
            'id' => $c->id, 'name' => $c->name,
            'items' => $c->items->map(function ($item) use ($prices, $promotions) {
                $variants = $item->variants->where('is_active', true)->map(function ($v) use ($prices, $promotions, $item) {
                    $price = Money::of($prices->get($v->id)?->price ?? $v->base_price);
                    $promo = $promotions->best($item->id, $item->category_id, $price, 1);

                    return [
                        'id' => $v->id, 'name' => $v->name, 'price' => Money::str($price),
                        'available' => $prices->get($v->id)?->is_available ?? true,
                        'promotion' => $promo ? ['name' => $promo['promotion']->name, 'price' => Money::str($price->minus($promo['discount']))] : null,
                    ];
                })->values();

                return [
                    'id' => $item->id, 'name' => $item->name, 'description' => $item->description, 'photo_url' => MenuImageService::url($item->image_path), 'image_url' => MenuImageService::url($item->image_path), 'thumb_url' => MenuImageService::url($item->thumb_path),
                    'available' => $variants->contains('available', true),
                    'variants' => $variants->all(),
                    // M10d d4.10: the same picker as POS; component names only, upgrades as price.
                    'kind' => $item->kind ?? 'item',
                    'combo_groups' => $item->isCombo() ? collect(ComboController::present($item))->map(fn ($g) => [
                        'id' => $g['id'], 'name' => $g['name'], 'min_select' => $g['min_select'], 'max_select' => $g['max_select'],
                        'choices' => array_map(fn ($c) => ['item_variant_id' => $c['item_variant_id'], 'name' => $c['name'], 'variant_name' => $c['variant_name'],
                            'price' => Money::str($c['price_delta']), 'is_default' => $c['is_default']], $g['choices']),
                    ])->all() : [],
                    'modifier_groups' => $item->modifierGroups->whereNull('archived_at')->map(fn ($g) => [
                        'id' => $g->id, 'name' => $g->name, 'min_select' => $g->min_select, 'max_select' => $g->max_select,
                        'options' => $g->options->where('is_active', true)->map(fn ($o) => ['id' => $o->id, 'name' => $o->name,
                            'price' => Money::str($o->price_delta)])->values()->all(),
                    ])->values()->all(),
                ];
            })->values()->all(),
        ])->filter(fn ($c) => $c['items'])->values()->all();
    }

    public function submitted(QrOrder $qrOrder, string $submitId): array
    {
        $lines = $qrOrder->lines;

        return [
            'submit_id' => $submitId,
            'status' => $lines->every(fn ($l) => $l->approved_at !== null) ? 'approved' : 'pending',
            'lines' => $lines->map(fn (OrderLine $l) => $this->publicLine($l))->values()->all(),
            'total' => Money::str(Money::sum($lines->map(fn ($l) => Money::of($l->line_subtotal)))),
        ];
    }

    /** Own lines of this phone with their status, and the running total of approved ones (§8). */
    public function status(QrSession $session, DiningTable $table, Collection $lines): array
    {
        $live = $lines->filter(fn (OrderLine $l) => $l->deleted_at === null && $l->voided_at === null && $l->approved_at !== null);

        return [
            'table' => ['name' => $table->code],
            'session' => ['open' => $session->isOpen() && $session->closed_at === null],
            'lines' => $lines->map(fn (OrderLine $l) => $this->publicLine($l))->values()->all(),
            'approved_total' => Money::str(Money::sum($live->map(fn ($l) => Money::of($l->line_subtotal)))),
        ];
    }

    /** M10c §c1.8: id, rolled-up status and line count of each order this session sent. No prices or names of other guests. */
    public function sessionOrders(Collection $orders): array
    {
        return $orders->map(function (QrOrder $o) {
            $statuses = $o->lines->map(fn (OrderLine $l) => self::lineStatus($l))->unique();
            $status = collect(['pending', 'preparing', 'approved', 'served'])->first(fn ($s) => $statuses->contains($s)) ?? 'rejected';

            return ['id' => $o->id, 'status' => $status, 'line_count' => $o->lines->count(), 'created_at' => $o->created_at?->toIso8601String()];
        })->values()->all();
    }

    public static function lineStatus(OrderLine $l): string
    {
        return match (true) {
            $l->deleted_at !== null || $l->voided_at !== null || $l->kitchen_status === 'cancelled' => 'rejected',
            $l->approved_at === null => 'pending',
            in_array($l->kitchen_status, ['sent', 'preparing', 'ready'], true) => 'preparing',
            $l->kitchen_status === 'served' => 'served',
            default => 'approved',
        };
    }

    private function publicLine(OrderLine $l): array
    {
        return [
            'id' => $l->id, 'name' => $l->item_name, 'variant' => $l->variant_name, 'qty' => (int) $l->quantity,
            'modifiers' => $l->modifiers->pluck('option_name')->values()->all(), 'components' => $l->components->pluck('name')->values()->all(), 'note' => $l->note,
            'price' => Money::str($l->line_subtotal), 'status' => self::lineStatus($l),
            'promotion' => $l->promotion_id === null ? null : ['name' => $l->promotion_name, 'discount' => Money::str($l->promotion_discount)],
            'reason' => $l->deleted_at !== null ? $l->rejected_reason : ($l->voided_at !== null ? 'Removed by staff' : null),
        ];
    }

    public function serviceRequest(QrServiceRequest $r): array
    {
        return ['id' => $r->id, 'type' => $r->type, 'status' => $r->status, 'created_at' => $r->created_at->toIso8601String()];
    }

    // ---- Staff ----

    public function token(QrToken $t, ?string $plain = null): array
    {
        $t->loadMissing('table');

        return array_filter([
            'id' => $t->id, 'table_id' => $t->table_id, 'table_code' => $t->table?->code, 'active' => $t->active,
            'created_at' => $t->created_at?->toIso8601String(), 'deactivated_at' => $t->deactivated_at?->toIso8601String(),
            'deactivated_reason' => $t->deactivated_reason,
            'token' => $plain, 'url' => $plain ? rtrim((string) config('app.url'), '/').'/q/'.rawurlencode($plain) : null,
        ], fn ($v, $k) => $v !== null || ! in_array($k, ['token', 'url'], true), ARRAY_FILTER_USE_BOTH);
    }

    public function inboxCard(QrOrder $q): array
    {
        $pending = $q->lines->filter(fn ($l) => $l->approved_at === null && $l->deleted_at === null);

        return [
            'id' => $q->id, 'order_id' => $q->order_id, 'table_id' => $q->table_id, 'table_code' => $q->table?->code,
            'qr_session_id' => $q->qr_session_id, 'created_at' => $q->created_at->toIso8601String(),
            'expires_at' => $q->created_at->copy()->addMinutes(QrService::EXPIRE_MINUTES)->toIso8601String(),
            'lines' => $pending->map(fn (OrderLine $l) => [
                'id' => $l->id, 'item_name' => $l->item_name, 'variant_name' => $l->variant_name, 'quantity' => (int) $l->quantity,
                'modifiers' => $l->modifiers->pluck('option_name')->values()->all(), 'components' => $l->components->pluck('name')->values()->all(), 'note' => $l->note, 'line_subtotal' => Money::str($l->line_subtotal),
            ])->values()->all(),
            'total' => Money::str(Money::sum($pending->map(fn ($l) => Money::of($l->line_subtotal)))),
        ];
    }

    public function decided(QrOrder $q): array
    {
        $q->load('lines');

        return ['id' => $q->id, 'order_id' => $q->order_id, 'lines' => $q->lines->map(fn (OrderLine $l) => [
            'id' => $l->id, 'status' => self::lineStatus($l), 'approved_at' => $l->approved_at?->toIso8601String(),
            'rejected_reason' => $l->rejected_reason, 'expired_at' => $l->expired_at?->toIso8601String(),
        ])->values()->all()];
    }

    public function staffRequest(QrServiceRequest $r): array
    {
        $r->loadMissing('table');

        return ['id' => $r->id, 'type' => $r->type, 'status' => $r->status, 'table_id' => $r->table_id, 'table_code' => $r->table?->code,
            'created_at' => $r->created_at->toIso8601String(), 'handled_at' => $r->handled_at?->toIso8601String(), 'handled_by' => $r->handled_by];
    }
}
