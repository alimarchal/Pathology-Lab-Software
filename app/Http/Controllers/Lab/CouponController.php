<?php

namespace App\Http\Controllers\Lab;

use App\Models\Billing\Coupon;
use App\Models\Billing\Discount;
use App\Support\Lab\LabDay;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

/** Coupon admin: list with usage, create, edit, switch off. Redemptions themselves are written by the order flow (append-only). */
class CouponController extends LabController
{
    public function __construct(private CurrentTenant $tenant) {}

    private function may(Request $request, string $perm): void
    {
        abort_unless($request->user()?->can($perm), 403);
    }

    public function index(Request $request): Response|JsonResponse
    {
        $this->may($request, 'coupons.view');
        $used = '(select count(*) from coupon_redemptions r where r.coupon_id = coupons.id and r.entry_type = \'redeem\' and not exists (select 1 from coupon_redemptions rv where rv.reverses_id = r.id))';

        $list = QueryBuilder::for(Coupon::query()->select('coupons.*')->selectRaw("$used as times_used")
            ->selectRaw('(select coalesce(sum(r.amount),0) from coupon_redemptions r where r.coupon_id = coupons.id and r.entry_type = \'redeem\' and not exists (select 1 from coupon_redemptions rv where rv.reverses_id = r.id)) as discount_given'))
            ->allowedFilters(
                AllowedFilter::partial('code'), AllowedFilter::partial('name'), AllowedFilter::exact('kind'), AllowedFilter::exact('is_active'),
                AllowedFilter::exact('referrer_id'), AllowedFilter::exact('corporate_client_id'), AllowedFilter::exact('branch_id'),
                AllowedFilter::callback('status', fn ($q, $v) => match ($v) {
                    'active' => $q->where('is_active', true)->where(fn ($x) => $x->whereNull('valid_to')->orWhere('valid_to', '>=', now()))->where(fn ($x) => $x->whereNull('valid_from')->orWhere('valid_from', '<=', now())),
                    'expired' => $q->where('valid_to', '<', now()),
                    'upcoming' => $q->where('valid_from', '>', now()),
                    'inactive' => $q->where('is_active', false),
                    'exhausted' => $q->whereNotNull('max_redemptions')->whereRaw("$used >= coupons.max_redemptions"),
                    default => $q,
                }),
                AllowedFilter::callback('valid_on', fn ($q, $v) => $q->where(fn ($x) => $x->whereNull('valid_from')->orWhere('valid_from', '<=', $v))->where(fn ($x) => $x->whereNull('valid_to')->orWhere('valid_to', '>=', $v))),
                AllowedFilter::callback('min_value', fn ($q, $v) => $q->where('value', '>=', (float) $v)),
                AllowedFilter::callback('max_value', fn ($q, $v) => $q->where('value', '<=', (float) $v)),
            )
            ->allowedSorts('code', 'name', 'kind', 'value', 'valid_to', 'created_at', 'is_active')->defaultSort('-created_at')
            ->paginate($this->perPage($request))->withQueryString();

        return $this->page($request, 'Lab/Billing/Coupons', ['coupons' => $list, 'filters' => $request->query('filter', []), 'can' => ['manage' => $request->user()->can('coupons.manage')]]);
    }

    public function show(Request $request, string $coupon): JsonResponse
    {
        $this->may($request, 'coupons.view');
        $model = Coupon::query()->with(['referrer:id,name', 'corporateClient:id,name', 'test:id,name,code', 'package:id,name,code'])->findOrFail($coupon);
        $company = (string) $this->tenant->companyId();
        $rows = DB::table('coupon_redemptions as r')->join('invoices as i', 'i.id', '=', 'r.invoice_id')->leftJoin('patients as p', 'p.id', '=', 'r.patient_id')
            ->where('r.company_id', $company)->where('r.coupon_id', $model->id)->orderByDesc('r.redeemed_at')->limit(50)
            ->get(['r.id', 'r.entry_type', 'r.amount', 'r.redeemed_at', 'i.invoice_no', 'i.id as invoice_id', 'p.name as patient_name', 'p.mrn as patient_mrn']);

        return response()->json(['data' => $model->toArray() + ['times_used' => $model->timesUsed(), 'redemptions' => $rows]]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $this->may($request, 'coupons.manage');
        $coupon = Coupon::create($this->validated($request) + ['created_by' => $request->user()->getKey()]);

        return $this->done($request, 'Coupon created.', $coupon->only(['id', 'code', 'name', 'kind']), 201);
    }

    public function update(Request $request, string $coupon): JsonResponse|RedirectResponse
    {
        $this->may($request, 'coupons.manage');
        $model = Coupon::query()->findOrFail($coupon);
        $model->update($this->validated($request, $model));

        return $this->done($request, 'Coupon updated.', $model->refresh()->only(['id', 'code', 'name', 'kind', 'is_active']));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Coupon $existing = null): array
    {
        $company = (string) $this->tenant->companyId();
        $d = $request->validate([
            'code' => ['required', 'string', 'min:2', 'max:40', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('coupons', 'code')->where(fn ($q) => $q->where('company_id', $company)->whereNull('deleted_at'))->ignore($existing?->id)],
            'name' => ['required', 'string', 'max:150'],
            'kind' => ['required', 'in:percent,flat,free_test,free_package'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'test_id' => ['nullable', 'uuid', 'required_if:kind,free_test'], 'package_id' => ['nullable', 'uuid', 'required_if:kind,free_package'],
            'max_discount_amount' => ['nullable', 'numeric', 'gt:0', 'max:99999999'], 'min_invoice_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'valid_from' => ['nullable', 'date'], 'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'max_redemptions' => ['nullable', 'integer', 'min:1', 'max:10000000'], 'max_per_patient' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'referrer_id' => ['nullable', 'uuid'], 'corporate_client_id' => ['nullable', 'uuid'], 'branch_id' => ['nullable', 'uuid'],
            'is_active' => ['boolean'],
        ]);

        $kind = $d['kind'];
        if (in_array($kind, ['percent', 'flat'], true) && (float) ($d['value'] ?? 0) <= 0) {
            abort(response()->json(['message' => 'The value must be greater than zero.', 'errors' => ['value' => ['The value must be greater than zero.']]], 422));
        }
        if ($kind === 'percent' && (float) $d['value'] > 100) {
            abort(response()->json(['message' => 'A percentage cannot be above 100.', 'errors' => ['value' => ['A percentage cannot be above 100.']]], 422));
        }
        $d['value'] = in_array($kind, ['percent', 'flat'], true) ? $d['value'] : 0;
        $d['test_id'] = $kind === 'free_test' ? $d['test_id'] : null;
        $d['package_id'] = $kind === 'free_package' ? $d['package_id'] : null;
        $d['min_invoice_amount'] = $d['min_invoice_amount'] ?? 0;
        $d['is_active'] = (bool) ($d['is_active'] ?? true);
        unset($d['_']);

        return $d;
    }

    /** Discounts report: every manual / coupon / waiver discount on invoices, who asked, who approved. */
    public function discounts(Request $request): Response|JsonResponse
    {
        abort_unless($request->user()?->canAny(['invoices.view', 'discounts.approve', 'coupons.view']), 403);

        $list = QueryBuilder::for(Discount::query()->join('invoices as i', 'i.id', '=', 'discounts.invoice_id')->leftJoin('patients as p', 'p.id', '=', 'i.patient_id')
            ->leftJoin('users as rq', 'rq.id', '=', 'discounts.requested_by')->leftJoin('users as ap', 'ap.id', '=', 'discounts.approved_by')->leftJoin('coupons as c', 'c.id', '=', 'discounts.coupon_id')
            ->where('discounts.company_id', (string) $this->tenant->companyId())
            ->select(['discounts.id', 'discounts.mode', 'discounts.value', 'discounts.amount', 'discounts.reason', 'discounts.source', 'discounts.type_key', 'discounts.type_name', 'discounts.created_at', 'discounts.approved_at', 'i.id as invoice_id', 'i.invoice_no', 'p.name as patient_name', 'p.mrn as patient_mrn', 'rq.name as requested_by_name', 'ap.name as approved_by_name', 'c.code as coupon_code']))
            ->allowedFilters(
                AllowedFilter::exact('source', 'discounts.source'), AllowedFilter::exact('type', 'discounts.type_key'), AllowedFilter::exact('mode', 'discounts.mode'), AllowedFilter::exact('requested_by', 'discounts.requested_by'), AllowedFilter::exact('approved_by', 'discounts.approved_by'),
                AllowedFilter::exact('coupon_id', 'discounts.coupon_id'), AllowedFilter::partial('invoice_no', 'i.invoice_no'), AllowedFilter::partial('patient_name', 'p.name'), AllowedFilter::partial('reason', 'discounts.reason'),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('discounts.created_at', '>=', LabDay::start($v))),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('discounts.created_at', '<', LabDay::after($v))),
                AllowedFilter::callback('min_amount', fn ($q, $v) => $q->where('discounts.amount', '>=', (float) $v)),
                AllowedFilter::callback('max_amount', fn ($q, $v) => $q->where('discounts.amount', '<=', (float) $v)),
                AllowedFilter::callback('needs_approval', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereNull('discounts.approved_by') : $q),
            )
            ->allowedSorts(AllowedSort::field('created_at', 'discounts.created_at'), AllowedSort::field('amount', 'discounts.amount'), AllowedSort::field('source', 'discounts.source'))
            ->defaultSort('-discounts.created_at')
            ->paginate($this->perPage($request))->withQueryString();

        $totals = DB::table('discounts')->where('company_id', (string) $this->tenant->companyId())->selectRaw('COALESCE(SUM(amount),0) as total, COUNT(*) as n')->first();

        return $this->page($request, 'Lab/Billing/Discounts', ['discounts' => $list, 'filters' => $request->query('filter', []), 'totals' => ['count' => (int) $totals->n, 'amount' => Money::fmt(Money::cents($totals->total))]]);
    }
}
