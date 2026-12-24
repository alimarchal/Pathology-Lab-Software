<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use App\Models\Accounting\JournalEntry;
use App\Services\Accounting\Posting\ClaimWriteOffPoster;
use App\Services\Accounting\Posting\CommissionPayoutPoster;
use App\Services\Accounting\Posting\GoodsReceiptPoster;
use App\Services\Accounting\Posting\InsurerRemittancePoster;
use App\Services\Accounting\Posting\InvoicePoster;
use App\Services\Accounting\Posting\PartyPaymentPoster;
use App\Services\Accounting\Posting\PaymentPoster;
use App\Services\Accounting\Posting\RefundPoster;
use App\Services\Accounting\Posting\ShiftPoster;
use App\Services\Accounting\Posting\SourcePoster;
use App\Services\Accounting\Posting\StockMovementPoster;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/**
 * Turns lab events into journal entries without the billing code knowing about accounting. Idempotent and state based: the poster says what the
 * ledger should hold for a source document, this class compares it with what the ledger holds and posts only the difference, in the CALLER's
 * transaction (a failure rolls the source event back: it fails loud). The first entry of a source has the poster's event name (unique per source
 * through the unique index accounting_je_source_uq); later corrections are `adjusted:N` entries dated today.
 */
class AutoPoster
{
    /** @var array<string, SourcePoster> */
    private array $posters = [];

    public function __construct(
        private readonly AccountRoles $roles,
        private readonly JournalService $journal,
        private readonly CurrentTenant $tenant,
        InvoicePoster $invoice, PaymentPoster $payment, RefundPoster $refund, CommissionPayoutPoster $payout, ShiftPoster $shift,
        GoodsReceiptPoster $grn, StockMovementPoster $movement, PartyPaymentPoster $partyPayment,
        InsurerRemittancePoster $remittance, ClaimWriteOffPoster $writeOff,
    ) {
        foreach ([$invoice, $payment, $refund, $payout, $shift, $grn, $movement, $partyPayment, $remittance, $writeOff] as $poster) {
            $this->posters[$poster->type()] = $poster;
        }
    }

    /** @return list<string> */
    public function types(): array
    {
        return array_keys($this->posters);
    }

    /** True when the company has switched accounting on (its chart is seeded). Companies without a chart are skipped, never half-posted. */
    public function active(string $companyId): bool
    {
        return $this->roles->active($companyId);
    }

    public function sync(string $companyId, string $type, string $id): ?JournalEntry
    {
        $poster = $this->posters[$type] ?? throw new AccountingException("No accounting poster for source type [{$type}].", 'poster_missing', 500);

        if (! $this->active($companyId)) {
            return null;
        }

        return $this->tenant->runAs($companyId, null, fn () => DB::transaction(function () use ($companyId, $type, $id, $poster) {
            app(LedgerChainService::class)->queue($companyId);
            // two syncs of one source (two requests) queue here; the unique source index is the second line of defence
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["acct:{$companyId}:{$type}:{$id}"]);

            $existing = DB::table('accounting_journal_entries')->where('company_id', $companyId)->where('source_type', $type)->where('source_id', $id)->count();
            $state = $poster->state($companyId, $id, $existing > 0);

            if ($state === null || $state->keepAsIs) {
                return null;
            }

            $delta = $this->delta($companyId, $type, $id, $state);
            if ($delta === []) {
                return null;
            }

            $initial = $existing === 0;

            return $this->journal->record([
                'branch_id' => $state->branchId, 'entry_date' => $initial ? $state->date : $poster->today($companyId), 'voucher_type' => $state->voucherType,
                'entry_kind' => $initial ? 'auto' : 'adjustment', 'reference' => $state->reference,
                'description' => $initial ? $state->description : 'Adjustment: '.$state->description, 'source_type' => $type, 'source_id' => $id,
                'source_event' => $initial ? $state->initialEvent : 'adjusted:'.($existing + 1),
            ], $delta);
        }));
    }

    /**
     * Journal lines that bring the ledger of one source to its desired state.
     *
     * @return list<array<string, mixed>>
     */
    private function delta(string $companyId, string $type, string $id, $state): array
    {
        $net = [];
        foreach ($state->lines() as $key => $line) {
            $net[$key] = $line;
        }

        $posted = DB::table('accounting_journal_entry_lines as l')->join('accounting_journal_entries as e', fn ($j) => $j->on('e.id', '=', 'l.journal_entry_id')->on('e.company_id', '=', 'l.company_id'))
            ->where('e.company_id', $companyId)->where('e.source_type', $type)->where('e.source_id', $id)->where('e.status', 'posted')
            ->groupBy('l.account_id', 'l.branch_id', 'l.department_id', 'l.party_id', 'l.ref_type', 'l.ref_id')
            ->selectRaw('l.account_id, l.branch_id, l.department_id, l.party_id, l.ref_type, l.ref_id, SUM(l.debit - l.credit) AS net')->get();

        foreach ($posted as $row) {
            $key = implode('|', [$row->account_id, $row->branch_id, $row->department_id, $row->party_id, $row->ref_type, $row->ref_id]);
            $net[$key] ??= ['account_id' => $row->account_id, 'branch_id' => $row->branch_id, 'department_id' => $row->department_id, 'party_id' => $row->party_id,
                'ref_type' => $row->ref_type, 'ref_id' => $row->ref_id, 'cents' => 0];
            $net[$key]['cents'] -= Money::cents($row->net);
        }

        $lines = [];
        foreach ($net as $l) {
            if ($l['cents'] === 0) {
                continue;
            }
            $lines[] = ['account_id' => $l['account_id'], 'branch_id' => $l['branch_id'], 'department_id' => $l['department_id'], 'party_id' => $l['party_id'],
                'ref_type' => $l['ref_type'], 'ref_id' => $l['ref_id'], 'debit' => $l['cents'] > 0 ? Money::fmt($l['cents']) : 0, 'credit' => $l['cents'] < 0 ? Money::fmt(-$l['cents']) : 0];
        }

        usort($lines, fn ($a, $b) => ($b['debit'] > 0) <=> ($a['debit'] > 0));

        return $lines;
    }
}
