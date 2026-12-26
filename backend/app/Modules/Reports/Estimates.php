<?php

namespace App\Modules\Reports;

use Carbon\CarbonImmutable;

/**
 * Rule-based estimates (docs/m14-spec.md "a. Reports", decision 6). Fixed rules so results are deterministic; no outside
 * service. Inputs are daily series keyed by local date (Y-m-d) => value string, or null for a day without a value
 * (no trade, or an average with no orders). Outputs are strings rounded to 2 dp; every block has estimate=true and method.
 */
final class Estimates
{
    public const TREND_METHOD = 'Least-squares slope over the daily values in range (at least 7 days); flat when the daily change is under 1% of the mean. Change compares the mean of the second half with the first half.';

    public const ANOMALY_METHOD = 'A day is flagged when it differs from the mean of the same weekday in the previous 4 weeks (traded days, at least 3) by more than 2 standard deviations.';

    public const FORECAST_METHOD = 'Each of the next 7 days is the mean of the same weekday over the last 4 weeks (traded days, at least 2); range is their min to max. No growth factor.';

    private static function fmt(?float $v): ?string
    {
        return $v === null ? null : number_format(round($v, 2), 2, '.', '');
    }

    /** @param array<string, ?string> $series in date order */
    public static function trend(array $series): array
    {
        $ys = array_values(array_map('floatval', array_filter($series, fn ($v) => $v !== null)));
        $n = count($ys);
        $out = ['estimate' => true, 'method' => self::TREND_METHOD, 'points' => $n, 'direction' => null, 'slope_per_day' => null, 'change_pct' => null];
        if ($n < 7) {
            return $out;
        }
        $mx = ($n - 1) / 2;
        $my = array_sum($ys) / $n;
        $num = $den = 0.0;
        foreach ($ys as $i => $y) {
            $num += ($i - $mx) * ($y - $my);
            $den += ($i - $mx) ** 2;
        }
        $slope = $num / $den;
        $half = intdiv($n, 2);
        $first = array_sum(array_slice($ys, 0, $half)) / $half;
        $second = array_sum(array_slice($ys, $n - $half)) / $half;

        return ['direction' => abs($slope) < 0.01 * abs($my) || $my == 0.0 && $slope == 0.0 ? 'flat' : ($slope > 0 ? 'up' : 'down'),
            'slope_per_day' => self::fmt($slope), 'change_pct' => $first == 0.0 ? null : self::fmt(($second - $first) / $first * 100)] + $out;
    }

    /** Same-weekday samples in the 4 weeks before $day (traded days only). */
    private static function samples(array $series, CarbonImmutable $day): array
    {
        $s = [];
        for ($w = 1; $w <= 4; $w++) {
            $v = $series[$day->subWeeks($w)->toDateString()] ?? null;
            if ($v !== null) {
                $s[] = (float) $v;
            }
        }

        return $s;
    }

    /**
     * @param  array<string, ?string>  $series  must include the 28 days before $from
     * @return array{estimate: true, method: string, days: list<array>}
     */
    public static function anomalies(array $series, string $from, string $to): array
    {
        $days = [];
        for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            $v = $series[$d->toDateString()] ?? null;
            $s = self::samples($series, $d);
            if ($v === null || count($s) < 3) {
                continue;
            }
            $mean = array_sum($s) / count($s);
            $sd = sqrt(array_sum(array_map(fn ($x) => ($x - $mean) ** 2, $s)) / count($s));
            if (abs((float) $v - $mean) > 2 * $sd) {
                $days[] = ['date' => $d->toDateString(), 'value' => $v, 'expected' => self::fmt($mean),
                    'deviation_pct' => $mean == 0.0 ? null : self::fmt(((float) $v - $mean) / $mean * 100)];
            }
        }

        return ['estimate' => true, 'method' => self::ANOMALY_METHOD, 'days' => $days];
    }

    /** @param array<string, ?string> $series must include the 28 days up to $to */
    public static function forecast(array $series, string $to): array
    {
        $days = [];
        $last = CarbonImmutable::parse($to);
        for ($i = 1; $i <= 7; $i++) {
            $day = $last->addDays($i);
            $s = self::samples($series, $day->subWeeks(0)); // weeks 1..4 before $day all fall on or before $to
            $days[] = ['date' => $day->toDateString()] + (count($s) < 2
                ? ['value' => null, 'low' => null, 'high' => null, 'samples' => count($s)]
                : ['value' => self::fmt(array_sum($s) / count($s)), 'low' => self::fmt(min($s)), 'high' => self::fmt(max($s)), 'samples' => count($s)]);
        }

        return ['estimate' => true, 'method' => self::FORECAST_METHOD, 'days' => $days];
    }
}
