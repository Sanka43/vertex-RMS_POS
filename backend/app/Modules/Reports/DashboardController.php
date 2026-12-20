<?php

namespace App\Modules\Reports;

use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Core\Licensing\Entitlements;
use App\Core\Tenant\TenantManager;
use App\Modules\Business\Branch;
use App\Modules\Inventory\InventoryService;
use App\Modules\Pos\Money;
use App\Modules\Pos\PosService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Owner/manager dashboard (docs/m8-spec.md "Dashboard"). Uses the same definitions as the reports (ReportQueries);
 * the client polls every 60 s (decision 8). Comparisons are (today − base) / base, null when the base is 0.
 */
class DashboardController
{
    public function __construct(private Access $access, private PosService $pos) {}

    /** Headline numbers for one branch and one business/local date. */
    private function headline(string $branchId, string $date): array
    {
        $sales = ReportQueries::sales([$branchId], $date, $date)[0] ?? null;
        $refunds = Money::sum(array_map(fn ($r) => $r->refunds, ReportQueries::refunds([$branchId], $date, $date)));
        $paid = Money::sum(array_map(fn ($r) => $r->amount, ReportQueries::payments([$branchId], $date, $date)));
        $orders = (int) ($sales->orders ?? 0);
        $billed = Money::of($sales->total_billed ?? '0');

        return ['orders' => $orders, 'total_billed' => Money::str($billed),
            'average_bill' => $orders ? (string) $billed->dividedBy($orders, 2, RoundingMode::HalfUp) : '0.00',
            'refunds' => Money::str($refunds), 'net_collected' => Money::str($paid->minus($refunds))];
    }

    private static function change(array $now, array $base): array
    {
        $out = [];
        foreach (['orders', 'total_billed', 'net_collected'] as $k) {
            $b = BigDecimal::of((string) $base[$k]);
            $out[$k] = $b->isZero() ? null : (string) BigDecimal::of((string) $now[$k])->minus($b)->dividedBy($b, 4, RoundingMode::HalfUp);
        }

        return $out;
    }

    private function hourly(string $branchId, string $date): array
    {
        $rows = ReportQueries::select("
            SELECT extract(hour FROM (coalesce(o.closed_at, o.opened_at) AT TIME ZONE br.timezone))::int AS hour, count(DISTINCT o.id) AS orders,
                   sum(b.grand_total) AS total_billed
            FROM orders o JOIN branches br ON br.id = o.branch_id JOIN bills b ON b.order_id = o.id AND b.status <> 'void'
            WHERE o.branch_id = ? AND o.business_date = ? AND ".ReportQueries::PAID.' GROUP BY 1', [$branchId, $date]);

        return collect($rows)->mapWithKeys(fn ($r) => [$r->hour => ['orders' => (int) $r->orders, 'total_billed' => Money::str($r->total_billed)]])->all();
    }

    public function show(Request $request, TenantManager $tenants, Entitlements $entitlements, InventoryService $inventory): JsonResponse
    {
        $user = $request->user();
        $permitted = $this->access->branchIds($user, 'dashboard.view');
        $id = $request->validate(['branch_id' => ['nullable', 'uuid']])['branch_id'] ?? null;
        if ($id !== null && ! in_array($id, $permitted, true)) {
            throw new AuthorizationException;
        }
        $branch = $id ? Branch::query()->findOrFail($id) : Branch::query()->whereIn('id', $permitted)->orderBy('name')->first();
        if (! $branch) {
            throw new AuthorizationException;
        }
        $today = CarbonImmutable::parse($this->pos->businessDate($branch));
        $d = fn (CarbonImmutable $c) => $c->toDateString();
        $now = $this->headline($branch->id, $d($today));

        $hoursToday = $this->hourly($branch->id, $d($today));
        $hoursLastWeek = $this->hourly($branch->id, $d($today->subWeek()));
        $hourly = [];
        for ($h = 0; $h < 24; $h++) {
            $hourly[] = ['hour' => $h, 'today' => $hoursToday[$h] ?? ['orders' => 0, 'total_billed' => '0.00'],
                'last_week' => $hoursLastWeek[$h] ?? ['orders' => 0, 'total_billed' => '0.00']];
        }
        $db = DB::connection('tenant');
        $open = $db->table('orders')->where('branch_id', $branch->id)->whereIn('status', ['open', 'billed'])
            ->selectRaw("count(*) FILTER (WHERE status = 'open') AS open, count(*) FILTER (WHERE status = 'billed') AS billed, min(opened_at) AS oldest")->first();

        $lowStock = null;
        if ($entitlements->allows($tenants->current(), 'inventory') && $this->access->allows($user, 'inventory.view', $branch->business_id, $branch->id)) {
            $lowStock = $inventory->stockQuery($branch)->whereRaw(InventoryService::LOW_SQL)->count();
        }
        $top = array_slice(ReportQueries::items([$branch->id], $d($today), $d($today)), 0, 1000);
        usort($top, fn ($a, $b) => BigDecimal::of((string) $b->quantity)->compareTo((string) $a->quantity) ?: strcmp($a->item_name, $b->item_name));

        return ApiResponse::ok([
            'branch_id' => $branch->id, 'branch_name' => $branch->name, 'business_date' => $d($today), 'timezone' => $branch->timezone,
            'today' => $now,
            'vs_yesterday' => self::change($now, $this->headline($branch->id, $d($today->subDay()))),
            'vs_same_weekday_last_week' => self::change($now, $this->headline($branch->id, $d($today->subWeek()))),
            'by_method' => collect(ReportQueries::payments([$branch->id], $d($today), $d($today)))
                ->map(fn ($p) => ['method' => $p->method, 'payment_count' => (int) $p->payment_count, 'amount' => Money::str($p->amount)])->sortBy('method')->values()->all(),
            'hourly' => $hourly,
            'top_items' => array_map(fn ($r) => ['item_name' => $r->item_name, 'variant_name' => $r->variant_name,
                'quantity' => (string) BigDecimal::of((string) $r->quantity)->toScale(3), 'net' => Money::str($r->net)], array_slice(array_values(array_filter($top, fn ($r) => BigDecimal::of((string) $r->quantity)->isPositive())), 0, 5)),
            'open_orders' => ['open' => (int) $open->open, 'billed' => (int) $open->billed,
                'oldest_open_minutes' => $open->oldest ? (int) CarbonImmutable::parse($open->oldest)->diffInMinutes(now(), true) : null],
            'low_stock_count' => $lowStock,
            'offline_review' => [
                'rejected' => $db->table('offline_sync_events')->where('branch_id', $branch->id)->where('status', 'rejected')->whereNull('dismissed_at')->count(),
                'conflicts' => $db->table('offline_sync_conflicts')->where('branch_id', $branch->id)->where('resolution_status', 'open')->count(),
            ],
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /** Headline numbers per permitted branch: today plus the last 7 days for sparklines. */
    public function branches(Request $request): JsonResponse
    {
        $out = [];
        foreach (Branch::query()->whereIn('id', $this->access->branchIds($request->user(), 'dashboard.view'))->orderBy('name')->get() as $branch) {
            $today = CarbonImmutable::parse($this->pos->businessDate($branch));
            $from = $today->subDays(6)->toDateString();
            $sales = collect(ReportQueries::sales([$branch->id], $from, $today->toDateString()))->keyBy(fn ($r) => (string) $r->period);
            $days = [];
            for ($i = 6; $i >= 0; $i--) {
                $day = $today->subDays($i)->toDateString();
                $days[] = ['date' => $day, 'orders' => (int) ($sales[$day]->orders ?? 0), 'total_billed' => Money::str($sales[$day]->total_billed ?? '0')];
            }
            $out[] = ['branch_id' => $branch->id, 'branch_name' => $branch->name, 'business_date' => $today->toDateString(),
                'today' => $this->headline($branch->id, $today->toDateString()), 'last_7_days' => $days];
        }

        return ApiResponse::ok($out, 'OK', 200, ['generated_at' => now()->toIso8601String()]);
    }
}
