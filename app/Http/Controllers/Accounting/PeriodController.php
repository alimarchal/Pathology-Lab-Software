<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\Accounting\AccountingPeriod;
use App\Models\Accounting\PeriodRequest;
use App\Services\Accounting\PeriodRequestService;
use App\Services\Accounting\PeriodService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class PeriodController extends Controller
{
    public function __construct(private readonly PeriodService $periods, private readonly PeriodRequestService $asks, private readonly CurrentTenant $tenant) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', AccountingPeriod::class);

        $list = QueryBuilder::for(AccountingPeriod::query())
            ->allowedFilters(AllowedFilter::exact('status'), AllowedFilter::callback('year', fn ($q, $v) => $q->whereYear('starts_on', (int) $v)))
            ->allowedSorts('starts_on', 'name')->defaultSort('-starts_on')
            ->paginate(max(1, min((int) $request->integer('per_page', 24), 100)))->withQueryString();

        return response()->json($list->through(fn (AccountingPeriod $p) => $this->present($p)));
    }

    public function close(Request $request, string $period): JsonResponse
    {
        $p = AccountingPeriod::query()->findOrFail($period);
        Gate::authorize('close', $p);

        return response()->json(['message' => 'Period closed.', 'data' => $this->present($this->periods->close($p, $request->user()))]);
    }

    public function reopen(Request $request, string $period): JsonResponse
    {
        $p = AccountingPeriod::query()->findOrFail($period);
        Gate::authorize('reopen', $p);

        return response()->json(['message' => 'Period reopened.', 'data' => $this->present($this->periods->reopen($p, $request->user()))]);
    }

    public function lock(Request $request, string $period): JsonResponse
    {
        $p = AccountingPeriod::query()->findOrFail($period);
        Gate::authorize('lock', $p);

        return response()->json(['message' => 'Period locked.', 'data' => $this->present($this->periods->lock($p, $request->user()))]);
    }

    /** Waiting requests first, then the latest answered ones. A branch sees its own; people who work in every branch see all. */
    public function requests(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', AccountingPeriod::class);

        $list = PeriodRequest::query()->with(['period:id,name,status', 'branch:id,name', 'requester:id,name', 'decider:id,name'])
            ->whereIn('branch_id', $this->tenant->accessibleBranchIds($request->user()))
            ->orderByRaw("(status = 'pending') DESC")->orderByDesc('created_at')->limit(20)->get();

        return response()->json(['data' => $list->map(fn (PeriodRequest $r) => $this->presentRequest($r))]);
    }

    public function ask(Request $request, string $period): JsonResponse
    {
        $p = AccountingPeriod::query()->findOrFail($period);
        Gate::authorize('request', $p);
        $d = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']]);

        return response()->json(['message' => 'Request sent.', 'data' => $this->presentRequest($this->asks->ask($p, trim($d['reason']), $request->user()))], 201);
    }

    public function decline(Request $request, string $ask): JsonResponse
    {
        $r = PeriodRequest::query()->findOrFail($ask);
        Gate::authorize('manage', AccountingPeriod::class);
        $d = $request->validate(['note' => ['required', 'string', 'min:3', 'max:300']]);

        return response()->json(['message' => 'Request declined.', 'data' => $this->presentRequest($this->asks->decline($r, trim($d['note']), $request->user()))]);
    }

    /** @return array<string, mixed> */
    private function presentRequest(PeriodRequest $r): array
    {
        return ['id' => $r->id, 'period_id' => $r->accounting_period_id, 'period' => $r->period?->name, 'period_status' => $r->period?->status, 'branch' => $r->branch?->name,
            'reason' => $r->reason, 'status' => $r->status, 'requested_by' => $r->requester?->name, 'created_at' => $r->created_at->toIso8601String(),
            'decided_by' => $r->decider?->name, 'decided_at' => $r->decided_at?->toIso8601String(), 'decision_note' => $r->decision_note];
    }

    /** @return array<string, mixed> */
    private function present(AccountingPeriod $p): array
    {
        return ['id' => $p->id, 'name' => $p->name, 'starts_on' => $p->starts_on->toDateString(), 'ends_on' => $p->ends_on->toDateString(), 'status' => $p->status,
            'closed_at' => $p->closed_at?->toIso8601String(), 'locked_at' => $p->locked_at?->toIso8601String()];
    }
}
