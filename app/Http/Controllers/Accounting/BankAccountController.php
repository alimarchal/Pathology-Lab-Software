<?php

namespace App\Http\Controllers\Accounting;

use App\Exceptions\AccountingException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Accounting\BankAccountRequest;
use App\Http\Requests\Accounting\ReconcileRequest;
use App\Models\Accounting\BankAccount;
use App\Services\Accounting\BankReconciliationService;
use App\Services\Accounting\ReportScope;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class BankAccountController extends Controller
{
    public function __construct(private readonly BankReconciliationService $recon, private readonly CurrentTenant $tenant) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', BankAccount::class);

        $list = QueryBuilder::for(BankAccount::query()->with('account:id,code,name'))
            ->allowedFilters(AllowedFilter::exact('kind'), AllowedFilter::exact('branch_id'), AllowedFilter::exact('is_active'), AllowedFilter::partial('name'))
            ->allowedSorts('name', 'created_at')->defaultSort('name')
            ->paginate(max(1, min((int) $request->integer('per_page', 50), 100)))->withQueryString();

        return response()->json($list->through(fn (BankAccount $b) => $this->present($b)));
    }

    public function store(BankAccountRequest $request): JsonResponse
    {
        Gate::authorize('create', BankAccount::class);

        return response()->json(['message' => 'Bank account added.', 'data' => $this->present(BankAccount::query()->create($request->validated())->load('account:id,code,name'))], 201);
    }

    public function update(BankAccountRequest $request, string $bank): JsonResponse
    {
        $b = BankAccount::query()->findOrFail($bank);
        Gate::authorize('update', $b);
        $b->fill($request->validated())->save();

        return response()->json(['message' => 'Bank account updated.', 'data' => $this->present($b->load('account:id,code,name'))]);
    }

    public function unreconciled(Request $request, string $bank): JsonResponse
    {
        $b = BankAccount::query()->findOrFail($bank);
        Gate::authorize('reconcile', $b);
        $this->assertWholeAccount($b);

        return response()->json(['data' => $this->recon->unreconciled($b, $request->query('up_to'))->limit(1000)->get()]);
    }

    public function reconcile(ReconcileRequest $request, string $bank): JsonResponse
    {
        $b = BankAccount::query()->findOrFail($bank);
        Gate::authorize('reconcile', $b);
        $this->assertWholeAccount($b);

        $r = $this->recon->reconcile($b, $request->validated(), $request->user());

        return response()->json(['message' => 'Reconciliation completed.', 'data' => ['id' => $r->id, 'statement_date' => $r->statement_date->toDateString(), 'statement_balance' => $r->statement_balance, 'book_balance' => $r->book_balance, 'status' => $r->status]], 201);
    }

    public function reconciliations(string $bank): JsonResponse
    {
        $b = BankAccount::query()->findOrFail($bank);
        Gate::authorize('view', $b);
        $this->assertWholeAccount($b);

        return response()->json(['data' => DB::table('accounting_reconciliations')->where('company_id', $b->company_id)->where('bank_account_id', $b->id)->orderByDesc('statement_date')->limit(50)
            ->get(['id', 'statement_date', 'statement_balance', 'book_balance', 'status', 'completed_at'])]);
    }

    /** A bank account of the whole company holds the money of every branch: its lines and balances are for people who work in all of them. */
    private function assertWholeAccount(BankAccount $b): void
    {
        if ($b->branch_id === null && ! ReportScope::resolve($this->tenant, 'all')->coversCompany()) {
            throw new AccountingException('This bank account belongs to the whole company. Someone who works in every branch has to reconcile it.', 'branch_forbidden', 403);
        }
    }

    /** @return array<string, mixed> */
    private function present(BankAccount $b): array
    {
        return ['id' => $b->id, 'name' => $b->name, 'kind' => $b->kind, 'branch_id' => $b->branch_id, 'bank_name' => $b->bank_name, 'account_no_masked' => $b->account_no ? str_repeat('*', max(0, strlen($b->account_no) - 4)).substr($b->account_no, -4) : null,
            'is_default' => $b->is_default, 'is_active' => $b->is_active, 'account' => $b->relationLoaded('account') ? $b->account->only(['id', 'code', 'name']) : null];
    }
}
