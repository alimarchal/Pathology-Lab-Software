<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Http\Requests\Accounting\JournalEntryRequest;
use App\Models\Accounting\JournalEntry;
use App\Services\Accounting\JournalService;
use App\Services\Accounting\ReportScope;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class JournalEntryController extends Controller
{
    public function __construct(private readonly JournalService $journal, private readonly CurrentTenant $tenant) {}

    /** Entries of the company, limited to the branches the user may see (BranchScope + explicit branch list). */
    private function visible()
    {
        $scope = ReportScope::resolve($this->tenant, 'all');

        return JournalEntry::query()->when($scope->branchIds !== null, fn ($q) => $q->whereIn('branch_id', $scope->branchIds));
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', JournalEntry::class);

        $list = QueryBuilder::for($this->visible()->with('voucherType:id,code'))
            ->allowedFilters(
                AllowedFilter::exact('status'), AllowedFilter::exact('entry_kind'), AllowedFilter::exact('branch_id'), AllowedFilter::exact('source_type'), AllowedFilter::exact('source_id'),
                AllowedFilter::partial('voucher_number'), AllowedFilter::partial('reference'), AllowedFilter::partial('description'),
                AllowedFilter::callback('voucher_type', fn ($q, $v) => $q->whereHas('voucherType', fn ($t) => $t->whereIn('code', (array) $v))),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('entry_date', '>=', $v)),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('entry_date', '<=', $v)),
                AllowedFilter::callback('account_id', fn ($q, $v) => $q->whereExists(fn ($e) => $e->selectRaw('1')->from('accounting_journal_entry_lines as l')->whereColumn('l.journal_entry_id', 'accounting_journal_entries.id')->where('l.account_id', $v))),
            )
            ->allowedSorts('entry_date', 'voucher_number', 'created_at', 'chain_seq')->defaultSort('-entry_date', '-created_at')
            ->allowedIncludes('lines', 'lines.account')
            ->paginate(max(1, min((int) $request->integer('per_page', 25), 100)))->withQueryString();

        return response()->json($list->through(fn (JournalEntry $e) => $this->present($e)));
    }

    public function show(string $entry): JsonResponse
    {
        $e = $this->visible()->with(['lines.account:id,code,name', 'voucherType:id,code'])->findOrFail($entry);
        Gate::authorize('view', $e);

        return response()->json(['data' => $this->present($e, true)]);
    }

    public function store(JournalEntryRequest $request): JsonResponse
    {
        Gate::authorize('create', JournalEntry::class);
        $d = $request->validated();
        ReportScope::resolve($this->tenant, $d['branch_id']); // 403 for a branch the user cannot work in
        $this->assertLineBranches($d['lines']);

        $entry = DB::transaction(function () use ($d, $request) {
            $entry = $this->journal->draft($d, $d['lines'], $request->user());

            return ($d['post'] ?? false) ? $this->journal->post($entry, $request->user()) : $entry;
        });

        return response()->json(['message' => $entry->status === 'posted' ? 'Entry posted.' : 'Draft saved.', 'data' => $this->present($entry->load(['lines.account:id,code,name', 'voucherType:id,code']), true)], 201);
    }

    /** @param  list<array<string, mixed>>  $lines  every line's own branch must be one the user may work in (403 otherwise) */
    private function assertLineBranches(array $lines): void
    {
        foreach (array_unique(array_filter(array_column($lines, 'branch_id'))) as $branchId) {
            ReportScope::resolve($this->tenant, (string) $branchId);
        }
    }

    public function update(JournalEntryRequest $request, string $entry): JsonResponse
    {
        $e = $this->visible()->findOrFail($entry);
        Gate::authorize('update', $e);
        $d = $request->validated();
        $this->assertLineBranches($d['lines']);

        $e = DB::transaction(function () use ($e, $d, $request) {
            $e = $this->journal->updateDraft($e, $d, $d['lines']);

            return ($d['post'] ?? false) ? $this->journal->post($e, $request->user()) : $e;
        });

        return response()->json(['message' => 'Entry saved.', 'data' => $this->present($e->load(['lines.account:id,code,name', 'voucherType:id,code']), true)]);
    }

    public function destroy(string $entry): JsonResponse
    {
        $e = $this->visible()->findOrFail($entry);
        Gate::authorize('delete', $e);
        $this->journal->deleteDraft($e);

        return response()->json(['message' => 'Draft deleted.']);
    }

    public function post(Request $request, string $entry): JsonResponse
    {
        $e = $this->visible()->findOrFail($entry);
        Gate::authorize('post', $e);

        return response()->json(['message' => 'Entry posted.', 'data' => $this->present($this->journal->post($e, $request->user())->load(['lines.account:id,code,name', 'voucherType:id,code']), true)]);
    }

    public function reverse(Request $request, string $entry): JsonResponse
    {
        $e = $this->visible()->findOrFail($entry);
        Gate::authorize('reverse', $e);
        $d = $request->validate(['reason' => ['required', 'string', 'max:300'], 'date' => ['nullable', 'date_format:Y-m-d']]);

        $reversal = $this->journal->reverse($e, $d['reason'], $d['date'] ?? null, $request->user());

        return response()->json(['message' => 'Entry reversed.', 'data' => $this->present($reversal->load(['lines.account:id,code,name', 'voucherType:id,code']), true)], 201);
    }

    /** @return array<string, mixed> */
    private function present(JournalEntry $e, bool $withLines = false): array
    {
        $out = [
            'id' => $e->id, 'branch_id' => $e->branch_id, 'voucher_type' => $e->relationLoaded('voucherType') ? $e->voucherType->code : null, 'voucher_number' => $e->voucher_number,
            'entry_date' => $e->entry_date->toDateString(), 'status' => $e->status, 'entry_kind' => $e->entry_kind, 'reference' => $e->reference, 'description' => $e->description,
            'source_type' => $e->source_type, 'source_id' => $e->source_id, 'source_event' => $e->source_event, 'reversal_of_id' => $e->reversal_of_id, 'reversed_by_id' => $e->reversed_by_id,
            'chain_seq' => $e->chain_seq, 'entry_hash' => $e->entry_hash, 'posted_at' => $e->posted_at?->toIso8601String(),
        ];

        if ($withLines || $e->relationLoaded('lines')) {
            $out['lines'] = $e->lines->map(fn ($l) => [
                'id' => $l->id, 'line_no' => $l->line_no, 'account_id' => $l->account_id, 'account' => $l->relationLoaded('account') ? $l->account->only(['id', 'code', 'name']) : null,
                'branch_id' => $l->branch_id, 'department_id' => $l->department_id, 'party_id' => $l->party_id, 'ref_type' => $l->ref_type, 'ref_id' => $l->ref_id,
                'debit' => $l->debit, 'credit' => $l->credit, 'description' => $l->description,
            ])->all();
        }

        return $out;
    }
}
