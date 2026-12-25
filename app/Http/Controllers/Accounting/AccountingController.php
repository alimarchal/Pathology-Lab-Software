<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accounting\ReportRequest;
use App\Models\Accounting\Account;
use App\Models\Accounting\AccountingPeriod;
use App\Models\Accounting\JournalEntry;
use App\Services\Accounting\AccountRoles;
use App\Services\Accounting\LedgerChainService;
use App\Services\Accounting\PeriodService;
use App\Services\Accounting\Reports\ReportCatalog;
use App\Services\Accounting\ReportScope;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Overview, reports and ledger verification. JSON only (the React screens call these). Contracts: docs/api/accounting-contracts.md */
class AccountingController extends Controller
{
    public function overview(Request $request, AccountRoles $roles, PeriodService $periods, CurrentTenant $tenant): JsonResponse
    {
        Gate::authorize('viewAny', Account::class);
        $company = (string) $tenant->companyId();
        $user = $request->user();
        $period = $periods->ensure($company, Carbon::today());

        return response()->json([
            'enabled' => $roles->active($company),
            'currency' => config('accounting.currency'),
            'current_period' => ['id' => $period->id, 'name' => $period->name, 'starts_on' => $period->starts_on, 'ends_on' => $period->ends_on, 'status' => $period->status],
            'counts' => [
                'accounts' => Account::query()->count(),
                'draft_entries' => JournalEntry::query()->where('status', 'draft')->count(),
                'open_periods' => AccountingPeriod::query()->where('status', 'open')->count(),
            ],
            'ledger_head' => DB::table('accounting_ledger_heads')->where('company_id', $company)->first(['last_seq', 'last_hash', 'updated_at']),
            'reports' => collect(ReportCatalog::REPORTS)->map(fn ($r, $key) => ['key' => $key] + $r)->values(),
            'can' => collect(['view', 'reports', 'journal_create', 'journal_post', 'journal_reverse', 'chart_manage', 'periods_manage', 'banks_manage', 'payments_create', 'payments_void', 'ledger_verify'])
                ->mapWithKeys(fn ($a) => [$a => $user->can("accounting.{$a}")])
                ->merge(['periods_manage' => $user->can('manage', AccountingPeriod::class), 'periods_request' => $user->can('request', AccountingPeriod::class)])->all(),
        ]);
    }

    public function reports(): JsonResponse
    {
        Gate::authorize('accounting.reports');

        return response()->json(['reports' => collect(ReportCatalog::REPORTS)->map(fn ($r, $key) => ['key' => $key] + $r)->values()]);
    }

    public function report(ReportRequest $request, string $report, ReportCatalog $catalog, CurrentTenant $tenant): JsonResponse
    {
        abort_unless(isset(ReportCatalog::REPORTS[$report]), 404);
        $p = $request->validated();
        abort_if($report === 'account-statement' && empty($p['account_id']), 422, 'account_id is required.');
        $scope = ReportScope::resolve($tenant, $p['branch_id'] ?? null, $p['department_id'] ?? null);

        return response()->json($catalog->run($report, $scope, $p));
    }

    public function verify(LedgerChainService $chain, CurrentTenant $tenant): JsonResponse
    {
        Gate::authorize('accounting.ledger_verify');
        $result = $chain->verify((string) $tenant->companyId());

        return response()->json($result + ['ok' => $result['problems'] === []]);
    }
}
