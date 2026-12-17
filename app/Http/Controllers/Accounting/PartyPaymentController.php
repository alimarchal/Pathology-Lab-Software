<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accounting\PartyPaymentRequest;
use App\Models\Accounting\PartyPayment;
use App\Services\Accounting\PartyPaymentService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class PartyPaymentController extends Controller
{
    public function __construct(private readonly PartyPaymentService $payments) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', PartyPayment::class);

        $list = QueryBuilder::for(PartyPayment::query())
            ->allowedFilters(AllowedFilter::exact('status'), AllowedFilter::exact('direction'), AllowedFilter::exact('method'), AllowedFilter::exact('party_id'), AllowedFilter::exact('branch_id'),
                AllowedFilter::partial('reference'), AllowedFilter::callback('from', fn ($q, $v) => $q->where('paid_on', '>=', $v)), AllowedFilter::callback('to', fn ($q, $v) => $q->where('paid_on', '<=', $v)))
            ->allowedSorts('paid_on', 'amount', 'created_at')->defaultSort('-paid_on', '-created_at')
            ->paginate(max(1, min((int) $request->integer('per_page', 25), 100)))->withQueryString();

        $names = $this->partyNames($list->getCollection()->pluck('party_id')->unique()->all());

        return response()->json($list->through(fn (PartyPayment $p) => $this->present($p) + ['party' => $names[$p->party_id] ?? null]));
    }

    public function store(PartyPaymentRequest $request): JsonResponse
    {
        Gate::authorize('create', PartyPayment::class);

        return response()->json(['message' => 'Payment recorded.', 'data' => $this->present($this->payments->create($request->validated(), $request->user()))], 201);
    }

    public function void(Request $request, string $payment): JsonResponse
    {
        $p = PartyPayment::query()->findOrFail($payment);
        Gate::authorize('void', $p);
        $d = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return response()->json(['message' => 'Payment voided.', 'data' => $this->present($this->payments->void($p, $d['reason'], $request->user()))]);
    }

    /**
     * Display names of the sub-ledger parties of a page of payments (read-only helper for the list screen).
     *
     * @param  list<string>  $ids
     * @return array<string, array{type: string, name: string|null}>
     */
    private function partyNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('accounting_parties as p')
            ->leftJoin('patients as pt', fn ($j) => $j->on('pt.id', '=', 'p.patient_id')->on('pt.company_id', '=', 'p.company_id'))
            ->leftJoin('corporate_clients as cc', fn ($j) => $j->on('cc.id', '=', 'p.corporate_client_id')->on('cc.company_id', '=', 'p.company_id'))
            ->leftJoin('suppliers as sup', fn ($j) => $j->on('sup.id', '=', 'p.supplier_id')->on('sup.company_id', '=', 'p.company_id'))
            ->leftJoin('referrers as rf', fn ($j) => $j->on('rf.id', '=', 'p.referrer_id')->on('rf.company_id', '=', 'p.company_id'))
            ->where('p.company_id', app(CurrentTenant::class)->companyId())->whereIn('p.id', $ids)
            ->get(['p.id', 'p.party_type', DB::raw('COALESCE(pt.name, cc.name, sup.name, rf.name) as name')])
            ->mapWithKeys(fn ($r) => [$r->id => ['type' => $r->party_type, 'name' => $r->name]])->all();
    }

    /** @return array<string, mixed> */
    private function present(PartyPayment $p): array
    {
        return ['id' => $p->id, 'branch_id' => $p->branch_id, 'party_id' => $p->party_id, 'direction' => $p->direction, 'method' => $p->method, 'bank_account_id' => $p->bank_account_id,
            'amount' => $p->amount, 'paid_on' => $p->paid_on->toDateString(), 'reference' => $p->reference, 'status' => $p->status, 'void_reason' => $p->void_reason];
    }
}
