<?php

namespace App\Http\Controllers\Lab;

use App\Models\Catalog\Package;
use App\Models\Catalog\Test;
use App\Models\Party\CollectionCentre;
use App\Models\Party\CorporateClient;
use App\Models\Party\Patient;
use App\Models\Party\Referrer;
use App\Services\AuditLogger;
use App\Services\Lab\PricingService;
use App\Services\Lab\RepeatTestLookup;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Counter typeaheads (JSON only): the order screen's test/package picker and the referrer / centre / corporate / test searches
 * used by async filters. Read-only, tenant scoped through the models, limited to 30 rows, any counter permission may use them.
 */
class LookupController extends LabController
{
    private const ANY = ['orders.view', 'orders.create', 'orders.update', 'invoices.view', 'tests.view', 'referrers.view', 'commissions.view', 'coupons.view', 'coupons.manage'];

    public function __construct(private PricingService $pricing, private CurrentTenant $tenant, private RepeatTestLookup $repeats) {}

    /** @param ?string $must the permission of the thing being searched: a denied or switched-off referrers.view / coupons.view cannot search it even with other counter permissions */
    private function guard(Request $request, ?string $must = null): void
    {
        abort_unless($request->user()?->canAny(self::ANY), 403);
        abort_if($must !== null && ! $request->user()->can($must), 403);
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
                    'price_needed' => Money::cents($t->list_price ?? $t->base_price) <= 0,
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
                    'price_needed' => Money::cents($p->list_price ?? $p->price) <= 0,
                    'department' => null, 'sample_type' => null, 'tat_hours' => null, 'fasting' => false, 'sex' => 'any', 'aliases' => [],
                    'includes' => ($children[$p->id] ?? collect())->pluck('name')->take(12)->values()->all(),
                ]);
            }
        }

        $departments = $q === '' && $ids === [] ? DB::table('departments')->where('company_id', $company)->whereNull('deleted_at')->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'code']) : collect();

        return response()->json(['data' => $items->take($limit)->values(), 'departments' => $departments, 'price_list_id' => $priceListId, 'can_override_price' => $request->user()->can('orders.price_override'), 'can_save_price' => $request->user()->can('price_lists.manage')]);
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
        return $this->simple($request, Referrer::query()->where('is_active', true), ['id', 'code', 'name', 'kind as type'], 'referrers.view');
    }

    public function centres(Request $request): JsonResponse
    {
        return $this->simple($request, CollectionCentre::query()->where('is_active', true), ['id', 'code', 'name', 'city as type'], 'collection_centres.view');
    }

    public function corporates(Request $request): JsonResponse
    {
        return $this->simple($request, CorporateClient::query()->where('is_active', true), ['id', 'code', 'name'], 'corporate_clients.view');
    }

    /** @param  Builder<Model>  $query */
    private function simple(Request $request, $query, array $columns, string $must): JsonResponse
    {
        $this->guard($request, $must);
        $d = $request->validate(['q' => ['nullable', 'string', 'max:80'], 'id' => ['nullable', 'uuid'], 'limit' => ['nullable', 'integer', 'between:1,30']]);
        $rows = $query->when(! empty($d['id']), fn ($w) => $w->whereKey($d['id']))->when(! empty($d['q']), fn ($w) => $w->where(fn ($x) => $x->where('name', 'ilike', $this->like($d['q']))->orWhere('code', 'ilike', $this->like($d['q']))))
            ->orderBy('name')->limit((int) ($d['limit'] ?? 15))->get($columns);

        return response()->json(['data' => $rows]);
    }

    /**
     * Repeat-test awareness (addendum 26) for the New order basket and the appointment drawer: GET /lab/patients/{patient}/repeat-check?items=test:UUID,package:UUID
     * One answer per requested item: status open_today (red) | within_window (amber) | info (done before) | null, per contained test for a package.
     * Warns, never blocks. Constant query budget whatever the basket size.
     */
    public function repeatCheck(Request $request, string $patient): JsonResponse
    {
        $this->guardRepeat($request);
        Patient::query()->findOrFail($patient);
        $d = $request->validate(['items' => ['required', 'string', 'max:6000'], 'exclude_order_id' => ['nullable', 'uuid']]);

        $items = collect(explode(',', $d['items']))->map(fn ($p) => explode(':', trim($p), 2))
            ->filter(fn ($p) => count($p) === 2 && in_array($p[0], ['test', 'package'], true) && preg_match('/^[0-9a-f-]{36}$/i', $p[1]) === 1)
            ->map(fn ($p) => ['type' => $p[0], 'id' => strtolower($p[1])])->unique(fn ($i) => $i['type'].$i['id'])->take(100)->values()->all();

        return response()->json(['data' => $this->repeats->check($patient, $items, $d['exclude_order_id'] ?? null)]);
    }

    /** Tests the patient had before, newest first, with their repeat status: the patient page history. */
    public function recentTests(Request $request, string $patient): JsonResponse
    {
        $this->guardRepeat($request);
        Patient::query()->findOrFail($patient);

        return response()->json(['data' => $this->repeats->recent($patient, 40)]);
    }

    /** "View previous result", one click from the badge: the latest released result set of ONE test for this patient (read is audited). */
    public function previousResult(Request $request, string $patient, string $test): JsonResponse
    {
        $this->guardRepeat($request);
        $model = Patient::query()->findOrFail($patient);
        Test::query()->findOrFail($test);
        $company = (string) $this->tenant->companyId();

        $item = DB::table('order_items as oi')->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->where('o.company_id', $company)->where('oi.company_id', $company)->where('o.patient_id', $model->id)->where('oi.test_id', $test)->where('oi.status', '<>', 'cancelled')->where('o.status', '<>', 'cancelled')
            ->whereExists(fn ($e) => $e->select(DB::raw(1))->from('results as r')->whereColumn('r.order_item_id', 'oi.id')->whereIn('r.status', ['approved', 'amended']))
            ->orderByDesc('o.ordered_at')->first(['oi.id as item_id', 'o.id as order_id', 'o.order_no', 'o.ordered_at']);

        if ($item === null) {
            return response()->json(['data' => null]);
        }

        $rows = DB::table('results as r')->join('test_parameters as tp', 'tp.id', '=', 'r.parameter_id')->where('r.company_id', $company)->where('r.order_item_id', $item->item_id)
            ->whereIn('r.status', ['approved', 'amended'])->where('tp.kind', 'parameter')->orderBy('tp.sort_order')->limit(80)
            ->get(['tp.name', 'r.value_numeric', 'r.value_text', 'r.unit_snapshot', 'r.flag', 'r.ref_low', 'r.ref_high', 'r.ref_text']);

        app(AuditLogger::class)->viewed($model, ['via' => 'previous-result', 'order_no' => $item->order_no]);

        $num = fn ($v) => $v === null ? null : rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');

        return response()->json(['data' => [
            'order_id' => $item->order_id, 'order_no' => $item->order_no, 'at' => Carbon::parse($item->ordered_at)->toIso8601String(),
            'parameters' => $rows->map(fn ($r) => [
                'name' => $r->name, 'value' => $r->value_numeric !== null ? $num($r->value_numeric) : $r->value_text, 'unit' => $r->unit_snapshot, 'flag' => $r->flag,
                'range' => $r->ref_text ?: ($r->ref_low !== null || $r->ref_high !== null ? trim(($num($r->ref_low) ?? '').' - '.($num($r->ref_high) ?? ''), ' -') : null),
            ])->values(),
        ]]);
    }

    private function guardRepeat(Request $request): void
    {
        abort_unless($request->user()?->canAny(['orders.create', 'orders.view', 'results.view', 'patients.view', 'appointments.create', 'appointments.view']), 403);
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
