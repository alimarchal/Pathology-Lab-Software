<?php

namespace App\Services\Insurance;

use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/**
 * What the panel agreement says about a test or package: its contract price and whether it is covered / needs pre-authorisation.
 * Contract price, most specific first: the panel's own price for that test / package > the panel's contract price list > standard price minus the panel's
 * percentage > the standard price. Coverage, most specific first: rule on the test (or package) > rule on its department > covered.
 */
class PanelPricing
{
    public function __construct(private readonly CurrentTenant $tenant) {}

    /**
     * Contract price of every basket line.
     *
     * @param  list<array<string, mixed>>  $lines  PricingService basket lines at STANDARD prices (type, id, price_cents)
     * @return array{prices: list<int>, basis: string}
     */
    public function contractPrices(object $ctx, array $lines): array
    {
        $company = (string) $this->tenant->companyId();
        $rules = $this->rules($ctx->panel_id);
        $testIds = array_column(array_filter($lines, fn ($l) => $l['type'] === 'test'), 'id');
        $packageIds = array_column(array_filter($lines, fn ($l) => $l['type'] === 'package'), 'id');

        $list = ['test' => [], 'package' => []];
        if ($ctx->price_list_id !== null && ($testIds !== [] || $packageIds !== [])) {
            foreach (DB::table('price_list_items')->where('company_id', $company)->where('price_list_id', $ctx->price_list_id)
                ->where(fn ($q) => $q->whereIn('test_id', $testIds ?: [null])->orWhereIn('package_id', $packageIds ?: [null]))->get(['test_id', 'package_id', 'price']) as $r) {
                $r->test_id !== null ? $list['test'][$r->test_id] = Money::cents($r->price) : $list['package'][$r->package_id] = Money::cents($r->price);
            }
        }

        $percent = (float) $ctx->discount_percent;
        $prices = [];
        foreach ($lines as $l) {
            $std = (int) $l['price_cents'];
            $own = $rules[$l['type']][$l['id']]->contract_price ?? null;
            $prices[] = match (true) {
                $own !== null => Money::cents($own),
                isset($list[$l['type']][$l['id']]) => $list[$l['type']][$l['id']],
                $percent > 0 => (int) round($std * (100 - $percent) / 100),
                default => $std,
            };
        }

        return ['prices' => $prices, 'basis' => $ctx->price_list_id !== null ? 'panel_list' : ($percent > 0 ? 'percent_off' : 'standard')];
    }

    /**
     * Coverage decision per basket line: covered?, why not, does the panel want a pre-authorisation for it?
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  list<int>  $prices  contract price (cents) of each line, in the same order
     * @return list<array{covered: bool, exclusion: ?string, needs_preauth: bool}>
     */
    public function coverage(object $ctx, array $lines, array $prices): array
    {
        $rules = $this->rules($ctx->panel_id);
        $rule = fn (array $l) => $rules[$l['type']][$l['id']] ?? ($l['type'] === 'test' && ($l['test']->department_id ?? null) !== null ? ($rules['department'][$l['test']->department_id] ?? null) : null);
        $coveredTotal = 0;
        foreach ($lines as $i => $l) {
            $coveredTotal += ($rule($l)->coverage ?? 'covered') === 'excluded' ? 0 : $prices[$i];
        }
        $threshold = $ctx->preauth_policy === 'threshold' && $coveredTotal >= Money::cents($ctx->preauth_threshold);
        $out = [];

        foreach ($lines as $l) {
            $coverage = $rule($l)->coverage ?? 'covered';
            $needs = match ($ctx->preauth_policy) {
                'never' => false,
                'always' => $coverage !== 'excluded',
                'threshold' => $coverage !== 'excluded' && ($threshold || $coverage === 'preauth'),
                default => $coverage === 'preauth',
            };
            $out[] = ['covered' => $coverage !== 'excluded', 'exclusion' => $coverage === 'excluded' ? 'panel_rule' : null, 'needs_preauth' => $needs];
        }

        return $out;
    }

    /** @return array{test: array<string, object>, package: array<string, object>, department: array<string, object>} */
    public function rules(string $panelId): array
    {
        $out = ['test' => [], 'package' => [], 'department' => []];
        foreach (DB::table('panel_test_rules')->where('company_id', $this->tenant->companyId())->where('panel_id', $panelId)->get() as $r) {
            match (true) {
                $r->test_id !== null => $out['test'][$r->test_id] = $r,
                $r->package_id !== null => $out['package'][$r->package_id] = $r,
                default => $out['department'][$r->department_id] = $r,
            };
        }

        return $out;
    }
}
