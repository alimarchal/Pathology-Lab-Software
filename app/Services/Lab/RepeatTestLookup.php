<?php

namespace App\Services\Lab;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Repeat-test awareness (addendum 26). For one patient and a basket of tests / packages: when was each test last done, how many days ago, what was
 * the last released value, is it inside the test's repeat window (amber), and is an identical order still open today (red). It only informs:
 * nothing here ever blocks an order. A package is checked test by test (its contained tests).
 *
 * Query budget is constant, independent of the basket size: package contents, the tests, the latest order line per test, the latest released
 * results and today's open orders (5 queries; 3 when the basket holds no package).
 *
 * status: open_today (red) > within_window (amber) > info (done before, outside the window or no window) > null (never done)
 */
class RepeatTestLookup
{
    private const OPEN = ['registered', 'sample_collected', 'in_progress'];

    private const SEVERITY = ['critical_high' => 5, 'critical_low' => 5, 'high' => 3, 'low' => 3, 'abnormal' => 2];

    private const RANK = ['open_today' => 3, 'within_window' => 2, 'info' => 1];

    public function __construct(private CurrentTenant $tenant) {}

    /**
     * @param  list<array{type: string, id: string}>  $items
     * @param  string|null  $excludeOrderId  an order being edited (its own lines never count)
     * @return list<array<string, mixed>>
     */
    public function check(string $patientId, array $items, ?string $excludeOrderId = null, ?Carbon $now = null): array
    {
        $company = (string) $this->tenant->companyId();
        $now ??= now();
        $today = $now->copy()->startOfDay();

        $packageIds = collect($items)->where('type', 'package')->pluck('id')->unique()->values()->all();
        $children = $packageIds === [] ? collect() : DB::table('package_items')->where('company_id', $company)->whereIn('package_id', $packageIds)->orderBy('sort_order')->get(['package_id', 'test_id'])->groupBy('package_id');

        $testIds = collect($items)->where('type', 'test')->pluck('id')->merge($children->flatten(1)->pluck('test_id'))->unique()->values()->all();
        if ($testIds === []) {
            return collect($items)->map(fn ($i) => $this->empty($i))->all();
        }

        $tests = DB::table('tests')->where('company_id', $company)->whereIn('id', $testIds)->get(['id', 'code', 'name', 'repeat_warning_days'])->keyBy('id');
        $last = $this->lastDone($company, $patientId, $testIds, $excludeOrderId);
        $results = $this->lastResults($company, $patientId, $testIds, $excludeOrderId);
        $open = $this->openToday($company, $patientId, $testIds, $excludeOrderId, $today);

        $perTest = [];
        foreach ($testIds as $tid) {
            $t = $tests[$tid] ?? null;
            if ($t === null) {
                continue;
            }
            $perTest[$tid] = $this->one($t, $last[$tid] ?? null, $results[$tid] ?? null, $open[$tid] ?? null, $today);
        }

        return collect($items)->map(function (array $i) use ($perTest, $children) {
            if ($i['type'] === 'test') {
                $row = $perTest[$i['id']] ?? null;

                return ['type' => 'test', 'id' => $i['id'], 'status' => $row['status'] ?? null, 'tests' => $row === null || $row['status'] === null ? [] : [$row]];
            }

            $rows = collect($children[$i['id']] ?? [])->map(fn ($c) => $perTest[$c->test_id] ?? null)->filter(fn ($r) => $r !== null && $r['status'] !== null)->values();
            $status = $rows->sortByDesc(fn ($r) => self::RANK[$r['status']])->first()['status'] ?? null;

            return ['type' => 'package', 'id' => $i['id'], 'status' => $status, 'tests' => $rows->all(), 'tests_total' => count($children[$i['id']] ?? [])];
        })->values()->all();
    }

    /**
     * Distinct tests the patient had, newest first, each with its repeat status (patient page history).
     *
     * @return list<array<string, mixed>>
     */
    public function recent(string $patientId, int $limit = 30): array
    {
        $company = (string) $this->tenant->companyId();
        $ids = DB::table('order_items as oi')->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->where('o.company_id', $company)->where('o.patient_id', $patientId)->whereNotNull('oi.test_id')->where('oi.status', '<>', 'cancelled')->where('o.status', '<>', 'cancelled')
            ->groupBy('oi.test_id')->orderByRaw('MAX(o.ordered_at) DESC')->limit($limit)->pluck('oi.test_id')->all();

        return collect($this->check($patientId, array_map(fn ($id) => ['type' => 'test', 'id' => $id], $ids)))->pluck('tests')->flatten(1)->sortByDesc('last_done_at')->values()->all();
    }

    /** One test's verdict from its latest line, latest released result and today's open order. */
    private function one(object $test, ?object $last, ?array $result, ?object $open, Carbon $today): array
    {
        $window = $test->repeat_warning_days === null ? null : (int) $test->repeat_warning_days;
        $doneAt = $last === null ? null : Carbon::parse($last->ordered_at);
        $days = $doneAt === null ? null : (int) $doneAt->copy()->startOfDay()->diffInDays($today);

        $status = match (true) {
            $open !== null => 'open_today',
            $doneAt !== null && $window !== null && $window > 0 && $days < $window => 'within_window',
            $doneAt !== null => 'info',
            default => null,
        };

        return [
            'test_id' => $test->id, 'code' => $test->code, 'name' => $test->name, 'status' => $status, 'window_days' => $window,
            'last_done_at' => $doneAt?->toIso8601String(), 'days_ago' => $days, 'order_id' => $last->order_id ?? null, 'order_no' => $last->order_no ?? null,
            'open_order_id' => $open->order_id ?? null, 'open_order_no' => $open->order_no ?? null, 'result' => $result,
        ];
    }

    /** @return array<string, object> test_id => {order_id, order_no, ordered_at} */
    private function lastDone(string $company, string $patientId, array $testIds, ?string $exclude): array
    {
        return DB::table('order_items as oi')->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->where('o.company_id', $company)->where('oi.company_id', $company)->where('o.patient_id', $patientId)->whereIn('oi.test_id', $testIds)
            ->where('oi.status', '<>', 'cancelled')->where('o.status', '<>', 'cancelled')->when($exclude, fn ($q) => $q->where('o.id', '<>', $exclude))
            ->orderBy('oi.test_id')->orderByDesc('o.ordered_at')->distinct('oi.test_id')
            ->get(['oi.test_id', 'o.id as order_id', 'o.order_no', 'o.ordered_at'])->keyBy('test_id')->all();
    }

    /**
     * Headline of the latest released result set per test: the most abnormal parameter (or the first one), plus how many parameters were abnormal.
     *
     * @return array<string, array<string, mixed>>
     */
    private function lastResults(string $company, string $patientId, array $testIds, ?string $exclude): array
    {
        $rows = DB::table('results as r')
            ->join('order_items as oi', 'oi.id', '=', 'r.order_item_id')->join('orders as o', 'o.id', '=', 'oi.order_id')->join('test_parameters as tp', 'tp.id', '=', 'r.parameter_id')
            ->where('o.company_id', $company)->where('r.company_id', $company)->where('o.patient_id', $patientId)->whereIn('oi.test_id', $testIds)
            ->whereIn('r.status', ['approved', 'amended'])->where('oi.status', '<>', 'cancelled')->where('o.status', '<>', 'cancelled')->where('tp.kind', 'parameter')
            ->when($exclude, fn ($q) => $q->where('o.id', '<>', $exclude))
            ->whereRaw('oi.id = (SELECT oi2.id FROM order_items oi2 JOIN orders o2 ON o2.id = oi2.order_id WHERE oi2.test_id = oi.test_id AND o2.patient_id = o.patient_id AND oi2.company_id = oi.company_id AND oi2.status <> \'cancelled\' AND o2.status <> \'cancelled\' AND EXISTS (SELECT 1 FROM results r2 WHERE r2.order_item_id = oi2.id AND r2.status IN (\'approved\',\'amended\')) ORDER BY o2.ordered_at DESC, oi2.id LIMIT 1)')
            ->orderBy('tp.sort_order')
            ->get(['oi.test_id', 'oi.id as item_id', 'o.id as order_id', 'o.order_no', 'o.ordered_at', 'tp.name as parameter', 'r.value_numeric', 'r.value_text', 'r.flag', 'r.unit_snapshot', 'r.approved_at']);

        return $rows->groupBy('test_id')->map(function (Collection $g) {
            $head = $g->sortByDesc(fn ($r) => self::SEVERITY[$r->flag] ?? 0)->first();
            $value = $head->value_numeric !== null ? rtrim(rtrim(number_format((float) $head->value_numeric, 3, '.', ''), '0'), '.') : (string) $head->value_text;

            return [
                'parameter' => $head->parameter, 'value' => mb_strimwidth($value, 0, 60, '…'), 'unit' => $head->unit_snapshot, 'flag' => $head->flag,
                'abnormal_count' => $g->filter(fn ($r) => ! in_array($r->flag, [null, 'normal'], true))->count(), 'parameter_count' => $g->count(),
                'order_id' => $head->order_id, 'order_no' => $head->order_no, 'at' => Carbon::parse($head->ordered_at)->toIso8601String(),
            ];
        })->all();
    }

    /** @return array<string, object> test_id => {order_id, order_no} */
    private function openToday(string $company, string $patientId, array $testIds, ?string $exclude, Carbon $today): array
    {
        return DB::table('order_items as oi')->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->where('o.company_id', $company)->where('oi.company_id', $company)->where('o.patient_id', $patientId)->whereIn('oi.test_id', $testIds)
            ->where('oi.status', '<>', 'cancelled')->whereIn('o.status', self::OPEN)->where('o.ordered_at', '>=', $today)->when($exclude, fn ($q) => $q->where('o.id', '<>', $exclude))
            ->orderBy('oi.test_id')->orderByDesc('o.ordered_at')->distinct('oi.test_id')
            ->get(['oi.test_id', 'o.id as order_id', 'o.order_no'])->keyBy('test_id')->all();
    }

    /** @param  array{type: string, id: string}  $item */
    private function empty(array $item): array
    {
        return ['type' => $item['type'], 'id' => $item['id'], 'status' => null, 'tests' => []] + ($item['type'] === 'package' ? ['tests_total' => 0] : []);
    }
}
