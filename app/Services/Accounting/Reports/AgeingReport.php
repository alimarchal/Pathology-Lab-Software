<?php

namespace App\Services\Accounting\Reports;

use App\Exceptions\AccountingException;
use App\Services\Accounting\AccountRoles;
use App\Services\Accounting\ReportScope;
use Carbon\CarbonImmutable;

/**
 * Receivables (patients + corporate) and payables (suppliers) ageing from the party sub-ledger: the open amount of every invoice / goods receipt
 * (lines that carry the document reference), aged by days past its due date, plus the unapplied amounts (advances, on-account payments) per party.
 * Ties to the control accounts: `control_difference` is zero when every line of those accounts carries a party.
 */
class AgeingReport extends LedgerReport
{
    public function __construct(private readonly AccountRoles $roles) {}

    /** @return array<string, mixed> */
    public function receivables(ReportScope $s, string $asOf, bool $detail = false): array
    {
        return $this->run($s, 'receivables', ['ar', 'ar_corporate'], 'invoice', $asOf, $detail);
    }

    /** @return array<string, mixed> */
    public function payables(ReportScope $s, string $asOf, bool $detail = false): array
    {
        return $this->run($s, 'payables', ['ap'], 'goods_receipt', $asOf, $detail);
    }

    /** @param  list<string>  $roleNames */
    private function run(ReportScope $s, string $kind, array $roleNames, string $docType, string $asOf, bool $detail): array
    {
        $asOf = $this->date($asOf);
        $accountIds = array_values(array_filter(array_map(fn ($r) => $this->roles->find($s->companyId, $r), $roleNames)));
        if ($accountIds === []) {
            throw new AccountingException('The chart of accounts has no control account for this report. Run: php artisan lab:seed-chart', 'account_role_missing', 409);
        }
        $sign = $kind === 'receivables' ? 'l.debit - l.credit' : 'l.credit - l.debit';
        $buckets = (array) config('accounting.ageing_buckets', [30, 60, 90]);

        $docs = $this->lines($s)->whereIn('l.account_id', $accountIds)->where('l.entry_date', '<=', $asOf)
            ->join('accounting_parties as p', fn ($j) => $j->on('p.id', '=', 'l.party_id')->on('p.company_id', '=', 'l.company_id'))
            ->leftJoin('invoices as i', fn ($j) => $j->on('i.id', '=', 'l.ref_id')->on('i.company_id', '=', 'l.company_id')->where('l.ref_type', '=', 'invoice'))
            ->leftJoin('goods_receipts as g', fn ($j) => $j->on('g.id', '=', 'l.ref_id')->on('g.company_id', '=', 'l.company_id')->where('l.ref_type', '=', 'goods_receipt'))
            ->leftJoin('suppliers as sp', fn ($j) => $j->on('sp.id', '=', 'g.supplier_id')->on('sp.company_id', '=', 'g.company_id'))
            ->leftJoin('patients as pt', fn ($j) => $j->on('pt.id', '=', 'p.patient_id')->on('pt.company_id', '=', 'p.company_id'))
            ->leftJoin('corporate_clients as cc', fn ($j) => $j->on('cc.id', '=', 'p.corporate_client_id')->on('cc.company_id', '=', 'p.company_id'))
            ->leftJoin('suppliers as sup', fn ($j) => $j->on('sup.id', '=', 'p.supplier_id')->on('sup.company_id', '=', 'p.company_id'))
            ->groupBy('l.party_id', 'p.party_type', 'l.ref_type', 'l.ref_id', 'i.invoice_no', 'i.due_date', 'i.issued_at', 'g.grn_no', 'g.received_at', 'sp.payment_terms_days', 'pt.mrn', 'pt.name', 'cc.name', 'sup.name')
            ->havingRaw("SUM({$sign}) <> 0")
            ->selectRaw("l.party_id, p.party_type, l.ref_type, l.ref_id, i.invoice_no, i.due_date, i.issued_at, g.grn_no, g.received_at, sp.payment_terms_days,
                COALESCE(pt.name, cc.name, sup.name) AS party_name, pt.mrn, SUM({$sign}) AS open_amount, MIN(l.entry_date) AS first_date")->get();

        $labels = ['not_due'];
        $prev = 0;
        foreach ($buckets as $b) {
            $labels[] = ($prev + 1).'-'.$b;
            $prev = $b;
        }
        $labels[] = 'over_'.$prev;

        $parties = [];
        $totals = array_fill_keys($labels, 0) + ['unapplied' => 0, 'total' => 0];
        foreach ($docs as $d) {
            $amount = $this->cents($d->open_amount);
            $due = match (true) {
                $d->ref_type === 'invoice' => CarbonImmutable::parse($d->due_date ?? $d->issued_at ?? $d->first_date)->toDateString(),
                $d->ref_type === 'goods_receipt' => CarbonImmutable::parse($d->received_at)->addDays((int) $d->payment_terms_days)->toDateString(),
                default => null,
            };

            $bucket = 'unapplied';
            if ($due !== null) {
                $late = CarbonImmutable::parse($due)->diffInDays(CarbonImmutable::parse($asOf), false);
                $bucket = $late <= 0 ? 'not_due' : $this->bucketFor((int) $late, $buckets, $labels);
            }

            $p = &$parties[$d->party_id];
            $p ??= ['party_id' => $d->party_id, 'party_type' => $d->party_type, 'name' => $d->party_name, 'mrn' => $d->mrn, 'total' => 0, 'documents' => []] + array_fill_keys($labels, 0) + ['unapplied' => 0];
            $p[$bucket] += $amount;
            $p['total'] += $amount;
            if ($detail) {
                $p['documents'][] = ['type' => $d->ref_type, 'id' => $d->ref_id, 'number' => $d->invoice_no ?? $d->grn_no, 'due_date' => $due, 'open' => $this->fmt($amount), 'bucket' => $bucket];
            }
            $totals[$bucket] += $amount;
            $totals['total'] += $amount;
            unset($p);
        }

        $control = $this->lines($s)->whereIn('l.account_id', $accountIds)->where('l.entry_date', '<=', $asOf)->selectRaw("COALESCE(SUM({$sign}), 0) AS balance")->value('balance');

        uasort($parties, fn ($a, $b) => $b['total'] <=> $a['total']);

        return $this->withScope([
            'report' => $kind === 'receivables' ? 'ageing_receivables' : 'ageing_payables', 'as_of' => $asOf, 'buckets' => $labels,
            'parties' => array_values(array_map(fn ($p) => $this->formatParty($p, $detail), $parties)),
            'totals' => array_map(fn ($v) => $this->fmt($v), $totals),
            'control_balance' => $this->fmt($this->cents($control)), 'control_difference' => $this->fmt($this->cents($control) - $totals['total']),
        ], $s);
    }

    /** @param  list<int>  $buckets */
    private function bucketFor(int $late, array $buckets, array $labels): string
    {
        foreach ($buckets as $i => $limit) {
            if ($late <= $limit) {
                return $labels[$i + 1];
            }
        }

        return end($labels);
    }

    private function formatParty(array $p, bool $detail): array
    {
        foreach ($p as $k => $v) {
            if (is_int($v) && ! in_array($k, [], true)) {
                $p[$k] = $this->fmt($v);
            }
        }
        if (! $detail) {
            unset($p['documents']);
        }

        return $p;
    }
}
