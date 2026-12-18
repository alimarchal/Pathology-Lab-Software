<?php

namespace App\Services\Insurance;

use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Read-only numbers of the insurance section: dashboard, aging, claims by status, rejection reasons, turnaround, outstanding per insurer. Honours the current branch. */
class InsuranceReports
{
    public const BUCKETS = ['0-30', '31-60', '61-90', '90+'];

    public function __construct(private readonly CurrentTenant $tenant, private readonly ClaimService $claims) {}

    private function claimsQuery(string $alias = 'c'): Builder
    {
        $q = DB::table("claims as {$alias}")->where("{$alias}.company_id", $this->tenant->companyId());
        $branch = $this->tenant->branchId();
        if ($branch !== null) {
            $q->where("{$alias}.branch_id", $branch);
        } elseif ($this->tenant->isBranchLocked()) {
            $q->whereRaw('1 = 0');
        }

        return $q;
    }

    /** @return array<string, array{count: int, billed: string, outstanding: string}> keyed by status */
    public function byStatus(?string $from = null, ?string $to = null, ?string $insurerId = null): array
    {
        $rows = $this->claimsQuery()->when($from, fn ($q) => $q->where('c.service_date', '>=', $from))->when($to, fn ($q) => $q->where('c.service_date', '<=', $to))
            ->when($insurerId, fn ($q) => $q->where('c.insurer_id', $insurerId))->groupBy('c.status')->selectRaw('c.status, COUNT(*) AS n, SUM(c.billed_amount) AS billed, SUM(c.outstanding) AS outstanding')->get();
        $out = [];
        foreach ($rows as $r) {
            $out[$r->status] = ['count' => (int) $r->n, 'billed' => Money::fmt(Money::cents($r->billed)), 'outstanding' => Money::fmt(Money::cents($r->outstanding))];
        }

        return $out;
    }

    /**
     * Outstanding per insurer in age buckets by service date (what ties to the insurer receivable in the ledger: draft and ready claims count too).
     *
     * @return list<array{insurer_id: string, insurer: string, buckets: array<string, string>, total: string, claims: int}>
     */
    public function aging(?string $asOf = null, ?string $insurerId = null): array
    {
        $asOf ??= $this->claims->today((string) $this->tenant->companyId());
        $rows = $this->claimsQuery()->join('insurers as i', fn ($j) => $j->on('i.id', '=', 'c.insurer_id')->on('i.company_id', '=', 'c.company_id'))
            ->whereNotIn('c.status', ['cancelled'])->where('c.outstanding', '>', 0)->when($insurerId, fn ($q) => $q->where('c.insurer_id', $insurerId))
            ->get(['c.insurer_id', 'i.name as insurer', 'c.service_date', 'c.outstanding']);

        $out = [];
        foreach ($rows as $r) {
            $age = (int) Carbon::parse($r->service_date)->diffInDays(Carbon::parse($asOf), false);
            $bucket = $age <= 30 ? '0-30' : ($age <= 60 ? '31-60' : ($age <= 90 ? '61-90' : '90+'));
            $out[$r->insurer_id] ??= ['insurer_id' => $r->insurer_id, 'insurer' => $r->insurer, 'cents' => array_fill_keys(self::BUCKETS, 0), 'claims' => 0];
            $out[$r->insurer_id]['cents'][$bucket] += Money::cents($r->outstanding);
            $out[$r->insurer_id]['claims']++;
        }
        usort($out, fn ($a, $b) => strcmp($a['insurer'], $b['insurer']));

        return array_map(fn ($o) => ['insurer_id' => $o['insurer_id'], 'insurer' => $o['insurer'], 'buckets' => array_map(fn ($c) => Money::fmt($c), $o['cents']), 'total' => Money::fmt(array_sum($o['cents'])), 'claims' => $o['claims']], array_values($out));
    }

    /** @return list<array{insurer: string, claims: int, billed: string, paid: string, written_off: string, outstanding: string}> */
    public function outstandingByInsurer(): array
    {
        return $this->claimsQuery()->join('insurers as i', fn ($j) => $j->on('i.id', '=', 'c.insurer_id')->on('i.company_id', '=', 'c.company_id'))->where('c.status', '<>', 'cancelled')
            ->groupBy('i.id', 'i.name')->orderBy('i.name')->selectRaw('i.name AS insurer, COUNT(*) AS n, SUM(c.billed_amount) AS billed, SUM(c.paid_amount) AS paid, SUM(c.written_off_amount) AS wo, SUM(c.outstanding) AS outstanding')->get()
            ->map(fn ($r) => ['insurer' => $r->insurer, 'claims' => (int) $r->n, 'billed' => Money::fmt(Money::cents($r->billed)), 'paid' => Money::fmt(Money::cents($r->paid)), 'written_off' => Money::fmt(Money::cents($r->wo)), 'outstanding' => Money::fmt(Money::cents($r->outstanding))])->all();
    }

    /** @return list<array{code: string, reason: string, category: string, lines: int, amount: string}> */
    public function rejectionReasons(?string $from = null, ?string $to = null, ?string $insurerId = null): array
    {
        return $this->claimsQuery()->join('claim_lines as cl', fn ($j) => $j->on('cl.claim_id', '=', 'c.id')->on('cl.company_id', '=', 'c.company_id'))
            ->join('denial_reasons as d', fn ($j) => $j->on('d.id', '=', 'cl.denial_reason_id')->on('d.company_id', '=', 'cl.company_id'))
            ->where('cl.rejected_amount', '>', 0)->where('c.status', '<>', 'cancelled')
            ->when($from, fn ($q) => $q->where('c.service_date', '>=', $from))->when($to, fn ($q) => $q->where('c.service_date', '<=', $to))->when($insurerId, fn ($q) => $q->where('c.insurer_id', $insurerId))
            ->groupBy('d.id', 'd.code', 'd.name', 'd.category')->orderByRaw('SUM(cl.rejected_amount) DESC')->selectRaw('d.code, d.name, d.category, COUNT(*) AS n, SUM(cl.rejected_amount) AS amount')->get()
            ->map(fn ($r) => ['code' => $r->code, 'reason' => $r->name, 'category' => $r->category, 'lines' => (int) $r->n, 'amount' => Money::fmt(Money::cents($r->amount))])->all();
    }

    /** Average days from sending to the insurer's first decision / first payment. @return list<array{insurer: string, decided: int, avg_days_to_decision: ?float, paid: int, avg_days_to_payment: ?float}> */
    public function turnaround(): array
    {
        $rows = $this->claimsQuery()->join('insurers as i', fn ($j) => $j->on('i.id', '=', 'c.insurer_id')->on('i.company_id', '=', 'c.company_id'))->whereNotNull('c.submitted_at')
            ->leftJoinSub(DB::table('claim_events')->forCompany()->where('event', 'decision')->groupBy('claim_id')->selectRaw('claim_id, MIN(created_at) AS at'), 'd', 'd.claim_id', '=', 'c.id')
            ->leftJoinSub(DB::table('claim_events')->forCompany()->where('event', 'payment_received')->groupBy('claim_id')->selectRaw('claim_id, MIN(created_at) AS at'), 'p', 'p.claim_id', '=', 'c.id')
            ->groupBy('i.id', 'i.name')->orderBy('i.name')
            ->selectRaw('i.name AS insurer, COUNT(d.at) AS decided, AVG(EXTRACT(EPOCH FROM (d.at - c.submitted_at)) / 86400) AS d_days, COUNT(p.at) AS paid, AVG(EXTRACT(EPOCH FROM (p.at - c.submitted_at)) / 86400) AS p_days')->get();

        return $rows->map(fn ($r) => ['insurer' => $r->insurer, 'decided' => (int) $r->decided, 'avg_days_to_decision' => $r->d_days === null ? null : round((float) $r->d_days, 1), 'paid' => (int) $r->paid, 'avg_days_to_payment' => $r->p_days === null ? null : round((float) $r->p_days, 1)])->all();
    }

    /** The funnel and totals of the dashboard. @return array<string, mixed> */
    public function dashboard(): array
    {
        $status = $this->byStatus();
        $n = fn (array $keys) => array_sum(array_map(fn ($k) => $status[$k]['count'] ?? 0, $keys));
        $out = fn (array $keys) => Money::fmt(array_sum(array_map(fn ($k) => Money::cents($status[$k]['outstanding'] ?? 0), $keys)));

        return [
            'funnel' => [
                ['key' => 'draft', 'count' => $n(['draft']), 'amount' => $out(['draft'])],
                ['key' => 'ready', 'count' => $n(['ready']), 'amount' => $out(['ready'])],
                ['key' => 'sent', 'count' => $n(['submitted', 'acknowledged', 'under_review', 'resubmitted', 'appealed']), 'amount' => $out(['submitted', 'acknowledged', 'under_review', 'resubmitted', 'appealed'])],
                ['key' => 'decided', 'count' => $n(['approved', 'partially_approved', 'rejected']), 'amount' => $out(['approved', 'partially_approved', 'rejected'])],
                ['key' => 'paid', 'count' => $n(['partially_paid', 'paid', 'closed']), 'amount' => $out(['partially_paid', 'paid', 'closed'])],
            ],
            'by_status' => $status,
            'aging' => $this->aging(),
            'outstanding_total' => Money::fmt(array_sum(array_map(fn ($r) => Money::cents($r['outstanding']), $this->outstandingByInsurer()))),
            'alerts' => $this->alerts(),
        ];
    }

    /**
     * Things that need a person soon: claims whose filing window is closing or closed, pre-authorisations about to expire, claims waiting past the credit period.
     *
     * @return array{claims_to_file: list<array<string, mixed>>, preauth_expiring: list<array<string, mixed>>, overdue_payment: list<array<string, mixed>>, days: int}
     */
    public function alerts(): array
    {
        $company = (string) $this->tenant->companyId();
        $days = (int) (app(InsuranceSettings::class)->show()['alert_days'] ?? 7);
        $today = $this->claims->today($company);
        $limit = Carbon::parse($today)->addDays($days)->toDateString();

        $toFile = $this->claimsQuery()->join('insurers as i', fn ($j) => $j->on('i.id', '=', 'c.insurer_id')->on('i.company_id', '=', 'c.company_id'))->whereIn('c.status', ['draft', 'ready'])->where('c.submit_by', '<=', $limit)
            ->orderBy('c.submit_by')->limit(50)->get(['c.id', 'c.claim_no', 'c.submit_by', 'c.billed_amount', 'i.name as insurer'])
            ->map(fn ($r) => ['id' => $r->id, 'claim_no' => $r->claim_no, 'insurer' => $r->insurer, 'submit_by' => (string) $r->submit_by, 'amount' => $r->billed_amount, 'overdue' => (string) $r->submit_by < $today])->all();

        $pre = DB::table('preauthorizations as p')->join('patient_coverages as pc', fn ($j) => $j->on('pc.id', '=', 'p.patient_coverage_id')->on('pc.company_id', '=', 'p.company_id'))
            ->join('patients as pt', fn ($j) => $j->on('pt.id', '=', 'pc.patient_id')->on('pt.company_id', '=', 'pc.company_id'))
            ->where('p.company_id', $company)->whereIn('p.status', ['approved', 'partially_approved'])->whereBetween('p.valid_until', [$today, $limit])
            ->when($this->tenant->branchId(), fn ($q, $b) => $q->where('p.branch_id', $b))->orderBy('p.valid_until')->limit(50)->get(['p.id', 'p.preauth_no', 'p.valid_until', 'p.approved_amount', 'pt.name as patient'])
            ->map(fn ($r) => ['id' => $r->id, 'preauth_no' => $r->preauth_no, 'patient' => $r->patient, 'valid_until' => (string) $r->valid_until, 'amount' => $r->approved_amount])->all();

        $late = $this->claimsQuery()->join('insurers as i', fn ($j) => $j->on('i.id', '=', 'c.insurer_id')->on('i.company_id', '=', 'c.company_id'))
            ->join('invoices as inv', fn ($j) => $j->on('inv.id', '=', 'c.invoice_id')->on('inv.company_id', '=', 'c.company_id'))
            ->whereIn('c.status', ['submitted', 'acknowledged', 'under_review', 'approved', 'partially_approved', 'partially_paid', 'resubmitted', 'appealed'])->where('c.outstanding', '>', 0)->whereNotNull('inv.due_date')->where('inv.due_date', '<', $today)
            ->orderBy('inv.due_date')->limit(50)->get(['c.id', 'c.claim_no', 'inv.due_date', 'c.outstanding', 'i.name as insurer'])
            ->map(fn ($r) => ['id' => $r->id, 'claim_no' => $r->claim_no, 'insurer' => $r->insurer, 'due_date' => (string) $r->due_date, 'amount' => $r->outstanding])->all();

        return ['claims_to_file' => $toFile, 'preauth_expiring' => $pre, 'overdue_payment' => $late, 'days' => $days];
    }

    /** CSV of a report (UTF-8 BOM, CRLF). @param  list<string>  $headers @param  list<array<int, mixed>>  $rows */
    public function csv(array $headers, array $rows): string
    {
        $q = function ($v) {
            $v = (string) $v;
            if ($v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && ! is_numeric($v)) {
                $v = "'".$v;
            }

            return '"'.str_replace('"', '""', $v).'"';
        };
        $lines = [implode(',', array_map($q, $headers))];
        foreach ($rows as $r) {
            $lines[] = implode(',', array_map($q, $r));
        }

        return "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n";
    }
}
