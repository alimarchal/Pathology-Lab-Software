<?php

namespace App\Services\Insurance;

use App\Support\Lab\Money;

/**
 * The insurer / patient split of one order. Pure integer-cent arithmetic (no database), so every rule is unit-testable.
 *
 *   covered lines  = lines the plan pays for (not excluded, pre-authorisation not rejected)
 *   copay          = none | percent of the covered total | fixed amount per visit, optionally capped (copay_cap)
 *   insurer share  = covered total - copay, cut down to what is left of the member / family / per-visit limit, and to the approved
 *                    pre-authorisation amount for the lines it covers
 *   patient share  = everything else: excluded tests, the copay, the part above the limit
 * Shares are spread over the lines with the largest-remainder method, so the lines always add up to the totals to the paisa.
 */
final class SplitCalculator
{
    /**
     * @param  list<array{price: int, covered: bool, exclusion?: ?string, preauth?: string}>  $lines  price in cents; `preauth` = not_required|approved|missing|rejected
     * @param  array{copay_type: string, copay_value: int|float, copay_cap?: ?int, limit?: ?int, preauth_cap?: ?int}  $terms  copay_value is a percent for `percent`, cents for `fixed`;
     *                                                                                                                        `limit` = smallest of the remaining member / family / per-visit limits in cents (null = unlimited)
     * @return array{lines: list<array{covered: bool, copay: int, insurer: int, patient: int}>, billed: int, covered: int, copay: int, insurer: int, patient: int, over_limit: int}
     */
    public static function split(array $lines, array $terms): array
    {
        $coveredIdx = [];
        $eligible = 0;
        foreach ($lines as $i => $l) {
            if ($l['covered'] && ($l['preauth'] ?? 'not_required') !== 'rejected') {
                $coveredIdx[] = $i;
                $eligible += $l['price'];
            }
        }

        $copay = match ($terms['copay_type']) {
            'percent' => (int) round($eligible * (float) $terms['copay_value'] / 100),
            'fixed' => min($eligible, (int) $terms['copay_value']),
            default => 0,
        };
        if (($terms['copay_cap'] ?? null) !== null) {
            $copay = min($copay, (int) $terms['copay_cap']);
        }
        $copay = max(0, min($copay, $eligible));

        $gross = $eligible - $copay;
        $limit = $terms['limit'] ?? null;
        $insurer = $limit === null ? $gross : min($gross, max(0, (int) $limit));

        $copays = Money::allocate($copay, array_map(fn ($i) => $lines[$i]['price'], $coveredIdx));
        $grossPerLine = [];
        foreach ($coveredIdx as $k => $i) {
            $grossPerLine[$k] = $lines[$i]['price'] - $copays[$k];
        }
        $insurers = Money::allocate($insurer, $grossPerLine);

        // an approved pre-authorisation pays up to its approved amount, no more, for the lines it covers
        $cap = $terms['preauth_cap'] ?? null;
        if ($cap !== null) {
            $onPreauth = array_keys(array_filter($coveredIdx, fn ($i) => ($lines[$i]['preauth'] ?? '') === 'approved'));
            $sum = array_sum(array_map(fn ($k) => $insurers[$k], $onPreauth));
            if ($sum > (int) $cap) {
                $cut = Money::allocate((int) $cap, array_map(fn ($k) => $insurers[$k], $onPreauth));
                foreach ($onPreauth as $n => $k) {
                    $insurers[$k] = $cut[$n];
                }
                $insurer = array_sum($insurers);
            }
        }

        $out = [];
        $k = 0;
        foreach ($lines as $i => $l) {
            if (in_array($i, $coveredIdx, true)) {
                $out[$i] = ['covered' => true, 'copay' => $copays[$k], 'insurer' => $insurers[$k], 'patient' => $l['price'] - $insurers[$k]];
                $k++;
            } else {
                $out[$i] = ['covered' => false, 'copay' => 0, 'insurer' => 0, 'patient' => $l['price']];
            }
        }

        $billed = array_sum(array_column($lines, 'price'));

        return ['lines' => array_values($out), 'billed' => $billed, 'covered' => $eligible, 'copay' => $copay, 'insurer' => $insurer, 'patient' => $billed - $insurer, 'over_limit' => $gross - $insurer];
    }
}
