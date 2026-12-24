<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use App\Models\Accounting\PartyPayment;
use App\Models\User;
use App\Services\Lab\ShiftService;
use Illuminate\Support\Facades\DB;

/**
 * Supplier payments and manual customer receipts. The model event posts the journal entry in the same transaction (AutoPoster);
 * a closed period or a missing account makes the whole payment fail. Wrong payments are voided (mirrored in the ledger), never deleted.
 */
class PartyPaymentService
{
    private const ENTITY_TABLES = ['supplier' => 'suppliers', 'referrer' => 'referrers', 'patient' => 'patients', 'corporate' => 'corporate_clients'];

    public function __construct(private readonly PartyService $parties) {}

    /** @param  array<string, mixed>  $d  validated PartyPaymentRequest data */
    public function create(array $d, User $by): PartyPayment
    {
        $expected = in_array($d['party_type'], ['supplier', 'referrer'], true) ? 'pay' : 'receive';
        if ($d['direction'] !== $expected) {
            throw new AccountingException($expected === 'pay' ? 'Suppliers and referrers are paid.' : 'Patients and corporate clients pay us.', 'party_direction', 422);
        }

        return DB::transaction(function () use ($d, $by) {
            app(LedgerChainService::class)->queue();
            $companyId = (string) $by->company_id;
            $table = self::ENTITY_TABLES[$d['party_type']];
            if (! DB::table($table)->where('company_id', $companyId)->where('id', $d['entity_id'])->exists()) {
                throw new AccountingException('Unknown '.$d['party_type'].'.', 'party_missing', 404);
            }

            $payment = new PartyPayment(array_intersect_key($d, array_flip(['branch_id', 'direction', 'method', 'bank_account_id', 'amount', 'paid_on', 'reference', 'notes'])));
            $payment->party_id = $this->parties->forEntity($companyId, $d['party_type'], $d['entity_id']);
            $payment->forceFill(['created_by' => $by->getKey(), 'status' => 'posted', 'shift_id' => $d['method'] === 'cash' ? app(ShiftService::class)->drawerShiftId($by, (string) $d['branch_id']) : null])->save();

            return $payment->refresh();
        });
    }

    public function void(PartyPayment $payment, string $reason, User $by): PartyPayment
    {
        return DB::transaction(function () use ($payment, $reason, $by) {
            app(LedgerChainService::class)->queue();
            $payment = PartyPayment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
            if ($payment->status === 'void') {
                throw new AccountingException('This payment is already void.', 'already_void', 409);
            }

            $payment->forceFill(['status' => 'void', 'voided_at' => now(), 'voided_by' => $by->getKey(), 'void_reason' => mb_substr($reason, 0, 255)])->save();

            return $payment->refresh();
        });
    }
}
