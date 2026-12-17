<?php

namespace App\Services\Ai;

/** Rough cost estimate (USD) used only for the monthly budget guard and the usage report. Not an invoice. */
final class AiPricing
{
    /** @param  array{input?: float, output?: float}  $pricing  USD per 1M tokens */
    public static function estimate(array $pricing, int $tokensIn, int $tokensOut): float
    {
        return round(($tokensIn * (float) ($pricing['input'] ?? 0) + $tokensOut * (float) ($pricing['output'] ?? 0)) / 1_000_000, 6);
    }
}
