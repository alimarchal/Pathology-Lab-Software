<?php

namespace App\Http\Controllers\Lab;

use App\Http\Requests\Lab\PayoutRequest;
use App\Http\Requests\Lab\ShiftRequest;
use App\Models\Billing\CashierShift;
use App\Models\Billing\CommissionPayout;
use App\Models\Billing\ReferrerCommission;
use App\Services\Lab\CommissionService;
use App\Services\Lab\ShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** Cashier shifts, the day-close sheet and referrer commissions / payouts. */
class CashierController extends LabController
{
    public function __construct(private ShiftService $shifts, private CommissionService $commissions) {}

    public function shifts(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', CashierShift::class);
        $all = $request->user()->can('shifts.view_all');

        $list = QueryBuilder::for(CashierShift::query()->select('cashier_shifts.*')->selectRaw('(select u.name from users u where u.id = cashier_shifts.user_id) as user_name')->when(! $all, fn ($q) => $q->where('user_id', $request->user()->getKey())))
            ->allowedFilters(AllowedFilter::exact('status'), AllowedFilter::exact('user_id'), AllowedFilter::exact('branch_id'),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('opened_at', '>=', $v)),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('opened_at', '<', Carbon::parse($v)->addDay()->startOfDay())),
                AllowedFilter::callback('has_variance', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('status', 'closed')->where('variance', '<>', 0) : $q))
            ->allowedSorts('opened_at', 'closed_at', 'variance', 'status')->defaultSort('-opened_at')
            ->paginate($this->perPage($request))->withQueryString();

        return $this->page($request, 'Lab/Cashier/Shifts', ['shifts' => $list, 'current' => ($c = $this->shifts->current($request->user())) === null ? null : $this->shifts->summary($c), 'filters' => $request->query('filter', [])]);
    }

    public function current(Request $request): JsonResponse
    {
        $this->allow('viewAny', CashierShift::class);
        $c = $this->shifts->current($request->user());

        return response()->json(['data' => $c === null ? null : $this->shifts->summary($c)]);
    }

    public function open(ShiftRequest $request): JsonResponse|RedirectResponse
    {
        $this->allow('open', CashierShift::class);

        return $this->done($request, 'Shift opened.', $this->shifts->summary($this->shifts->open($request->user(), (float) ($request->validated('opening_cash') ?? 0))), 201);
    }

    public function close(ShiftRequest $request, string $shift): JsonResponse|RedirectResponse
    {
        $model = CashierShift::query()->findOrFail($shift);
        $this->allow('close', CashierShift::class);
        if ($model->user_id !== $request->user()->getKey() && ! $request->user()->can('shifts.view_all')) {
            abort(403, 'This shift belongs to another cashier.');
        }

        return $this->done($request, 'Shift closed.', $this->shifts->summary($this->shifts->close($model, (float) $request->validated('counted_cash'), $request->user(), $request->validated('notes'))));
    }

    public function summary(Request $request, string $shift): JsonResponse
    {
        $model = CashierShift::query()->findOrFail($shift);
        if ($model->user_id !== $request->user()->getKey()) {
            $this->allow('viewAll', CashierShift::class);
        }

        return response()->json(['data' => $this->shifts->summary($model)]);
    }

    public function dayClose(Request $request): JsonResponse
    {
        $this->allow('viewAll', CashierShift::class);
        $date = $request->validate(['date' => ['nullable', 'date']])['date'] ?? now()->toDateString();

        return response()->json(['data' => $this->shifts->daySummary($date)]);
    }

    public function commissions(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', ReferrerCommission::class);

        $list = QueryBuilder::for(ReferrerCommission::query()->select('referrer_commissions.*')->selectRaw('(select r.name from referrers r where r.id = referrer_commissions.referrer_id) as referrer_name'))
            ->allowedFilters(AllowedFilter::exact('referrer_id'), AllowedFilter::exact('status'), AllowedFilter::exact('payout_id'), AllowedFilter::exact('invoice_item_id'),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('accrued_at', '>=', $v)),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('accrued_at', '<', Carbon::parse($v)->addDay()->startOfDay())),
                AllowedFilter::callback('unpaid', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereNull('payout_id')->whereIn('status', ['accrued', 'approved']) : $q))
            ->allowedSorts('accrued_at', 'commission_amount', 'status')->defaultSort('-accrued_at')
            ->paginate($this->perPage($request))->withQueryString();

        return $this->page($request, 'Lab/Commissions/Index', ['commissions' => $list, 'filters' => $request->query('filter', [])]);
    }

    public function payouts(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', CommissionPayout::class);

        $list = QueryBuilder::for(CommissionPayout::query()->select('commission_payouts.*')->selectRaw('(select r.name from referrers r where r.id = commission_payouts.referrer_id) as referrer_name'))
            ->allowedFilters(AllowedFilter::exact('referrer_id'), AllowedFilter::exact('status'), AllowedFilter::exact('method'), AllowedFilter::partial('payout_no'),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('paid_at', '>=', $v)),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('paid_at', '<', Carbon::parse($v)->addDay()->startOfDay())))
            ->allowedSorts('paid_at', 'total_amount', 'payout_no', 'created_at')->defaultSort('-created_at')
            ->paginate($this->perPage($request))->withQueryString();

        return $this->page($request, 'Lab/Commissions/Payouts', ['payouts' => $list, 'filters' => $request->query('filter', [])]);
    }

    public function payoutPreview(Request $request): JsonResponse
    {
        $this->allow('viewAny', ReferrerCommission::class);
        $d = $request->validate(['referrer_id' => ['required', 'uuid'], 'from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from']]);

        return response()->json(['data' => $this->commissions->preview($d['referrer_id'], $d['from'], $d['to'])]);
    }

    public function payout(PayoutRequest $request): JsonResponse|RedirectResponse
    {
        $this->allow('pay', CommissionPayout::class);
        $d = $request->validated();
        $p = $this->commissions->payout($d['referrer_id'], $d['from'], $d['to'], $d['method'], $request->user(), $d['reference'] ?? null, $d['notes'] ?? null);

        return $this->done($request, 'Payout recorded.', $p->only(['id', 'payout_no', 'referrer_id', 'total_amount', 'method', 'status', 'paid_at']), 201);
    }
}
