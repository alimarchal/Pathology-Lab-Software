<?php

namespace App\Services\Insurance;

use App\Exceptions\LabRuleViolation;
use App\Models\Insurance\ClaimSubmission;
use App\Models\User;
use App\Services\NumberSequenceService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A submission = the batch of ready claims sent to one insurer together (a monthly / weekly invoice). Prints a cover letter + detail, exports CSV. */
class SubmissionService
{
    public function __construct(private readonly NumberSequenceService $numbers, private readonly ClaimService $claims, private readonly CurrentTenant $tenant) {}

    /**
     * @param  array{insurer_id: string, claim_ids?: list<string>|null, period_from?: ?string, period_to?: ?string, cover_note?: ?string}  $d  without claim_ids, every ready claim of the insurer in the period
     */
    public function create(array $d, User $by): ClaimSubmission
    {
        $branch = $this->tenant->branchId() ?? throw new LabRuleViolation('Pick a branch first.', 'branch_required', 409);
        $company = (string) $this->tenant->companyId();

        return DB::transaction(function () use ($d, $by, $branch, $company) {
            DB::table('insurers')->where('company_id', $company)->where('id', $d['insurer_id'])->lockForUpdate()->first() ?? throw new LabRuleViolation('Unknown insurer.', 'insurer_not_found', 404);

            $q = DB::table('claims')->where('company_id', $company)->where('insurer_id', $d['insurer_id'])->where('status', 'ready')
                ->whereNotIn('id', DB::table('claim_submission_items as i')->join('claim_submissions as s', fn ($j) => $j->on('s.id', '=', 'i.submission_id')->on('s.company_id', '=', 'i.company_id'))
                    ->where('i.company_id', $company)->where('s.status', 'draft')->select('i.claim_id'))
                ->when(! empty($d['period_from']), fn ($q) => $q->where('service_date', '>=', $d['period_from']))->when(! empty($d['period_to']), fn ($q) => $q->where('service_date', '<=', $d['period_to']))
                ->when(! empty($d['claim_ids']), fn ($q) => $q->whereIn('id', $d['claim_ids']));
            $rows = $q->orderBy('service_date')->orderBy('claim_no')->lockForUpdate()->get(['id', 'billed_amount']);

            if (! empty($d['claim_ids']) && $rows->count() !== count(array_unique($d['claim_ids']))) {
                throw new LabRuleViolation('Some of the chosen claims are not ready, belong to another insurer, or are already in a batch.', 'claims_not_ready', 422);
            }
            if ($rows->isEmpty()) {
                throw new LabRuleViolation('There are no ready claims for this insurer in that period. Mark claims ready first.', 'no_ready_claims', 422);
            }

            $s = new ClaimSubmission([
                'submission_no' => $this->numbers->next('claim_submission', null, null, $company), 'insurer_id' => $d['insurer_id'], 'period_from' => $d['period_from'] ?? null, 'period_to' => $d['period_to'] ?? null,
                'cover_note' => $d['cover_note'] ?? null, 'created_by' => $by->getKey(),
            ]);
            $s->forceFill(['status' => 'draft', 'branch_id' => $branch, 'claim_count' => $rows->count(), 'total_amount' => Money::fmt(Money::cents($rows->sum('billed_amount')))])->save();
            DB::table('claim_submission_items')->insert($rows->map(fn ($r) => ['id' => Str::uuid7()->toString(), 'company_id' => $company, 'submission_id' => $s->id, 'claim_id' => $r->id, 'amount' => $r->billed_amount])->all());

            return $s;
        });
    }

    /** The bundle was handed over (emailed, uploaded to the portal, couriered): the claims become `submitted`. */
    public function markSent(string $id, string $method, ?string $reference, User $by): ClaimSubmission
    {
        return DB::transaction(function () use ($id, $method, $reference, $by) {
            $s = ClaimSubmission::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $s->status === 'draft' || throw new LabRuleViolation("This batch is already {$s->status}.", 'submission_state', 409);
            $ids = DB::table('claim_submission_items')->where('company_id', $s->company_id)->where('submission_id', $s->id)->pluck('claim_id');
            foreach ($ids as $cid) {
                $this->claims->markSubmitted($cid, $by, $s->submission_no);
            }
            $s->forceFill(['status' => 'submitted', 'method' => $method, 'reference' => $reference, 'submitted_at' => now(), 'submitted_by' => $by->getKey()])->save();

            return $s;
        });
    }

    public function cancel(string $id): ClaimSubmission
    {
        return DB::transaction(function () use ($id) {
            $s = ClaimSubmission::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $s->status === 'draft' || throw new LabRuleViolation('A batch that was sent cannot be cancelled; withdraw its claims instead.', 'submission_state', 409);
            DB::table('claim_submission_items')->where('company_id', $s->company_id)->where('submission_id', $s->id)->delete();
            $s->forceFill(['status' => 'cancelled', 'claim_count' => 0, 'total_amount' => '0.00'])->save();

            return $s;
        });
    }

    /**
     * Everything the cover letter, the detail pages and the CSV need.
     *
     * @return array<string, mixed>
     */
    public function bundle(string $id): array
    {
        $company = (string) $this->tenant->companyId();
        $s = DB::table('claim_submissions as s')->join('insurers as i', fn ($j) => $j->on('i.id', '=', 's.insurer_id')->on('i.company_id', '=', 's.company_id'))
            ->where('s.company_id', $company)->where('s.id', $id)->first(['s.*', 'i.name as insurer_name', 'i.contact_person']) ?? throw new LabRuleViolation('Unknown batch.', 'submission_not_found', 404);
        $lab = DB::table('companies')->where('id', $company)->first(['name']);

        $rows = DB::table('claim_submission_items as si')
            ->join('claims as c', fn ($j) => $j->on('c.id', '=', 'si.claim_id')->on('c.company_id', '=', 'si.company_id'))
            ->join('patients as p', fn ($j) => $j->on('p.id', '=', 'c.patient_id')->on('p.company_id', '=', 'c.company_id'))
            ->join('patient_coverages as pc', fn ($j) => $j->on('pc.id', '=', 'c.patient_coverage_id')->on('pc.company_id', '=', 'c.company_id'))
            ->join('insurance_policies as pol', fn ($j) => $j->on('pol.id', '=', 'pc.policy_id')->on('pol.company_id', '=', 'pc.company_id'))
            ->join('order_coverages as oc', fn ($j) => $j->on('oc.id', '=', 'c.order_coverage_id')->on('oc.company_id', '=', 'c.company_id'))
            ->join('orders as o', fn ($j) => $j->on('o.id', '=', 'oc.order_id')->on('o.company_id', '=', 'oc.company_id'))
            ->leftJoin('preauthorizations as pa', fn ($j) => $j->on('pa.id', '=', 'oc.preauth_id')->on('pa.company_id', '=', 'oc.company_id'))
            ->join('claim_lines as cl', fn ($j) => $j->on('cl.claim_id', '=', 'c.id')->on('cl.company_id', '=', 'c.company_id'))
            ->where('si.company_id', $company)->where('si.submission_id', $id)->orderBy('c.service_date')->orderBy('c.claim_no')->orderBy('cl.description')
            ->get(['c.id as claim_id', 'c.claim_no', 'c.service_date', 'c.billed_amount as claim_total', 'p.name as patient', 'p.mrn', 'pc.member_no', 'pc.relationship', 'pol.policy_no', 'o.order_no', 'pa.approval_code', 'cl.description', 'cl.billed_amount as line_amount']);

        $claims = [];
        foreach ($rows as $r) {
            $claims[$r->claim_id] ??= ['claim_no' => $r->claim_no, 'service_date' => (string) $r->service_date, 'patient' => $r->patient, 'mrn' => $r->mrn, 'member_no' => $r->member_no, 'policy_no' => $r->policy_no, 'order_no' => $r->order_no,
                'approval_code' => $r->approval_code, 'total' => $r->claim_total, 'lines' => []];
            $claims[$r->claim_id]['lines'][] = ['description' => $r->description, 'amount' => $r->line_amount];
        }

        return ['company' => $lab->name ?? '', 'submission' => $s, 'claims' => array_values($claims)];
    }

    /** CSV (UTF-8 BOM, CRLF: opens correctly in Excel). One row per claim line. */
    public function csv(string $id): string
    {
        $b = $this->bundle($id);
        $out = ['Submission,Claim,Service date,Patient,MRN,Member no,Policy no,Order,Pre-auth code,Test,Amount'];
        $q = fn ($v) => '"'.str_replace('"', '""', $this->safe((string) $v)).'"';
        foreach ($b['claims'] as $c) {
            foreach ($c['lines'] as $l) {
                $out[] = implode(',', array_map($q, [$b['submission']->submission_no, $c['claim_no'], $c['service_date'], $c['patient'], $c['mrn'], $c['member_no'], $c['policy_no'], $c['order_no'], $c['approval_code'], $l['description'], $l['amount']]));
            }
        }

        return "\xEF\xBB\xBF".implode("\r\n", $out)."\r\n";
    }

    /** A cell that starts with = + - @ would run as a formula in Excel: prefix it. */
    private function safe(string $v): string
    {
        return $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && ! is_numeric($v) ? "'".$v : $v;
    }
}
