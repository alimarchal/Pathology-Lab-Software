<?php

namespace Tests\Unit\Insurance;

use App\Services\Insurance\SplitCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The pure money rules of an insured visit, in integer paisa. */
class SplitCalculatorTest extends TestCase
{
    private function line(int $price, bool $covered = true, string $preauth = 'not_required'): array
    {
        return ['price' => $price, 'covered' => $covered, 'preauth' => $preauth];
    }

    public function test_no_copay_the_insurer_pays_everything_covered(): void
    {
        $r = SplitCalculator::split([$this->line(30000), $this->line(20000)], ['copay_type' => 'none', 'copay_value' => 0]);
        $this->assertSame([50000, 0, 50000, 0, 0], [$r['insurer'], $r['patient'], $r['covered'], $r['copay'], $r['over_limit']]);
    }

    #[DataProvider('copays')]
    public function test_copay_rules(string $type, float|int $value, ?int $cap, int $eligible, int $expectedCopay): void
    {
        $r = SplitCalculator::split([$this->line($eligible)], ['copay_type' => $type, 'copay_value' => $value, 'copay_cap' => $cap]);
        $this->assertSame($expectedCopay, $r['copay']);
        $this->assertSame($eligible - $expectedCopay, $r['insurer']);
        $this->assertSame($expectedCopay, $r['patient']);
    }

    public static function copays(): array
    {
        return [
            '20 percent' => ['percent', 20, null, 90000, 18000],
            '100 percent means self pay' => ['percent', 100, null, 90000, 90000],
            '0 percent' => ['percent', 0, null, 90000, 0],
            'percent rounds to the nearest paisa' => ['percent', 33.33, null, 10001, 3333],
            'percent capped' => ['percent', 50, 15000, 90000, 15000],
            'fixed' => ['fixed', 10000, null, 90000, 10000],
            'fixed above the bill' => ['fixed', 99999, null, 20000, 20000],
            'fixed with cap' => ['fixed', 10000, 5000, 90000, 5000],
        ];
    }

    public function test_excluded_tests_are_paid_by_the_patient_and_do_not_attract_copay(): void
    {
        $r = SplitCalculator::split([$this->line(30000), $this->line(20000, covered: false)], ['copay_type' => 'percent', 'copay_value' => 10]);
        $this->assertSame([3000, 27000, 23000, 20000], [$r['copay'], $r['insurer'], $r['patient'], $r['lines'][1]['patient']]);
        $this->assertFalse($r['lines'][1]['covered']);
    }

    public function test_a_rejected_preauthorisation_makes_the_test_a_self_pay_test(): void
    {
        $r = SplitCalculator::split([$this->line(30000, preauth: 'rejected'), $this->line(20000)], ['copay_type' => 'none', 'copay_value' => 0]);
        $this->assertSame([20000, 30000], [$r['insurer'], $r['patient']]);
    }

    public function test_the_remaining_limit_cuts_the_insurer_share_and_the_patient_pays_the_rest(): void
    {
        $r = SplitCalculator::split([$this->line(50000)], ['copay_type' => 'percent', 'copay_value' => 20, 'limit' => 25000]);
        $this->assertSame([25000, 25000, 15000], [$r['insurer'], $r['patient'], $r['over_limit']]);
    }

    public function test_an_exhausted_limit_leaves_everything_to_the_patient(): void
    {
        $r = SplitCalculator::split([$this->line(50000)], ['copay_type' => 'none', 'copay_value' => 0, 'limit' => 0]);
        $this->assertSame([0, 50000, 50000], [$r['insurer'], $r['patient'], $r['over_limit']]);
    }

    public function test_an_approved_preauthorisation_caps_what_the_insurer_pays_for_those_tests(): void
    {
        $r = SplitCalculator::split([$this->line(60000, preauth: 'approved'), $this->line(10000)], ['copay_type' => 'none', 'copay_value' => 0, 'preauth_cap' => 40000]);
        $this->assertSame(50000, $r['insurer'], '40000 on the pre-authorised test, 10000 on the other');
        $this->assertSame(20000, $r['patient']);
    }

    public function test_shares_add_up_to_the_paisa_for_awkward_amounts(): void
    {
        $lines = [$this->line(33333), $this->line(33333), $this->line(33334), $this->line(1)];
        $r = SplitCalculator::split($lines, ['copay_type' => 'percent', 'copay_value' => 33.33, 'limit' => 70001]);
        $this->assertSame($r['billed'], $r['insurer'] + $r['patient']);
        $this->assertSame($r['insurer'], array_sum(array_column($r['lines'], 'insurer')));
        $this->assertSame($r['billed'], array_sum(array_column($r['lines'], 'insurer')) + array_sum(array_column($r['lines'], 'patient')));
        foreach ($r['lines'] as $i => $l) {
            $this->assertGreaterThanOrEqual(0, $l['insurer']);
            $this->assertLessThanOrEqual($lines[$i]['price'], $l['insurer']);
        }
    }

    public function test_an_empty_visit_is_all_zero(): void
    {
        $r = SplitCalculator::split([], ['copay_type' => 'none', 'copay_value' => 0]);
        $this->assertSame([0, 0, 0], [$r['billed'], $r['insurer'], $r['patient']]);
    }
}
