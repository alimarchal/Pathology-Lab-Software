<?php

namespace App\Http\Controllers\Lab;

use App\Models\Catalog\Package;
use App\Models\Catalog\Test;
use App\Models\Party\CollectionCentre;
use App\Models\Party\CorporateClient;
use App\Models\Party\Patient;
use App\Models\Party\Referrer;
use App\Services\Lab\PricingService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Counter typeaheads (JSON only): the order screen's test/package picker and the referrer / centre / corporate / test searches
 * used by async filters. Read-only, tenant scoped through the models, limited to 30 rows, any counter permission may use them.
 */
class LookupController extends LabController
{
    private const ANY = ['orders.view', 'orders.create', 'orders.update', 'invoices.view', 'tests.view', 'referrers.view', 'commissions.view', 'coupons.view', 'coupons.manage'];

    public function __construct(private PricingService $pricing, private CurrentTenant $tenant) {}

    private function guard(Request $request): void
    {
        abort_unless($request->user()?->canAny(self::ANY), 403);
    }

    /** Escape LIKE wildcards in user input. */
    private function like(string $q): string
    {
        return '%'.addcslashes(trim($q), '\\%_').'%';
    }

    /** Tests and packages in one list: code / name / alias / short name match, department filter, price from the chosen list. */
    public function catalog(Request $request): JsonResponse
    {
        $this->guard($request);
        $d = $request->validate([
            'q' => ['nullable', 'string', 'max:80'], 'department_id' => ['nullable', 'uuid'], 'kind' => ['nullable', 'in:all,test,package'],
            'price_list_id' => ['nullable', 'uuid'], 'ids' => ['nullable', 'string', 'max:2000'], 'limit' => ['nullable', 'integer', 'between:1,60'],
        ]);
        $kind = $d['kind'] ?? 'all';
        $limit = (int) ($d['limit'] ?? 40);
        $q = trim((string) ($d['q'] ?? ''));
        $ids = array_values(array_filter(explode(',', (string) ($d['ids'] ?? '')), fn ($v) => preg_match('/^[0-9a-f-]{36}$/i', $v) === 1));
        $company = (string) $this->tenant->companyId();
        $priceListId = $d['price_list_id'] ?? $this->pricing->defaultPriceListId();

        $items = collect();

        if ($kind !== 'package') {
            $tests = Test::query()->where('tests.is_active', true)
                ->leftJoin('departments as dp', 'dp.id', '=', 'tests.department_id')
                ->leftJoin('sample_types as st', 'st.id', '=', 'tests.sample_type_id')
                ->leftJoin('price_list_items as pli', fn ($j) => $j->on('pli.test_id', '=', 'tests.id')->where('pli.price_list_id', $priceListId))
                ->when($d['department_id'] ?? null, fn ($w, $v) => $w->where('tests.department_id', $v))
                ->when($ids !== [], fn ($w) => $w->whereIn('tests.id', $ids))
                ->when($q !== '', function ($w) use ($q) {
                    $like = $this->like($q);
                    $w->where(fn ($x) => $x->where('tests.code', 'ilike', $like)->orWhere('tests.name', 'ilike', $like)->orWhere('tests.short_name', 'ilike', $like)
                        ->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('test_aliases as ta')->whereColumn('ta.test_id', 'tests.id')->where('ta.alias', 'ilike', $like)));
                })
                // exact code first, then prefix matches, then the rest
                ->orderByRaw('CASE WHEN lower(tests.code) = lower(?) THEN 0 WHEN tests.code ILIKE ? THEN 1 WHEN tests.name ILIKE ? THEN 2 ELSE 3 END', [$q, addcslashes($q, '\\%_').'%', addcslashes($q, '\\%_').'%'])
                ->orderBy('tests.sort_order')->orderBy('tests.name')
                ->limit($limit)
                ->get(['tests.id', 'tests.code', 'tests.name', 'tests.short_name', 'tests.base_price', 'tests.tat_hours', 'tests.fasting_required', 'tests.applicable_sex', 'tests.department_id', 'dp.name as department_name', 'dp.code as department_code', 'st.name as sample_type', 'pli.price as list_price']);

            $aliases = $tests->isEmpty() ? collect() : DB::table('test_aliases')->where('company_id', $company)->whereIn('test_id', $tests->pluck('id'))->get(['test_id', 'alias'])->groupBy('test_id');
            foreach ($tests as $t) {
                $items->push([
                    'type' => 'test', 'id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'price' => Money::fmt(Money::cents($t->list_price ?? $t->base_price)),
                    'department' => $t->department_id === null ? null : ['id' => $t->department_id, 'name' => $t->department_name, 'code' => $t->department_code],
                    'sample_type' => $t->sample_type, 'tat_hours' => (int) $t->tat_hours, 'fasting' => (bool) $t->fasting_required, 'sex' => $t->applicable_sex,
                    'aliases' => ($aliases[$t->id] ?? collect())->pluck('alias')->take(4)->values()->all(), 'includes' => [],
                ]);
            }
        }

        if ($kind !== 'test' && ($d['department_id'] ?? null) === null) {
            $packages = Package::query()->where('packages.is_active', true)
                ->leftJoin('price_list_items as pli', fn ($j) => $j->on('pli.package_id', '=', 'packages.id')->where('pli.price_list_id', $priceListId))
                ->when($ids !== [], fn ($w) => $w->whereIn('packages.id', $ids))
                ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('packages.code', 'ilike', $this->like($q))->orWhere('packages.name', 'ilike', $this->like($q))))
                ->orderBy('packages.name')->limit($limit)->get(['packages.id', 'packages.code', 'packages.name', 'packages.price', 'pli.price as list_price']);

            $children = $packages->isEmpty() ? collect() : DB::table('package_items as pi')->join('tests as t', 't.id', '=', 'pi.test_id')->where('pi.company_id', $company)
                ->whereIn('pi.package_id', $packages->pluck('id'))->orderBy('pi.sort_order')->get(['pi.package_id', 't.name'])->groupBy('package_id');
            foreach ($packages as $p) {
                $items->push([
                    'type' => 'package', 'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'price' => Money::fmt(Money::cents($p->list_price ?? $p->price)),
                    'department' => null, 'sample_type' => null, 'tat_hours' => null, 'fasting' => false, 'sex' => 'any', 'aliases' => [],
                    'includes' => ($children[$p->id] ?? collect())->pluck('name')->take(12)->values()->all(),
                ]);
            }
        }

        $departments = $q === '' && $ids === [] ? DB::table('departments')->where('company_id', $company)->whereNull('deleted_at')->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'code']) : collect();

        return response()->json(['data' => $items->take($limit)->values(), 'departments' => $departments, 'price_list_id' => $priceListId]);
    }

    /** Most ordered tests of the last 90 days: the counter's one-tap shortcuts. */
    public function popular(Request $request): JsonResponse
    {
        $this->guard($request);
        $company = (string) $this->tenant->companyId();
        $ids = DB::table('order_items')->where('company_id', $company)->whereNotNull('test_id')->whereNull('parent_item_id')->where('created_at', '>=', now()->subDays(90))
            ->groupBy('test_id')->orderByRaw('COUNT(*) DESC')->limit(12)->pluck('test_id')->all();

        return response()->json(['data' => $ids]);
    }

    public function tests(Request $request): JsonResponse
    {
        $this->guard($request);
        $q = $request->validate(['q' => ['nullable', 'string', 'max:80'], 'limit' => ['nullable', 'integer', 'between:1,30']]);
        $rows = Test::query()->where('is_active', true)->when(! empty($q['q']), fn ($w) => $w->where(fn ($x) => $x->where('name', 'ilike', $this->like($q['q']))->orWhere('code', 'ilike', $this->like($q['q']))))
            ->orderBy('name')->limit((int) ($q['limit'] ?? 15))->get(['id', 'code', 'name']);

        return response()->json(['data' => $rows]);
    }

    public function referrers(Request $request): JsonResponse
    {
        return $this->simple($request, Referrer::query()->where('is_active', true), ['id', 'code', 'name', 'kind as type']);
    }

    public function centres(Request $request): JsonResponse
    {
        return $this->simple($request, CollectionCentre::query()->where('is_active', true), ['id', 'code', 'name', 'city as type']);
    }

    public function corporates(Request $request): JsonResponse
    {
        return $this->simple($request, CorporateClient::query()->where('is_active', true), ['id', 'code', 'name']);
    }

    /** @param  Builder<Model>  $query */
    private function simple(Request $request, $query, array $columns): JsonResponse
    {
        $this->guard($request);
        $d = $request->validate(['q' => ['nullable', 'string', 'max:80'], 'id' => ['nullable', 'uuid'], 'limit' => ['nullable', 'integer', 'between:1,30']]);
        $rows = $query->when(! empty($d['id']), fn ($w) => $w->whereKey($d['id']))->when(! empty($d['q']), fn ($w) => $w->where(fn ($x) => $x->where('name', 'ilike', $this->like($d['q']))->orWhere('code', 'ilike', $this->like($d['q']))))
            ->orderBy('name')->limit((int) ($d['limit'] ?? 15))->get($columns);

        return response()->json(['data' => $rows]);
    }

    /** Counter view of one patient: what they owe, how much they have been billed and the open invoices (patient 360 header). */
    public function patientSummary(Request $request, string $patient): JsonResponse
    {
        abort_unless($request->user()?->can('patients.view'), 403);
        $model = Patient::query()->findOrFail($patient);
        $company = (string) $this->tenant->companyId();
        $inv = DB::table('invoices')->where('company_id', $company)->where('patient_id', $model->id)->where('status', '<>', 'void');
        $totals = (clone $inv)->selectRaw('COUNT(*) AS n, COALESCE(SUM(total),0) AS billed, COALESCE(SUM(amount_paid),0) AS paid, COALESCE(SUM(balance),0) AS due')->first();
        $open = (clone $inv)->where('balance', '>', 0)->orderBy('created_at')->limit(10)->get(['id', 'invoice_no', 'total', 'balance', 'due_date', 'status']);
        $orders = DB::table('orders')->where('company_id', $company)->where('patient_id', $model->id)->selectRaw('COUNT(*) AS n, MAX(ordered_at) AS last_at')->first();

        return response()->json(['data' => [
            'balance_due' => Money::fmt(Money::cents($totals->due)), 'billed' => Money::fmt(Money::cents($totals->billed)), 'paid' => Money::fmt(Money::cents($totals->paid)),
            'invoice_count' => (int) $totals->n, 'open_invoices' => $open, 'order_count' => (int) $orders->n, 'last_order_at' => $orders->last_at,
        ]]);
    }
}
