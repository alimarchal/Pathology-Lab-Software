<?php

namespace Tests\Unit\Lab;

use App\Support\Lab\FlagCalculator;
use App\Support\Lab\Money;
use App\Support\Lab\ReferenceRangeSelector;
use PHPUnit\Framework\TestCase;

class FlagAndRangeTest extends TestCase
{
    private array $range = ['low' => 12.0, 'high' => 15.0, 'critical_low' => 7.0, 'critical_high' => 20.0];

    public function test_normal_limits_are_inclusive(): void
    {
        $this->assertSame('normal', FlagCalculator::flag(12.0, $this->range));
        $this->assertSame('normal', FlagCalculator::flag(15.0, $this->range));
        $this->assertSame('low', FlagCalculator::flag(11.99, $this->range));
        $this->assertSame('high', FlagCalculator::flag(15.01, $this->range));
    }

    public function test_critical_limits_are_inclusive_and_win_over_low_high(): void
    {
        $this->assertSame('critical_low', FlagCalculator::flag(7.0, $this->range));
        $this->assertSame('low', FlagCalculator::flag(7.01, $this->range));
        $this->assertSame('critical_high', FlagCalculator::flag(20.0, $this->range));
        $this->assertSame('high', FlagCalculator::flag(19.99, $this->range));
        $this->assertSame('critical_low', FlagCalculator::flag(0.0, $this->range));
    }

    public function test_half_open_ranges_and_no_range(): void
    {
        $this->assertSame('normal', FlagCalculator::flag(-5.0, ['high' => 10.0]));
        $this->assertSame('high', FlagCalculator::flag(10.5, ['high' => 10.0]));
        $this->assertSame('low', FlagCalculator::flag(1.0, ['low' => 3.0]));
        $this->assertNull(FlagCalculator::flag(5.0, []));
        $this->assertNull(FlagCalculator::flag(null, $this->range));
    }

    public function test_qualified_values_only_flag_when_the_qualifier_proves_it(): void
    {
        $this->assertSame('critical_low', FlagCalculator::flag(5.0, $this->range, '<'));
        $this->assertSame('low', FlagCalculator::flag(11.0, $this->range, '<'));
        $this->assertNull(FlagCalculator::flag(14.0, $this->range, '<'));
        $this->assertSame('high', FlagCalculator::flag(16.0, $this->range, '>'));
        $this->assertNull(FlagCalculator::flag(14.0, $this->range, '>'));
        $this->assertSame(['numeric' => 0.5, 'qualifier' => '<'], FlagCalculator::parse('<0.5'));
        $this->assertSame(['numeric' => null, 'qualifier' => null], FlagCalculator::parse('abc'));
        $this->assertSame(['numeric' => 12.0, 'qualifier' => null], FlagCalculator::parse(' 12 '));
    }

    public function test_borderline_is_inside_range_near_a_limit(): void
    {
        $this->assertTrue(FlagCalculator::borderline(12.1, $this->range, 5.0));
        $this->assertTrue(FlagCalculator::borderline(14.9, $this->range, 5.0));
        $this->assertFalse(FlagCalculator::borderline(13.5, $this->range, 5.0));
        $this->assertFalse(FlagCalculator::borderline(11.0, $this->range, 5.0)); // already abnormal
        $this->assertFalse(FlagCalculator::borderline(12.1, ['low' => 12.0], 5.0)); // needs both limits
    }

    public function test_reference_range_selection_by_age_sex_and_dates(): void
    {
        $rows = [
            (object) ['id' => 'any-adult', 'sex' => 'any', 'age_min_days' => 0, 'age_max_days' => null, 'effective_from' => '2000-01-01', 'effective_to' => null, 'deleted_at' => null],
            (object) ['id' => 'male-adult', 'sex' => 'male', 'age_min_days' => 6570, 'age_max_days' => null, 'effective_from' => '2000-01-01', 'effective_to' => null, 'deleted_at' => null],
            (object) ['id' => 'female-adult', 'sex' => 'female', 'age_min_days' => 6570, 'age_max_days' => null, 'effective_from' => '2000-01-01', 'effective_to' => null, 'deleted_at' => null],
            (object) ['id' => 'neonate', 'sex' => 'any', 'age_min_days' => 0, 'age_max_days' => 28, 'effective_from' => '2000-01-01', 'effective_to' => null, 'deleted_at' => null],
            (object) ['id' => 'male-new', 'sex' => 'male', 'age_min_days' => 6570, 'age_max_days' => null, 'effective_from' => '2026-01-01', 'effective_to' => null, 'deleted_at' => null],
            (object) ['id' => 'deleted', 'sex' => 'female', 'age_min_days' => 0, 'age_max_days' => null, 'effective_from' => '2000-01-01', 'effective_to' => null, 'deleted_at' => '2020-01-01'],
        ];

        $this->assertSame('neonate', ReferenceRangeSelector::select($rows, 'male', 10, '2026-06-01')->id);
        $this->assertSame('any-adult', ReferenceRangeSelector::select($rows, 'male', 28, '2026-06-01')->id, 'age_max is exclusive: day 28 is no longer a neonate');
        $this->assertSame('female-adult', ReferenceRangeSelector::select($rows, 'female', 20000, '2026-06-01')->id);
        $this->assertSame('male-new', ReferenceRangeSelector::select($rows, 'male', 20000, '2026-06-01')->id, 'newest effective_from wins');
        $this->assertSame('male-adult', ReferenceRangeSelector::select($rows, 'male', 20000, '2025-06-01')->id, 'the newer row is not effective yet');
        $this->assertNull(ReferenceRangeSelector::select([], 'male', 1, '2026-06-01'));
    }

    public function test_effective_to_is_exclusive_and_age_is_in_days(): void
    {
        $rows = [(object) ['id' => 'old', 'sex' => 'any', 'age_min_days' => 0, 'age_max_days' => null, 'effective_from' => '2020-01-01', 'effective_to' => '2026-01-01', 'deleted_at' => null]];
        $this->assertSame('old', ReferenceRangeSelector::select($rows, 'male', 5, '2025-12-31')->id);
        $this->assertNull(ReferenceRangeSelector::select($rows, 'male', 5, '2026-01-01'));
        $this->assertSame(366, ReferenceRangeSelector::ageDays('2024-01-01', '2025-01-01'));
        $this->assertSame(0, ReferenceRangeSelector::ageDays('2025-01-01', '2025-01-01'));
    }

    public function test_money_allocation_adds_up_exactly(): void
    {
        $this->assertSame(1000, array_sum(Money::allocate(1000, [1, 1, 1])));
        $this->assertSame([334, 333, 333], Money::allocate(1000, [1, 1, 1]));
        $this->assertSame(12345, Money::cents('123.45'));
        $this->assertSame('123.45', Money::fmt(12345));
    }
}
