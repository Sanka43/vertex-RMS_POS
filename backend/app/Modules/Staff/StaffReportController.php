<?php

namespace App\Modules\Staff;

use App\Core\Authorization\Access;
use App\Core\Http\ApiResponse;
use App\Modules\Business\Branch;
use App\Modules\Pos\Money;
use App\Modules\Reports\Csv;
use App\Modules\Reports\ReportQueries;
use App\Modules\Reports\ReportScope;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Staff performance report (decision 8) and payroll CSV (decision 9). */
class StaffReportController
{
    public function __construct(private Access $access, private StaffService $staff) {}

    /**
     * Per employee with a linked login (plus unlinked logins that took orders): paid orders opened, net sales (billed − refunds),
     * avg bill, void lines, refunds, discounts, cash-up variance of closed shifts, hours worked (closed attendance at these branches).
     */
    public function performance(Request $request): Response
    {
        $scope = ReportScope::from($request, $this->access);
        $in = ReportQueries::in($scope->branchIds);
        $b = $scope->branchIds;
        $range = ReportQueries::rangeArgs($scope->from, $scope->to);
        $rows = [];
        $blank = ['orders' => 0, 'billed' => '0', 'discounts' => '0', 'void_lines' => 0, 'refund_count' => 0, 'refunds' => '0', 'cash_variance' => '0', 'minutes' => 0];
        $put = function (array $found, string $key) use (&$rows, $blank) {
            foreach ($found as $r) {
                $r = (array) $r;
                $rows[$r[$key]] = array_merge($rows[$r[$key]] ?? $blank, array_diff_key($r, [$key => 1]));
            }
        };
        $put(ReportQueries::select("SELECT o.opened_by AS user_id, count(DISTINCT o.id) AS orders, sum(b.grand_total) AS billed, sum(b.discount_total) AS discounts
            FROM orders o JOIN bills b ON b.order_id = o.id AND b.status <> 'void' WHERE o.branch_id IN {$in} AND o.business_date BETWEEN ? AND ? AND ".ReportQueries::PAID.'
            GROUP BY 1', [...$b, $scope->from, $scope->to]), 'user_id');
        $put(ReportQueries::select("SELECT ol.voided_by AS user_id, count(*) AS void_lines FROM order_lines ol JOIN orders o ON o.id = ol.order_id
            JOIN branches br ON br.id = o.branch_id WHERE ol.voided_at IS NOT NULL AND o.branch_id IN {$in} AND ".ReportQueries::localRange('ol.voided_at').' GROUP BY 1', [...$b, ...$range]), 'user_id');
        $put(ReportQueries::select("SELECT r.refunded_by AS user_id, count(*) AS refund_count, sum(r.amount) AS refunds FROM refunds r JOIN branches br ON br.id = r.branch_id
            WHERE r.branch_id IN {$in} AND ".ReportQueries::localRange('r.refunded_at').' GROUP BY 1', [...$b, ...$range]), 'user_id');
        $put(ReportQueries::select("SELECT s.user_id, sum(s.variance) AS cash_variance FROM shifts s JOIN branches br ON br.id = s.branch_id
            WHERE s.status = 'closed' AND s.branch_id IN {$in} AND ".ReportQueries::localRange('s.opened_at').' GROUP BY 1', [...$b, ...$range]), 'user_id');
        $rows = array_filter($rows, fn ($r, $k) => $k !== '', ARRAY_FILTER_USE_BOTH);

        $employees = Employee::query()->whereNotNull('user_id')->whereIn('user_id', array_keys($rows))->get()->keyBy('user_id');
        $minutes = ReportQueries::select("SELECT a.employee_id, sum(extract(epoch FROM a.clock_out_at - a.clock_in_at)) / 60 AS minutes FROM attendance_records a
            JOIN branches br ON br.id = a.branch_id WHERE a.clock_out_at IS NOT NULL AND a.branch_id IN {$in} AND ".ReportQueries::localRange('a.clock_in_at').' GROUP BY 1', [...$b, ...$range]);
        $byEmployee = Employee::query()->whereIn('id', array_column(array_map(fn ($m) => (array) $m, $minutes), 'employee_id'))->get()->keyBy('id');
        foreach ($minutes as $m) {
            $e = $byEmployee[$m->employee_id];
            $key = $e->user_id ?? 'employee:'.$e->id;
            $rows[$key] = array_merge($rows[$key] ?? $blank, ['minutes' => (int) round((float) $m->minutes)]);
            $employees[$key] ??= $e;
        }
        $users = DB::connection('tenant')->table('users')->whereIn('id', array_filter(array_keys($rows), fn ($k) => ! str_starts_with($k, 'employee:')))->pluck('name', 'id');

        $out = [];
        foreach ($rows as $key => $r) {
            $e = $employees[$key] ?? null;
            $userId = str_starts_with($key, 'employee:') ? null : $key;
            $billed = Money::of($r['billed'] ?? '0');
            $refunds = Money::of($r['refunds'] ?? '0');
            $orders = (int) $r['orders'];
            $out[] = ['employee_id' => $e?->id, 'employee_code' => $e?->employee_code, 'user_id' => $userId, 'name' => $e?->name() ?? ($users[$userId] ?? null),
                'orders' => $orders, 'net_sales' => Money::str($billed->minus($refunds)),
                'avg_bill' => $orders > 0 ? (string) $billed->dividedBy($orders, 2, RoundingMode::HalfUp) : '0.00',
                'discounts' => Money::str($r['discounts'] ?? '0'), 'void_lines' => (int) $r['void_lines'], 'refund_count' => (int) $r['refund_count'],
                'refunds' => Money::str($refunds), 'cash_variance' => Money::str($r['cash_variance'] ?? '0'),
                'hours' => (string) BigDecimal::of($r['minutes'])->dividedBy(60, 2, RoundingMode::HalfUp)];
        }
        usort($out, fn ($a, $b) => strcmp((string) $a['name'], (string) $b['name']));
        $def = 'Per staff member: paid orders they opened (business date), net sales = billed − their refunds, avg bill = billed ÷ orders, '
            .'voided lines, refunds, discounts, cash-up variance of their closed shifts, hours from closed attendance (local date of clock-in).';
        if ($scope->csv) {
            $names = Branch::query()->whereIn('id', $b)->pluck('name', 'id');

            return Csv::download("staff-performance_{$scope->from}_{$scope->to}.csv", ['branches' => array_map(fn ($id) => $names[$id], $b)] + $scope->filters, $out);
        }

        return ApiResponse::ok(['rows' => $out], 'OK', 200, ['definition' => $def, 'timezone' => $scope->timezone(), 'filters' => $scope->filters]);
    }

    /**
     * Payroll CSV (decision 9) for one branch and period: employee, hours regular/overtime, rate, gross estimate.
     * Overtime = timesheet overtime minutes; gross = regular × rate + overtime × rate × rms.staff.overtime_multiplier. No tax or EPF.
     * Open records are excluded and counted in the filter line.
     */
    public function payroll(Request $request, Branch $branch): Response
    {
        $user = $request->user();
        $this->access->authorizeBranch($user, 'attendance.manage', $branch);
        $this->access->authorizeBranch($user, 'staff.pay.view', $branch);
        [$from, $to] = AttendanceController::period($request);
        $mult = BigDecimal::of((string) config('rms.staff.overtime_multiplier'));
        $sheet = $this->staff->timesheet($branch, $from, $to);
        $agg = [];
        $open = 0;
        foreach ($sheet as $r) {
            if ($r['worked_minutes'] === null) {
                $open++;

                continue;
            }
            $agg[$r['employee_id']] ??= ['worked' => 0, 'ot' => 0];
            $agg[$r['employee_id']]['worked'] += $r['worked_minutes'];
            $agg[$r['employee_id']]['ot'] += $r['overtime_minutes'];
        }
        $employees = Employee::query()->whereIn('id', array_keys($agg))->orderBy('employee_code')->get();
        $rows = [];
        foreach ($employees as $e) {
            $a = $agg[$e->id];
            $reg = BigDecimal::of($a['worked'] - $a['ot'])->dividedBy(60, 2, RoundingMode::HalfUp);
            $ot = BigDecimal::of($a['ot'])->dividedBy(60, 2, RoundingMode::HalfUp);
            $rate = $e->hourly_rate === null ? null : BigDecimal::of($e->hourly_rate);
            $rows[] = ['employee_code' => $e->employee_code, 'name' => $e->name(), 'job_title' => $e->job_title, 'regular_hours' => (string) $reg,
                'overtime_hours' => (string) $ot, 'hourly_rate' => $rate ? Money::str($rate) : '',
                'gross_estimate' => $rate ? Money::str($reg->multipliedBy($rate)->plus($ot->multipliedBy($rate)->multipliedBy($mult))) : ''];
        }
        $tz = $branch->timezone ?: config('rms.default_timezone', 'Asia/Colombo');

        return Csv::download("payroll_{$from->setTimezone($tz)->toDateString()}_{$to->setTimezone($tz)->subDay()->toDateString()}.csv",
            ['from' => $from->setTimezone($tz)->toDateString(), 'to' => $to->setTimezone($tz)->subDay()->toDateString(),
                'branches' => [$branch->name.' (open clock-ins excluded: '.$open.'; overtime x'.$mult.'; no tax/EPF)']], $rows);
    }
}
