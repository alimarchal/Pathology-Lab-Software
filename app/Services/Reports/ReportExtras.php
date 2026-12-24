<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Printed-report extras. Earlier results beside today's value (0, 1 or 2 visits, with a small graph) and the line chart under a test with few results (sugar, thyroid ...) are ON by default; the other three are OFF unless a lab turns them on: a range bar beside each ranged number, a trend chart page for
 * parameters with numeric history, and the patient-friendly smart page. Resolution order (first one that says something wins):
 * report template layout (show_range_bar / show_trend_chart) -> branch setting -> company setting -> false.
 * The smart page has no template switch: it is a company/branch decision that needs the clinician-review acknowledgement (see ReportExtrasController).
 */
class ReportExtras
{
    public const KEYS = ['range_bar' => 'reports.range_bar', 'trend_chart' => 'reports.trend_chart', 'smart_page' => 'reports.smart_page',
        'previous_results' => 'reports.previous_results', 'previous_graph' => 'reports.previous_graph', 'result_chart' => 'reports.result_chart'];

    /** Earlier visits printed beside today's result when the lab has not chosen (0 = none, at most 2: more would squeeze the row). */
    public const PREVIOUS_DEFAULT = 2;

    /** @var array<string, array<string, bool|int>> */
    private array $memo = [];

    /**
     * @param  array<string, mixed>  $layout
     * @return array{range_bar: bool, trend_chart: bool, smart_page: bool, previous_results: int, previous_graph: bool, result_chart: bool}
     */
    public function resolve(string $companyId, ?string $branchId, array $layout = []): array
    {
        $set = $this->settings($companyId, $branchId);
        $earlier = max(0, min(2, (int) ($layout['previous_results'] ?? $set['previous_results'] ?? self::PREVIOUS_DEFAULT)));

        return [
            'range_bar' => array_key_exists('show_range_bar', $layout) ? (bool) $layout['show_range_bar'] : ($set['range_bar'] ?? false),
            'trend_chart' => array_key_exists('show_trend_chart', $layout) ? (bool) $layout['show_trend_chart'] : ($set['trend_chart'] ?? false),
            'smart_page' => $set['smart_page'] ?? false,
            'previous_results' => $earlier,
            'previous_graph' => (bool) ($layout['previous_graph'] ?? $set['previous_graph'] ?? true),
            // on by default, but a lab that wants no earlier results on paper gets none in a chart either unless it asks for the chart
            'result_chart' => (bool) ($layout['result_chart'] ?? $set['result_chart'] ?? $earlier > 0),
        ];
    }

    /** @return array{range_bar?: bool, trend_chart?: bool, smart_page?: bool, previous_results?: int, previous_graph?: bool, result_chart?: bool} stored values at company level overlaid by the branch's */
    public function settings(string $companyId, ?string $branchId): array
    {
        $memo = $companyId.'|'.($branchId ?? '');

        if (isset($this->memo[$memo])) {
            return $this->memo[$memo];
        }

        $rows = DB::table('settings')->where('company_id', $companyId)->whereIn('key', array_values(self::KEYS))
            ->where(fn ($q) => $q->whereNull('branch_id')->when($branchId, fn ($w) => $w->orWhere('branch_id', $branchId)))
            ->orderByRaw('branch_id IS NULL DESC')->get(['key', 'value']);
        $flip = array_flip(self::KEYS);
        $out = [];

        foreach ($rows as $r) {
            $v = json_decode((string) $r->value, true);

            if (isset($flip[$r->key]) && ($flip[$r->key] === 'previous_results' ? is_int($v) : is_bool($v))) {
                $out[$flip[$r->key]] = $v;
            }
        }

        return $this->memo[$memo] = $out;
    }

    /** Write (or with null remove) one switch at company ($branchId null) or branch level. */
    public function put(string $companyId, ?string $branchId, string $extra, bool|int|null $on): void
    {
        $key = self::KEYS[$extra] ?? throw new InvalidArgumentException('Unknown report extra.');
        $scope = DB::table('settings')->where('company_id', $companyId)->where('key', $key)->when($branchId === null, fn ($q) => $q->whereNull('branch_id'), fn ($q) => $q->where('branch_id', $branchId));
        $this->memo = [];

        if ($on === null) {
            $scope->delete();

            return;
        }

        $value = json_encode($on);

        if ((clone $scope)->exists()) {
            $scope->update(['value' => $value, 'updated_at' => now()]);

            return;
        }

        DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'company_id' => $companyId, 'branch_id' => $branchId, 'group' => 'reports', 'key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
    }
}
