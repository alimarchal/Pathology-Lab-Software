<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\VoucherType;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NumberSequenceService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The journal engine: draft -> post -> reverse. Everything multi-table runs in a transaction; posting takes the company's chain head lock
 * first, then the gapless voucher number (number_sequences row lock), then seals the entry in the hash chain. PostgreSQL re-checks all of it
 * with triggers (balance, period, immutability), so these checks only exist to give friendly messages.
 */
class JournalService
{
    /** @var array<string, string> voucher type code => id */
    private array $voucherTypes = [];

    public function __construct(
        private readonly PeriodService $periods,
        private readonly LedgerChainService $chain,
        private readonly NumberSequenceService $numbers,
        private readonly AuditLogger $audit,
        private readonly CurrentTenant $tenant,
    ) {}

    /**
     * Create a draft. Lines: account_id, debit|credit (decimal), and optional branch_id (default: the entry's), department_id, party_id, ref_type/ref_id, description.
     *
     * @param  array<string, mixed>  $header  branch_id, entry_date, voucher_type, description, reference?, entry_kind?, source_type?, source_id?, source_event?, reversal_of_id?
     * @param  list<array<string, mixed>>  $lines
     */
    public function draft(array $header, array $lines, ?User $by = null): JournalEntry
    {
        $companyId = $this->tenant->companyId() ?? throw new AccountingException('No company in context for this journal entry.', 'no_company', 403);

        return DB::transaction(function () use ($header, $lines, $by, $companyId) {
            $this->chain->queue($companyId);
            $date = Carbon::parse($header['entry_date'])->startOfDay();
            $period = $this->periods->ensure($companyId, $date);

            $entry = $this->tenant->runAs($companyId, $header['branch_id'], fn () => JournalEntry::query()->create([
                'branch_id' => $header['branch_id'], 'voucher_type_id' => $this->voucherTypeId($header['voucher_type'] ?? 'JV'), 'entry_date' => $date->toDateString(),
                'accounting_period_id' => $period->id, 'entry_kind' => $header['entry_kind'] ?? 'manual', 'reference' => $header['reference'] ?? null,
                'description' => mb_substr((string) $header['description'], 0, 500), 'source_type' => $header['source_type'] ?? null, 'source_id' => $header['source_id'] ?? null,
                'source_event' => $header['source_event'] ?? null, 'reversal_of_id' => $header['reversal_of_id'] ?? null, 'created_by' => $by?->getKey() ?? $this->tenant->user()?->getKey(),
            ]));

            $this->writeLines($entry, $lines);

            return $entry->refresh();
        });
    }

    /**
     * Change a draft: date (and with it the period), reference, description, voucher type and all lines.
     *
     * @param  array<string, mixed>  $header
     * @param  list<array<string, mixed>>  $lines
     */
    public function updateDraft(JournalEntry $entry, array $header, array $lines): JournalEntry
    {
        return DB::transaction(function () use ($entry, $header, $lines) {
            $this->chain->queue((string) $entry->company_id);
            $entry = JournalEntry::query()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
            $this->assertDraft($entry);

            $date = Carbon::parse($header['entry_date'])->startOfDay();
            $entry->forceFill([
                'entry_date' => $date->toDateString(), 'accounting_period_id' => $this->periods->ensure((string) $entry->company_id, $date)->id,
                'reference' => $header['reference'] ?? null, 'description' => mb_substr((string) $header['description'], 0, 500),
            ] + (isset($header['voucher_type']) ? ['voucher_type_id' => $this->voucherTypeId($header['voucher_type'])] : []));
            $this->tenant->runAs((string) $entry->company_id, $entry->branch_id, fn () => $entry->save());

            DB::table('accounting_journal_entry_lines')->where('company_id', $entry->company_id)->where('journal_entry_id', $entry->id)->delete();
            $this->writeLines($entry->refresh(), $lines);

            return $entry->refresh();
        });
    }

    public function deleteDraft(JournalEntry $entry): void
    {
        DB::transaction(function () use ($entry) {
            $entry = JournalEntry::query()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
            $this->assertDraft($entry);
            $entry->delete();
        });
    }

    /** Draft + post in one transaction. */
    public function record(array $header, array $lines, ?User $by = null): JournalEntry
    {
        return DB::transaction(fn () => $this->post($this->draft($header, $lines, $by), $by));
    }

    public function post(JournalEntry $entry, ?User $by = null): JournalEntry
    {
        return DB::transaction(function () use ($entry, $by) {
            $companyId = (string) $entry->company_id;
            $head = $this->chain->lockHead($companyId);

            $locked = JournalEntry::query()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
            $this->assertDraft($locked, 'Only a draft can be posted.');

            $lines = DB::table('accounting_journal_entry_lines')->where('company_id', $companyId)->where('journal_entry_id', $locked->id)->orderBy('line_no')->get();
            $this->assertPostable($locked, $lines);

            $row = (array) DB::table('accounting_journal_entries')->forCompany()->where('id', $locked->id)->first();
            $row['voucher_number'] = $this->numbers->next('voucher_'.strtolower($this->voucherCode($locked->voucher_type_id)), $locked->branch_id, Carbon::parse($locked->entry_date), $companyId);
            $seq = (int) $head->last_seq + 1;
            $hash = $this->chain->hash($row, $lines->all(), (string) $head->last_hash, $this->chain->sealedWithHmac($head, $seq));

            $locked->forceFill([
                'voucher_number' => $row['voucher_number'], 'status' => 'posted', 'posted_at' => now(), 'posted_by' => $by?->getKey() ?? $this->tenant->user()?->getKey(),
                'chain_seq' => $seq, 'previous_hash' => $head->last_hash, 'entry_hash' => $hash,
            ]);
            $this->tenant->runAs($companyId, $locked->branch_id, fn () => $locked->save());
            $this->chain->advance($companyId, $seq, $hash);

            $this->audit->custom($companyId, $locked->branch_id, 'custom', 'accounting_journal_entry', $locked->id, null, [
                'action' => 'posted', 'voucher' => $row['voucher_number'], 'lines' => $lines->count(), 'total' => Money::fmt($lines->sum(fn ($l) => Money::cents($l->debit))), 'chain_seq' => $seq,
            ]);

            return $locked->refresh();
        });
    }

    /** Reverse a posted manual entry with a new, mirrored entry. Entries created by auto-posting follow their source document instead. */
    public function reverse(JournalEntry $entry, string $reason, ?string $date = null, ?User $by = null): JournalEntry
    {
        return DB::transaction(function () use ($entry, $reason, $date, $by) {
            $this->chain->lockHead((string) $entry->company_id);
            $original = JournalEntry::query()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();

            if ($original->status !== 'posted') {
                throw new AccountingException('Only a posted entry can be reversed; delete a draft instead.', 'not_posted', 409);
            }
            if ($original->reversed_by_id !== null) {
                throw new AccountingException('This entry was already reversed.', 'already_reversed', 409);
            }
            if ($original->entry_kind === 'reversal') {
                throw new AccountingException('A reversal cannot be reversed: post a new entry instead.', 'reversal_of_reversal', 409);
            }
            if ($original->source_type !== null) {
                throw new AccountingException('This entry was posted automatically from a source document; change or void the document instead.', 'auto_entry', 409);
            }

            $lines = DB::table('accounting_journal_entry_lines')->where('company_id', $original->company_id)->where('journal_entry_id', $original->id)->orderBy('line_no')->get();
            $mirror = $lines->map(fn ($l) => [
                'account_id' => $l->account_id, 'debit' => $l->credit, 'credit' => $l->debit, 'branch_id' => $l->branch_id, 'department_id' => $l->department_id,
                'party_id' => $l->party_id, 'ref_type' => $l->ref_type, 'ref_id' => $l->ref_id, 'description' => $l->description,
            ])->all();

            $reversal = $this->record([
                'branch_id' => $original->branch_id, 'entry_date' => $date ?? $this->periods->today((string) $original->company_id), 'voucher_type' => $this->voucherCode($original->voucher_type_id), 'entry_kind' => 'reversal',
                'reference' => $original->voucher_number, 'description' => mb_substr("Reversal of {$original->voucher_number}: {$reason}", 0, 500), 'reversal_of_id' => $original->id,
            ], $mirror, $by);

            $this->tenant->runAs((string) $original->company_id, $original->branch_id, fn () => $original->forceFill(['reversed_by_id' => $reversal->id, 'reversed_at' => now()])->save());
            $this->audit->custom((string) $original->company_id, $original->branch_id, 'custom', 'accounting_journal_entry', $original->id, null, ['action' => 'reversed', 'reversal' => $reversal->voucher_number, 'reason' => $reason]);

            return $reversal;
        });
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function writeLines(JournalEntry $entry, array $lines): void
    {
        $rows = [];
        foreach (array_values($lines) as $i => $l) {
            $debit = Money::cents($l['debit'] ?? 0);
            $credit = Money::cents($l['credit'] ?? 0);
            if (($debit > 0) === ($credit > 0) || $debit < 0 || $credit < 0) {
                throw new AccountingException('Each journal line needs exactly one side: a debit or a credit greater than zero.', 'line_one_sided', 422, ['line' => $i + 1]);
            }

            $rows[] = [
                'id' => Str::uuid7()->toString(), 'company_id' => $entry->company_id, 'journal_entry_id' => $entry->id, 'line_no' => $i + 1, 'account_id' => $l['account_id'],
                'branch_id' => $l['branch_id'] ?? $entry->branch_id, 'department_id' => $l['department_id'] ?? null, 'party_id' => $l['party_id'] ?? null,
                'ref_type' => $l['ref_type'] ?? null, 'ref_id' => $l['ref_id'] ?? null, 'debit' => Money::fmt($debit), 'credit' => Money::fmt($credit),
                'description' => isset($l['description']) ? mb_substr((string) $l['description'], 0, 255) : null, 'entry_date' => $entry->entry_date instanceof Carbon ? $entry->entry_date->toDateString() : $entry->entry_date,
            ];
        }

        if ($rows !== []) {
            DB::table('accounting_journal_entry_lines')->insert($rows);
        }
    }

    private function assertDraft(JournalEntry $entry, string $message = 'Only a draft can be changed; reverse a posted entry instead.'): void
    {
        if ($entry->status !== 'draft') {
            throw new AccountingException($message, 'not_draft', 409);
        }
    }

    private function assertPostable(JournalEntry $entry, $lines): void
    {
        $period = DB::table('accounting_periods')->where('company_id', $entry->company_id)->where('id', $entry->accounting_period_id)->first();
        if ($period->status !== 'open') {
            throw new AccountingException("The accounting period {$period->name} is {$period->status}: nothing can be posted in it.", 'period_closed', 409, ['period' => $period->name]);
        }
        if ($lines->count() < 2) {
            throw new AccountingException('A journal entry needs at least two lines.', 'too_few_lines', 422);
        }

        $debit = $lines->sum(fn ($l) => Money::cents($l->debit));
        $credit = $lines->sum(fn ($l) => Money::cents($l->credit));
        if ($debit !== $credit) {
            throw new AccountingException('The entry is not balanced: debits '.Money::fmt($debit).' and credits '.Money::fmt($credit).' differ.', 'unbalanced', 422, ['debit' => Money::fmt($debit), 'credit' => Money::fmt($credit)]);
        }
    }

    private function voucherTypeId(string $code): string
    {
        return $this->voucherTypes[$code] ??= (string) (VoucherType::query()->where('code', $code)->value('id') ?? throw new AccountingException("Unknown voucher type [{$code}].", 'voucher_type', 422));
    }

    private function voucherCode(string $id): string
    {
        return (string) (array_search($id, $this->voucherTypes, true) ?: tap(VoucherType::query()->whereKey($id)->value('code'), fn ($c) => $this->voucherTypes[$c] = $id));
    }
}
