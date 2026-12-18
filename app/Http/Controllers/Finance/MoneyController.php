<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\FinanceEntryRequest;
use App\Models\Accounting\FinanceEntry;
use App\Models\Platform\Attachment;
use App\Models\User;
use App\Services\Accounting\AccountRoles;
use App\Services\Accounting\FinanceService;
use App\Services\Accounting\PeriodService;
use App\Services\Storage\AttachmentService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Money in / Money out (simple mode). The page is tiny; everything else is JSON under /finance/money. Access: any finance.* permission opens it,
 * but each kind of entry needs its own permission, branch scope applies everywhere, and people without finance.view see only their own entries.
 */
class MoneyController extends Controller
{
    /** Permission => flag name sent to the page. */
    private const FLAGS = ['view', 'expense_create', 'income_create', 'supplier_pay', 'client_receive', 'cash_transfer', 'expense_approve', 'reverse'];

    public function __construct(private readonly FinanceService $finance, private readonly CurrentTenant $tenant) {}

    public function page(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Finance/Money', ['can' => collect(self::FLAGS)->mapWithKeys(fn (string $a) => [$a => $user->can("finance.{$a}")])->all()]);
    }

    public function options(Request $request): JsonResponse
    {
        $user = $request->user();
        $company = (string) $user->company_id;
        $branch = $this->tenant->branchId();
        $banks = DB::table('accounting_bank_accounts')->where('company_id', $company)->where('kind', 'bank')->where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get(['id', 'name', 'bank_name', 'account_no']);

        $cash = null;
        if ($user->can('finance.view') && $branch !== null) {
            $account = DB::table('accounting_account_roles')->where('company_id', $company)->where('role', 'cash')->where('branch_id', $branch)->value('account_id');
            $cash = $account === null ? '0.00' : Money::fmt(Money::cents((string) DB::table('accounting_journal_entry_lines')->where('company_id', $company)->where('account_id', $account)->where('is_posted', true)->sum(DB::raw('debit - credit'))));
        }

        return response()->json(['data' => [
            'enabled' => app(AccountRoles::class)->active($company),
            'expense_categories' => array_keys(FinanceService::EXPENSE_CATEGORIES),
            'income_categories' => array_keys(FinanceService::INCOME_CATEGORIES),
            'banks' => $banks->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'account_no' => $b->account_no])->all(),
            'threshold' => $this->finance->threshold(),
            'cash_in_hand' => $cash,
            'today' => app(PeriodService::class)->today($company),
            'backdate_days' => FinanceService::BACKDATE_DAYS,
        ]]);
    }

    /** Type-ahead for the supplier and corporate client pickers (a few rows, names only; no accounting.view needed). */
    public function lookup(Request $request): JsonResponse
    {
        $d = $request->validate(['type' => ['required', 'in:supplier,corporate'], 'q' => ['nullable', 'string', 'max:60']]);
        $user = $request->user();
        abort_unless($user->can($d['type'] === 'supplier' ? 'finance.supplier_pay' : 'finance.client_receive'), 403);

        $table = $d['type'] === 'supplier' ? 'suppliers' : 'corporate_clients';
        $q = DB::table($table)->where('company_id', $user->company_id)->whereNull('deleted_at')->orderBy('name')->limit(20);
        $term = trim((string) ($d['q'] ?? ''));
        if ($term !== '') {
            $q->where('name', 'ilike', '%'.addcslashes($term, '%_\\').'%');
        }

        return response()->json(['data' => $q->get(['id', 'name', 'code'])->map(fn ($r) => ['id' => $r->id, 'label' => $r->name, 'hint' => $r->code])->all()]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $all = $user->can('finance.view');

        $list = QueryBuilder::for(FinanceEntry::query()->with('creator:id,name')->when(! $all, fn ($q) => $q->where('created_by', $user->getKey())))
            ->allowedFilters(AllowedFilter::exact('kind'), AllowedFilter::exact('status'), AllowedFilter::exact('branch_id'), AllowedFilter::partial('entry_no'),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('entry_date', '>=', $v)), AllowedFilter::callback('to', fn ($q, $v) => $q->where('entry_date', '<=', $v)),
                AllowedFilter::callback('mine', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('created_by', $user->getKey()) : $q))
            ->allowedSorts('entry_date', 'amount', 'created_at')->defaultSort('-entry_date', '-created_at')
            ->paginate(max(1, min((int) $request->integer('per_page', 25), 100)))->withQueryString();

        $names = $this->names($list->getCollection());

        return response()->json($list->through(fn (FinanceEntry $e) => $this->present($e, $user, $names)));
    }

    /** What an entry would do, in plain lines. Writes nothing. */
    public function preview(FinanceEntryRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->finance->plan($request->entry(), $request->user())]);
    }

    public function store(FinanceEntryRequest $request): JsonResponse
    {
        $entry = $this->finance->create($request->entry(), $request->user());

        return response()->json([
            'message' => $entry->status === 'pending' ? 'Sent for approval.' : 'Recorded.',
            'data' => $this->present($entry, $request->user(), $this->names(collect([$entry]))),
        ], 201);
    }

    public function approve(Request $request, string $entry): JsonResponse
    {
        $e = $this->find($request, $entry);

        return response()->json(['message' => 'Approved and recorded.', 'data' => $this->present($this->finance->approve($e, $request->user()), $request->user(), $this->names(collect([$e])))]);
    }

    public function reject(Request $request, string $entry): JsonResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $e = $this->find($request, $entry);

        return response()->json(['message' => 'Declined.', 'data' => $this->present($this->finance->reject($e, $d['reason'], $request->user()), $request->user(), $this->names(collect([$e])))]);
    }

    public function reverse(Request $request, string $entry): JsonResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $e = $this->find($request, $entry);

        return response()->json(['message' => 'Undone.', 'data' => $this->present($this->finance->reverse($e, $d['reason'], $request->user()), $request->user(), $this->names(collect([$e])))]);
    }

    /** Set or clear the approval limit (needs finance.expense_approve). */
    public function settings(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('finance.expense_approve'), 403);
        $d = $request->validate(['threshold' => ['nullable', 'numeric', 'gte:0', 'max:9999999999999']]);

        return response()->json(['data' => ['threshold' => $this->finance->setThreshold(isset($d['threshold']) ? (string) $d['threshold'] : null)]]);
    }

    public function attach(Request $request, string $entry, AttachmentService $files): JsonResponse
    {
        $e = $this->find($request, $entry);
        abort_unless($e->created_by === $request->user()->getKey() || $request->user()->can('finance.view'), 403);
        $request->validate(['file' => ['required', 'file', 'max:10240']]);

        if (DB::table('attachments')->forCompany()->where('attachable_type', $e->getMorphClass())->where('attachable_id', $e->id)->whereNull('deleted_at')->exists()) {
            abort(422, 'This entry already has a file.');
        }

        $a = $files->store($e, $request->file('file'), 'finance_receipt', $request->user());

        return response()->json(['data' => ['id' => $a->id, 'name' => $a->original_name]], 201);
    }

    public function attachment(Request $request, string $entry, AttachmentService $files): \Symfony\Component\HttpFoundation\Response
    {
        $e = $this->find($request, $entry);
        $a = Attachment::query()->where('attachable_type', $e->getMorphClass())->where('attachable_id', $e->id)->where('status', 'ready')->firstOrFail();

        return $files->download($a);
    }

    // ------------------------------------------------------------------------------------------------------------

    /** The entry as THIS user may see it (own entries, or everything in their branches with finance.view); anything else is a 404. */
    private function find(Request $request, string $id): FinanceEntry
    {
        $user = $request->user();

        return FinanceEntry::query()->whereKey($id)->when(! $user->can('finance.view'), fn ($q) => $q->where('created_by', $user->getKey()))->firstOrFail();
    }

    /**
     * @param  Collection<int, FinanceEntry>  $rows
     * @return array{suppliers: array<string, string>, clients: array<string, string>, banks: array<string, string>, users: array<string, string>, files: array<string, string>}
     */
    private function names($rows): array
    {
        $ids = fn (string $col) => $rows->pluck($col)->filter()->unique()->values()->all();
        $name = fn (string $table, array $keys) => $keys === [] ? [] : DB::table($table)->forCompany()->whereIn('id', $keys)->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();

        return [
            'suppliers' => $name('suppliers', $ids('supplier_id')), 'clients' => $name('corporate_clients', $ids('corporate_client_id')), 'banks' => $name('accounting_bank_accounts', $ids('bank_account_id')),
            'users' => $name('users', array_values(array_unique(array_merge($ids('created_by'), $ids('approved_by'), $ids('reversed_by'))))),
            'files' => $rows->isEmpty() ? [] : DB::table('attachments')->forCompany()->where('attachable_type', $rows->first()->getMorphClass())->whereIn('attachable_id', $rows->pluck('id'))->whereNull('deleted_at')->where('status', 'ready')->pluck('original_name', 'attachable_id')->map(fn ($n) => (string) $n)->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function present(FinanceEntry $e, User $user, array $n): array
    {
        return [
            'id' => $e->id, 'entry_no' => $e->entry_no, 'branch_id' => $e->branch_id, 'kind' => $e->kind, 'category' => $e->category, 'amount' => $e->amount,
            'entry_date' => $e->entry_date->toDateString(), 'method' => $e->method, 'bank' => $n['banks'][$e->bank_account_id] ?? null, 'supplier' => $n['suppliers'][$e->supplier_id] ?? null,
            'client' => $n['clients'][$e->corporate_client_id] ?? null, 'reference' => $e->reference, 'note' => $e->note, 'status' => $e->status,
            'created_by' => $n['users'][$e->created_by] ?? null, 'created_at' => $e->created_at?->toIso8601String(), 'decision_note' => $e->decision_note,
            'approved_by' => $n['users'][$e->approved_by] ?? null, 'reversed_by' => $n['users'][$e->reversed_by] ?? null, 'reverse_reason' => $e->reverse_reason,
            'attachment' => $n['files'][$e->id] ?? null,
            'can_reverse' => $this->finance->canReverse($e, $user),
            'can_approve' => $e->status === 'pending' && $user->can('finance.expense_approve') && $e->created_by !== $user->getKey(),
        ];
    }
}
