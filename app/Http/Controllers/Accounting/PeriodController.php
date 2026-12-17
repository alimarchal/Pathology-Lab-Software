<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\Accounting\AccountingPeriod;
use App\Services\Accounting\PeriodService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class PeriodController extends Controller
{
    public function __construct(private readonly PeriodService $periods) {}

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

    public function reopen(string $period): JsonResponse
    {
        $p = AccountingPeriod::query()->findOrFail($period);
        Gate::authorize('reopen', $p);

        return response()->json(['message' => 'Period reopened.', 'data' => $this->present($this->periods->reopen($p))]);
    }

    public function lock(Request $request, string $period): JsonResponse
    {
        $p = AccountingPeriod::query()->findOrFail($period);
        Gate::authorize('lock', $p);

        return response()->json(['message' => 'Period locked.', 'data' => $this->present($this->periods->lock($p, $request->user()))]);
    }

    /** @return array<string, mixed> */
    private function present(AccountingPeriod $p): array
    {
        return ['id' => $p->id, 'name' => $p->name, 'starts_on' => $p->starts_on->toDateString(), 'ends_on' => $p->ends_on->toDateString(), 'status' => $p->status,
            'closed_at' => $p->closed_at?->toIso8601String(), 'locked_at' => $p->locked_at?->toIso8601String()];
    }
}
