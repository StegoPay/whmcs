<?php
/**
 * Decimal money maths on strings (bcmath), so amounts never pass through floats.
 */

namespace StegoPay\Whmcs;

final class Money
{
    /** "12.3" -> "12.30"; refuses anything that isn't a plain non-negative decimal. */
    public static function norm($v, int $dp = 2): string
    {
        $s = trim((string) $v);
        if (!preg_match('/^\d+(\.\d+)?$/', $s)) {
            throw new \InvalidArgumentException("not an amount: " . $s);
        }
        return self::round($s, $dp);
    }

    /** Half-up rounding to $dp decimals. */
    public static function round(string $v, int $dp = 2): string
    {
        $neg = strpos($v, '-') === 0;
        $abs = $neg ? substr($v, 1) : $v;
        $half = '0.' . str_repeat('0', $dp) . '5';
        $r = bcadd($abs, $half, $dp);
        if ($neg && bccomp($r, '0', $dp) !== 0) {
            return '-' . $r;
        }
        return $r;
    }

    public static function cmp(string $a, string $b, int $dp = 2): int
    {
        return bccomp($a, $b, $dp);
    }

    /** Convert between two WHMCS currencies: rates are relative to the WHMCS default currency (rate 1). */
    public static function convert(string $amount, string $fromRate, string $toRate, int $dp = 2): string
    {
        if (bccomp($fromRate, '0', 10) <= 0 || bccomp($toRate, '0', 10) <= 0) {
            throw new \InvalidArgumentException("bad exchange rate");
        }
        return self::round(bcdiv(bcmul($amount, $toRate, 20), $fromRate, 20), $dp);
    }
}
