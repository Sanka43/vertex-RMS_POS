<?php

namespace App\Modules\Integrations;

use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use App\Modules\Business\Branch;
use App\Modules\Pos\Money;
use App\Modules\Qr\QrPresenter;
use App\Modules\Reports\ReportQueries;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Read-only public API v1 (docs/m14-spec.md "b. API"). Keys are tenant-wide; no customer names, phones or addresses are returned.
 * Money as 2-decimal strings; dates are business dates; ranges at most 366 days.
 */
class PublicApiController
{
    private const ORDER_COLS = ['o.id', 'o.branch_id', 'o.order_number', 'o.business_date', 'o.order_type', 'o.status', 'o.subtotal', 'o.discount_total',
        'o.service_charge_total', 'o.tax_total', 'o.grand_total', 'o.paid_total', 'o.refunded_total', 'o.currency_code', 'o.opened_at', 'o.closed_at'];

    public function orders(Request $request): JsonResponse
    {
        [$from, $to, $branches] = $this->range($request);
        $data = $request->validate(['status' => ['nullable', 'in:open,billed,paid,cancelled'], 'page' => ['nullable', 'integer', 'min:1']]);
        $page = DB::connection('tenant')->table('orders as o')->whereIn('o.branch_id', $branches)->whereBetween('o.business_date', [$from, $to])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('o.status', $s))
            ->orderBy('o.business_date')->orderBy('o.id')->select(self::ORDER_COLS)->selectRaw(ReportQueries::CHANNEL.' AS channel')
            ->paginate(100);

        return ApiResponse::ok(array_map(fn ($o) => $this->order($o), $page->items()), 'OK', 200,
            ['page' => $page->currentPage(), 'per_page' => 100, 'total' => $page->total(), 'from' => $from, 'to' => $to]);
    }

    public function order(object|string $o): array|JsonResponse
    {
        if (is_string($o)) {
            $row = DB::connection('tenant')->table('orders as o')->where('o.id', $o)->select(self::ORDER_COLS)->selectRaw(ReportQueries::CHANNEL.' AS channel')->first();
            if (! $row) {
                return ApiResponse::error('not_found', 'Order not found.', 404);
            }
            $lines = DB::connection('tenant')->table('order_lines')->where('order_id', $o)->orderBy('created_at')->orderBy('id')
                ->get(['id', 'item_name', 'variant_name', 'quantity', 'unit_price', 'line_subtotal', 'kitchen_status', 'voided_at']);

            return ApiResponse::ok($this->order($row) + ['lines' => $lines->map(fn ($l) => ['id' => $l->id, 'item_name' => $l->item_name,
                'variant_name' => $l->variant_name, 'quantity' => (string) $l->quantity, 'unit_price' => Money::str(Money::of($l->unit_price)),
                'line_subtotal' => Money::str(Money::of($l->line_subtotal)), 'kitchen_status' => $l->kitchen_status, 'voided' => $l->voided_at !== null])->all()]);
        }
        $m = fn ($v) => Money::str(Money::of($v));

        return ['id' => $o->id, 'branch_id' => $o->branch_id, 'order_number' => $o->order_number, 'business_date' => (string) $o->business_date,
            'order_type' => $o->order_type, 'status' => $o->status, 'channel' => $o->channel, 'currency' => $o->currency_code,
            'subtotal' => $m($o->subtotal), 'discount_total' => $m($o->discount_total), 'service_charge_total' => $m($o->service_charge_total),
            'tax_total' => $m($o->tax_total), 'grand_total' => $m($o->grand_total), 'paid_total' => $m($o->paid_total), 'refunded_total' => $m($o->refunded_total),
            'opened_at' => $o->opened_at, 'closed_at' => $o->closed_at];
    }

    public function show(string $order): JsonResponse
    {
        return $this->order($order);
    }

    public function menu(Request $request, QrPresenter $qr): JsonResponse
    {
        $data = $request->validate(['branch_id' => ['required', 'uuid'], 'channel' => ['nullable', 'in:pos,qr,online,kiosk']]);
        $branch = Branch::query()->find($data['branch_id']) ?? throw new RuleViolation('not_found', 'Branch not found.', 404);

        return ApiResponse::ok(['branch' => ['id' => $branch->id, 'name' => $branch->name], 'categories' => $qr->categories($branch, $data['channel'] ?? 'pos')]);
    }

    public function sales(Request $request): JsonResponse
    {
        [$from, $to, $branches] = $this->range($request);
        $rows = [];
        foreach (ReportQueries::sales($branches, $from, $to) as $r) {
            $rows[] = ['business_date' => (string) $r->period, 'branch_id' => $r->branch_id, 'orders' => (int) $r->orders,
                'gross' => Money::str(Money::of($r->gross)), 'discounts' => Money::str(Money::of($r->discounts)), 'net_sales' => Money::str(Money::of($r->net_sales)),
                'service_charge' => Money::str(Money::of($r->service_charge)), 'tax' => Money::str(Money::of($r->tax_exclusive)->plus(Money::of($r->tax_inclusive))),
                'total_billed' => Money::str(Money::of($r->total_billed))];
        }
        usort($rows, fn ($a, $b) => [$a['business_date'], $a['branch_id']] <=> [$b['business_date'], $b['branch_id']]);

        return ApiResponse::ok($rows, 'OK', 200, ['from' => $from, 'to' => $to]);
    }

    /** @return array{string, string, list<string>} */
    private function range(Request $request): array
    {
        $d = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'], 'branch_id' => ['nullable', 'uuid']]);
        if (CarbonImmutable::parse($d['from'])->diffInDays(CarbonImmutable::parse($d['to'])) > 365) {
            throw new RuleViolation('range_too_large', 'Ranges cover at most 366 days.', 422);
        }
        $branches = isset($d['branch_id']) ? Branch::query()->where('id', $d['branch_id'])->pluck('id')->all() : Branch::query()->pluck('id')->all();
        if ($branches === []) {
            throw new RuleViolation('not_found', 'Branch not found.', 404);
        }

        return [$d['from'], $d['to'], $branches];
    }
}
