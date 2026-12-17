<?php

namespace App\Support\Lab;

/** Integer-cent helpers: money never goes through float arithmetic (no drift, no bcmath dependency). */
final class Money
{
    public static function cents(string|int|float|null $amount): int
    {
        return (int) round(((float) ($amount ?? 0)) * 100);
    }

    public static function fmt(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    /**
     * Split $total cents over $weights proportionally (largest-remainder), so the parts always add up to exactly $total.
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    public static function allocate(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        if ($sum <= 0 || $total <= 0) {
            return array_fill(0, count($weights), 0);
        }

        $parts = [];
        $remainders = [];
        foreach ($weights as $i => $w) {
            $exact = $total * $w / $sum;
            $parts[$i] = (int) floor($exact);
            $remainders[$i] = $exact - $parts[$i];
        }

        $left = $total - array_sum($parts);
        arsort($remainders);
        foreach (array_keys($remainders) as $i) {
            if ($left <= 0) {
                break;
            }
            $parts[$i]++;
            $left--;
        }
        ksort($parts);

        return array_values($parts);
    }
}
