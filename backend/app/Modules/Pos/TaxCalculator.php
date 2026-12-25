<?php

namespace App\Modules\Pos;

use Brick\Math\BigDecimal;

/**
 * All of D6/D7 in one place. Order of work:
 * 1. line gross − line discount = after-line-discount amount;
 * 2. order discount spread pro rata over lines (remainder to the largest line) → line net;
 * 3. service charge profiles on line net (dine-in only);
 * 4. tax profiles on net + exclusive service charge (config rms.tax.service_charge_taxable), each on the same base, no compounding.
 * Inclusive profiles are extracted from their base (base × rate / (100 + rate)) and not added to the total.
 * Each profile's amount is rounded once per tax row, then allocated back to lines pro rata (HALF_UP, remainder to the largest).
 */
class TaxCalculator
{
    /**
     * @param  array<array-key, array{gross: mixed, line_discount: mixed, tax_profile_ids: list<string>}>  $lines
     * @param  array<string, object{id:string, tax_name:string, tax_type:string, rate:mixed, is_inclusive:bool}>  $profiles  active profiles by id
     * @param  array{type: ?string, value: mixed, loyalty?: mixed}  $orderDiscount  loyalty = M12a points redemption (fixed LKR, after the manual discount)
     */
    public function calculate(array $lines, array $profiles, string $orderType, array $orderDiscount): array
    {
        $hundred = BigDecimal::of(100);
        $out = [];
        $afterLine = [];

        foreach ($lines as $k => $line) {
            $gross = Money::of($line['gross']);
            $lineDiscount = Money::of($line['line_discount']);
            $afterLine[$k] = $gross->minus($lineDiscount);
            $out[$k] = ['gross' => $gross, 'line_discount' => $lineDiscount];
        }

        // 2. Order discount (fixed is capped at what is left, e.g. after a line void).
        $base = Money::sum($afterLine);
        $orderAmount = match ($orderDiscount['type'] ?? null) {
            'percent' => Money::mulDiv($base, Money::of($orderDiscount['value']), $hundred),
            'fixed' => Money::round(BigDecimal::min(Money::of($orderDiscount['value']), $base)),
            default => BigDecimal::zero()->toScale(2),
        };
        // M12a decision 2: the loyalty redemption is a fixed amount on top, capped at what is left.
        $loyalty = Money::round(BigDecimal::min(Money::of($orderDiscount['loyalty'] ?? '0'), $base->minus($orderAmount)));
        $orderAmount = $orderAmount->plus($loyalty);
        $shares = Money::allocate($orderAmount, $afterLine);

        foreach ($out as $k => &$row) {
            $row['order_discount'] = $shares[$k] ?? BigDecimal::zero();
            $row['discount'] = $row['line_discount']->plus($row['order_discount']);
            $row['net'] = $afterLine[$k]->minus($row['order_discount']);
            $row['sc'] = BigDecimal::zero()->toScale(2);
            $row['tax'] = BigDecimal::zero()->toScale(2);
        }
        unset($row);

        $rows = [];
        $inclusiveTotal = BigDecimal::zero();
        $taxable = config('rms.tax.service_charge_taxable', true);

        // 3 then 4: service charges first, because taxes may use them in their base.
        foreach (['service_charge', 'tax'] as $type) {
            if ($type === 'service_charge' && $orderType !== 'dine_in') {
                continue;
            }

            foreach ($profiles as $id => $p) {
                if ($p->tax_type !== $type) {
                    continue;
                }
                $weights = [];
                foreach ($lines as $k => $line) {
                    if (in_array($id, $line['tax_profile_ids'], true)) {
                        $weights[$k] = $type === 'tax' && $taxable ? $out[$k]['net']->plus($out[$k]['sc']) : $out[$k]['net'];
                    }
                }
                if ($weights === []) {
                    continue;
                }

                $rate = Money::of($p->rate);
                $taxableAmount = Money::sum($weights);
                $amount = $p->is_inclusive
                    ? Money::mulDiv($taxableAmount, $rate, $hundred->plus($rate))
                    : Money::mulDiv($taxableAmount, $rate, $hundred);

                $rows[] = ['tax_profile_id' => $id, 'tax_name' => $p->tax_name, 'tax_type' => $type, 'rate' => $rate->toScale(4),
                    'is_inclusive' => (bool) $p->is_inclusive, 'taxable_amount' => Money::round($taxableAmount), 'tax_amount' => $amount];

                if ($p->is_inclusive) {
                    $inclusiveTotal = $inclusiveTotal->plus($amount);

                    continue;
                }
                foreach (Money::allocate($amount, $weights) as $k => $share) {
                    $out[$k][$type === 'tax' ? 'tax' : 'sc'] = $out[$k][$type === 'tax' ? 'tax' : 'sc']->plus($share);
                }
            }
        }

        foreach ($out as &$row) {
            $row['total'] = $row['net']->plus($row['sc'])->plus($row['tax']);
        }
        unset($row);

        $sum = fn (string $key) => Money::round(Money::sum(array_column($out, $key)));

        return [
            'lines' => $out,
            'taxes' => $rows,
            'totals' => [
                'subtotal' => $sum('gross'),
                'discount_total' => $sum('discount'),
                'order_discount' => Money::round($orderAmount),
                'loyalty_total' => $loyalty,
                'service_charge_total' => $sum('sc'),
                'tax_total' => $sum('tax'),
                'tax_inclusive_total' => Money::round($inclusiveTotal),
                'grand_total' => $sum('total'),
            ],
        ];
    }
}
