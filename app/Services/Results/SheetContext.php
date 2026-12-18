<?php

namespace App\Services\Results;

use Illuminate\Support\Collection;

/** Everything needed to show, compute or save one order's result sheet, loaded once (8 queries). */
final class SheetContext
{
    /**
     * @param  Collection<string, object>  $items  order_item_id => line (+ test + department)
     * @param  Collection<string, Collection<int, object>>  $paramsByTest  test_id => parameters (ordered)
     * @param  array<string, object|null>  $ranges  parameter_id => the range that applies to THIS patient
     * @param  Collection<string, Collection<int, object>>  $options  parameter_id => options
     * @param  Collection<string, object>  $results  "item|parameter" => results row
     * @param  Collection<string, object>  $previous  parameter_id => last released result of the patient
     * @param  array<string, array<string, mixed>>  $workflow  department_id => workflow settings
     * @param  array<string, object>  $skips  "item|parameter" => result_skips row (parameters switched off as "not performed" for this order line)
     * @param  array<string, int>  $unreviewedRangeIds  range id => index, for every live range of the order's parameters that is still needs_review
     * @param  array<string, list<object>>  $history  parameter_id => last 5 approved values of the patient (newest first); history[0] is $previous
     */
    public function __construct(
        public object $order,
        public int $ageDays,
        public Collection $items,
        public Collection $paramsByTest,
        public array $ranges,
        public Collection $options,
        public Collection $results,
        public Collection $previous,
        public array $workflow,
        public array $history = [],
        public array $skips = [],
        public array $unreviewedRangeIds = [],
    ) {}

    public function key(string $itemId, string $parameterId): string
    {
        return $itemId.'|'.$parameterId;
    }
}
