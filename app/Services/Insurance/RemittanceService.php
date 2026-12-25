<?php

namespace App\Services\Insurance;

use App\Events\Accounting\AccountingSourceChanged;
use App\Exceptions\LabRuleViolation;
use App\Models\Insurance\InsurerRemittance;
use App\Models\User;
use App\Services\Accounting\LedgerChainService;
use App\Services\Lab\LabAudit;
use App\Services\NumberSequenceService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Money from an insurer. One remittance (payment advice) can settle many claims; what is not applied yet waits as an advance from the insurer.
 * Posting is locked per insurer + reference, so two people entering the same advice cannot both succeed. Write-offs live here too.
 */
class RemittanceService
{
    public function __construct(private readonly NumberSequenceService $numbers, private readonly ClaimService $claims, private readonly CurrentTenant $tenant, private readonly LabAudit $audit) {}

    /**
     * @param  array{insurer_id: string, received_on: string, method?: string, bank_account_id?: ?string, reference: string, amount: float|int|string, notes?: ?string, allocations?: list<array{claim_id: string, amount: float|int|string, shortfall?: float|int|string, denial_reason_id?: ?string}>}  $d
     */
    public function post(array $d, User $by): InsurerRemittance
    {
        $branch = $this->tenant->branchId() ?? throw new LabRuleViolation('Pick a branch first.', 'branch_required', 409);
        $company = (string) $this->tenant->companyId();
        $reference = trim($d['reference']);

        try {
            return DB::transaction(function () use ($d, $by, $branch, $company, $reference) {
                app(LedgerChainService::class)->queue();
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["insurer_rem:{$company}:{$d['insurer_id']}:".mb_strtolower($reference)]);
                DB::table('insurers')->where('company_id', $company)->where('id', $d['insurer_id'])->lockForUpdate()->first() ?? throw new LabRuleViolation('Unknown insurer.', 'insurer_not_found', 404);

                if (DB::table('insurer_remittances')->where('company_id', $company)->where('insurer_id', $d['insurer_id'])->whereRaw('lower(reference) = ?', [mb_strtolower($reference)])->where('status', 'posted')->exists()) {
                    throw new LabRuleViolation("Payment advice {$reference} from this insurer is already recorded.", 'duplicate_remittance', 409, ['reference' => $reference]);
                }
                $amount = Money::cents($d['amount']);
                if ($amount <= 0) {
                    throw new LabRuleViolation('The amount must be more than zero.', 'amount_zero', 422);
                }

                $r = new InsurerRemittance([
                    'remittance_no' => $this->numbers->next('insurer_remittance', null, null, $company), 'insurer_id' => $d['insurer_id'], 'received_on' => $d['received_on'], 'method' => $d['method'] ?? 'bank_transfer',
                    'bank_account_id' => $d['bank_account_id'] ?? null, 'reference' => mb_substr($reference, 0, 100), 'amount' => Money::fmt($amount), 'notes' => $d['notes'] ?? null, 'created_by' => $by->getKey(),
                ]);
                $r->forceFill(['status' => 'posted', 'branch_id' => $branch, 'allocated_amount' => '0.00'])->save();

                $this->allocate($r, $d['allocations'] ?? [], $by);
                event(new AccountingSourceChanged($company, 'insurer_remittance', $r->id));

                return $r->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw new LabRuleViolation("Payment advice {$reference} from this insurer is already recorded.", 'duplicate_remittance', 409, ['reference' => $reference]);
        }
    }

    /** Apply part of an already posted remittance to more claims later. */
    public function apply(string $remittanceId, array $allocations, User $by): InsurerRemittance
    {
        return DB::transaction(function () use ($remittanceId, $allocations, $by) {
            app(LedgerChainService::class)->queue();
            $r = InsurerRemittance::query()->whereKey($remittanceId)->lockForUpdate()->firstOrFail();
            $r->status === 'posted' || throw new LabRuleViolation('This payment advice was cancelled.', 'remittance_void', 409);
            $this->allocate($r, $allocations, $by);
            event(new AccountingSourceChanged($r->company_id, 'insurer_remittance', $r->id));

            return $r->refresh();
        });
    }

    /** @param  list<array<string, mixed>>  $allocations */
    private function allocate(InsurerRemittance $r, array $allocations, User $by): void
    {
        $total = 0;
        foreach ($allocations as $a) {
            $cents = Money::cents($a['amount']);
            if ($cents <= 0) {
                throw new LabRuleViolation('Each amount applied to a claim must be more than zero.', 'amount_zero', 422);
            }
            $claim = DB::table('claims')->where('company_id', $r->company_id)->where('id', $a['claim_id'])->lockForUpdate()->first() ?? throw new LabRuleViolation('Unknown claim.', 'claim_not_found', 404);
            if ($claim->insurer_id !== $r->insurer_id) {
                throw new LabRuleViolation("Claim {$claim->claim_no} belongs to another insurer.", 'claim_insurer_mismatch', 422, ['claim_no' => $claim->claim_no]);
            }
            if (! in_array($claim->status, ClaimService::SETTLEABLE, true)) {
                throw new LabRuleViolation("Claim {$claim->claim_no} is {$claim->status} and cannot receive money. Send it to the insurer first.", 'claim_state', 409, ['claim_no' => $claim->claim_no]);
            }
            $outstanding = Money::cents($claim->billed_amount) - Money::cents($claim->paid_amount) - Money::cents($claim->written_off_amount);
            if ($cents > $outstanding) {
                throw new LabRuleViolation("Claim {$claim->claim_no} is only owed ".Money::fmt($outstanding).'. Apply less, or keep the rest as an advance.', 'over_allocation', 422, ['claim_no' => $claim->claim_no, 'outstanding' => Money::fmt($outstanding)]);
            }
            $shortfall = isset($a['shortfall']) ? Money::cents($a['shortfall']) : 0;
            if ($shortfall > 0 && empty($a['denial_reason_id'])) {
                throw new LabRuleViolation("Say why claim {$claim->claim_no} was paid short (choose a reason).", 'denial_reason_required', 422, ['claim_no' => $claim->claim_no]);
            }

            DB::table('remittance_allocations')->insert(['id' => Str::uuid7()->toString(), 'company_id' => $r->company_id, 'remittance_id' => $r->id, 'claim_id' => $claim->id, 'amount' => Money::fmt($cents),
                'shortfall_amount' => Money::fmt($shortfall), 'denial_reason_id' => $a['denial_reason_id'] ?? null, 'created_by' => $by->getKey(), 'created_at' => now()]);
            $total += $cents;

            // a claim paid before any decision was recorded is decided by the payment: approved in full, less any shortfall the insurer disallowed
            if (in_array($claim->status, ClaimService::DECIDABLE, true)) {
                $this->claims->decideFromPayment($claim->id, $shortfall, $a['denial_reason_id'] ?? null, 'Decided by payment advice '.$r->remittance_no, $by);
            }
            $this->claims->recalculate($claim->id, $by, 'payment_received');
        }

        $new = Money::cents($r->allocated_amount) + $total;
        if ($new > Money::cents($r->amount)) {
            throw new LabRuleViolation('You applied more than the payment received ('.Money::fmt(Money::cents($r->amount)).').', 'over_allocation', 422, ['unapplied' => Money::fmt(Money::cents($r->amount) - Money::cents($r->allocated_amount))]);
        }
        $r->forceFill(['allocated_amount' => Money::fmt($new)])->save();
    }

    /** Cancel a posted payment advice (entered by mistake): its allocations are removed, the claims re-open, the ledger entry is reversed. */
    public function void(string $remittanceId, string $reason, User $by): InsurerRemittance
    {
        return DB::transaction(function () use ($remittanceId, $reason, $by) {
            app(LedgerChainService::class)->queue();
            $r = InsurerRemittance::query()->whereKey($remittanceId)->lockForUpdate()->firstOrFail();
            $r->status === 'posted' || throw new LabRuleViolation('This payment advice is already cancelled.', 'remittance_void', 409);
            if (trim($reason) === '') {
                throw new LabRuleViolation('Say why it is being cancelled.', 'reason_required', 422);
            }
            $claimIds = DB::table('remittance_allocations')->where('company_id', $r->company_id)->where('remittance_id', $r->id)->pluck('claim_id')->unique();
            $r->forceFill(['status' => 'void', 'voided_at' => now(), 'voided_by' => $by->getKey(), 'void_reason' => mb_substr($reason, 0, 255)])->save();
            foreach ($claimIds as $cid) {
                $this->claims->recalculate($cid, $by, 'payment_reversed');
            }
            $this->audit->custom($r->company_id, $r->branch_id, 'insurer_remittance_voided', 'insurer_remittance', $r->id, null, ['remittance_no' => $r->remittance_no, 'amount' => $r->amount, 'reason' => $reason, 'by' => $by->getKey()]);
            event(new AccountingSourceChanged($r->company_id, 'insurer_remittance', $r->id));

            return $r->refresh();
        });
    }

    /**
     * Give up on money the insurer will not pay. Needs claims.write_off (checked by the controller); the actor is the approver, the reason is mandatory.
     *
     * @param  'contractual'|'short_pay'|'bad_debt'  $kind
     */
    public function writeOff(string $claimId, string $kind, float|int|string $amount, string $reason, ?string $denialReasonId, User $approver): object
    {
        $branch = $this->tenant->branchId() ?? throw new LabRuleViolation('Pick a branch first.', 'branch_required', 409);

        return DB::transaction(function () use ($claimId, $kind, $amount, $reason, $denialReasonId, $approver, $branch) {
            app(LedgerChainService::class)->queue();
            $claim = DB::table('claims')->where('id', $claimId)->where('company_id', $this->tenant->companyId())->lockForUpdate()->first() ?? throw new LabRuleViolation('Unknown claim.', 'claim_not_found', 404);
            if (trim($reason) === '') {
                throw new LabRuleViolation('Say why this is being written off.', 'reason_required', 422);
            }
            if (! in_array($claim->status, ClaimService::SETTLEABLE, true) || $claim->status === 'paid' && Money::cents($claim->billed_amount) - Money::cents($claim->paid_amount) - Money::cents($claim->written_off_amount) === 0) {
                throw new LabRuleViolation("Claim {$claim->claim_no} is {$claim->status}; there is nothing to write off yet.", 'claim_state', 409);
            }
            $cents = Money::cents($amount);
            $outstanding = Money::cents($claim->billed_amount) - Money::cents($claim->paid_amount) - Money::cents($claim->written_off_amount);
            if ($cents <= 0 || $cents > $outstanding) {
                throw new LabRuleViolation('The write-off must be more than zero and no more than the '.Money::fmt($outstanding).' still owed.', 'write_off_amount', 422, ['outstanding' => Money::fmt($outstanding)]);
            }
            $id = Str::uuid7()->toString();
            DB::table('claim_write_offs')->insert(['id' => $id, 'company_id' => $claim->company_id, 'branch_id' => $branch, 'claim_id' => $claim->id, 'kind' => $kind, 'amount' => Money::fmt($cents),
                'reason' => mb_substr($reason, 0, 255), 'denial_reason_id' => $denialReasonId, 'approved_by' => $approver->getKey(), 'created_at' => now()]);
            $this->audit->custom($claim->company_id, $branch, 'claim_written_off', 'claim', $claim->id, null, ['claim_no' => $claim->claim_no, 'kind' => $kind, 'amount' => $cents / 100, 'reason' => $reason, 'approved_by' => $approver->getKey()]);
            event(new AccountingSourceChanged($claim->company_id, 'claim_write_off', $id));
            $this->claims->recalculate($claim->id, $approver, 'written_off');

            return DB::table('claim_write_offs')->forCompany()->where('id', $id)->first();
        });
    }
}
