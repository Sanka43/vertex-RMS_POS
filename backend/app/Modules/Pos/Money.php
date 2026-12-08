<?php

namespace App\Modules\Pos;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Exact money maths (D1): BigDecimal in, 2-decimal strings out, HALF_UP. Never floats. */
final class Money
{
    /** Largest value a numeric(12,2) column holds. */
    public const MAX = '9999999999.99';

    public static function of(mixed $value): BigDecimal
    {
        return BigDecimal::of($value === null || $value === '' ? '0' : (string) $value);
    }

    public static function round(BigDecimal $value): BigDecimal
    {
        return $value->toScale(2, RoundingMode::HalfUp);
    }

    public static function str(mixed $value): string
    {
        return (string) self::round($value instanceof BigDecimal ? $value : self::of($value));
    }

    /** a × b / c, rounded once at the end. */
    public static function mulDiv(BigDecimal $a, BigDecimal $b, BigDecimal $c): BigDecimal
    {
        return $a->multipliedBy($b)->dividedBy($c, 2, RoundingMode::HalfUp);
    }

    public static function sum(iterable $values): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($values as $v) {
            $total = $total->plus($v instanceof BigDecimal ? $v : self::of($v));
        }

        return $total;
    }

    /**
     * Split $total over $weights pro rata, each share rounded HALF_UP;
     * the rounding remainder goes to the largest weight (D8).
     *
     * @param  array<array-key, BigDecimal>  $weights
     * @return array<array-key, BigDecimal>
     */
    public static function allocate(BigDecimal $total, array $weights): array
    {
        $sum = self::sum($weights);
        if ($weights === [] || $sum->isZero()) {
            return array_map(fn () => BigDecimal::zero()->toScale(2), $weights);
        }

        $shares = array_map(fn (BigDecimal $w) => self::mulDiv($total, $w, $sum), $weights);
        $largest = array_key_first($weights);
        foreach ($weights as $k => $w) {
            if ($w->isGreaterThan($weights[$largest])) {
                $largest = $k;
            }
        }
        $shares[$largest] = $shares[$largest]->plus(self::round($total)->minus(self::sum($shares)));

        return $shares;
    }

    /** "2.000" → "2", "10.5000" → "10.5". */
    public static function trim(mixed $value): string
    {
        $s = (string) $value;

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }
}
