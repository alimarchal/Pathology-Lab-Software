<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\Billing\Coupon;
use App\Models\Billing\CouponRedemption;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Coupon validation (window, branch, referrer/corporate restriction, minimum, total + per-patient limits) and append-only redemptions. */
class CouponService
{
    /**
     * @param  array{patient_id: string, referrer_id: ?string, corporate_client_id: ?string, base_cents: int, lines: list<array{type: string, id: string, price_cents: int}>}  $ctx
     * @return array{coupon: Coupon, amount_cents: int, only_line_index: ?int}
     */
    public function evaluate(string $code, array $ctx, bool $lock = false): array
    {
        $query = Coupon::query()->whereRaw('lower(code) = ?', [mb_strtolower(trim($code))]);
        if ($lock) {
            $query->lockForUpdate(); // serialises concurrent redemptions of the same coupon so a limit can never be overshot
        }
        $coupon = $query->first() ?? throw new LabRuleViolation('This coupon code is not valid.', 'coupon_invalid');

        if (! $coupon->isRedeemableAt()) {
            throw new LabRuleViolation('This coupon is not active or has expired.', 'coupon_expired');
        }
        if ($coupon->referrer_id !== null && $coupon->referrer_id !== ($ctx['referrer_id'] ?? null)) {
            throw new LabRuleViolation('This coupon is only valid for a specific referrer.', 'coupon_referrer_mismatch');
        }
        if ($coupon->corporate_client_id !== null && $coupon->corporate_client_id !== ($ctx['corporate_client_id'] ?? null)) {
            throw new LabRuleViolation('This coupon is only valid for a specific corporate client.', 'coupon_corporate_mismatch');
        }
        if ($ctx['base_cents'] < (int) round((float) $coupon->min_invoice_amount * 100)) {
            throw new LabRuleViolation('The order total is below the minimum for this coupon.', 'coupon_minimum');
        }
        if ($coupon->max_redemptions !== null && $coupon->timesUsed() >= $coupon->max_redemptions) {
            throw new LabRuleViolation('This coupon has been used the maximum number of times.', 'coupon_exhausted');
        }
        if ($coupon->max_per_patient !== null && $this->usedByPatient($coupon, $ctx['patient_id']) >= $coupon->max_per_patient) {
            throw new LabRuleViolation('This patient has already used this coupon the maximum number of times.', 'coupon_patient_limit');
        }

        $base = $ctx['base_cents'];
        $only = null;
        $amount = match ($coupon->kind) {
            'percent' => (int) round($base * (float) $coupon->value / 100),
            'flat' => (int) round((float) $coupon->value * 100),
            'free_test', 'free_package' => $this->freeLine($coupon, $ctx['lines'], $only),
        };

        if ($coupon->max_discount_amount !== null) {
            $amount = min($amount, (int) round((float) $coupon->max_discount_amount * 100));
        }
        $amount = min($amount, $base);

        if ($amount <= 0) {
            throw new LabRuleViolation('This coupon gives no discount on this order.', 'coupon_not_applicable');
        }

        return ['coupon' => $coupon, 'amount_cents' => $amount, 'only_line_index' => $only];
    }

    /** Net redemptions by the patient and by every record merged into it (the ledger rows are immutable, so they keep the old id). */
    public function usedByPatient(Coupon $coupon, string $patientId): int
    {
        $ids = DB::table('patients')->where('company_id', $coupon->company_id)->where('merged_into_id', $patientId)->pluck('id')->push($patientId)->all();

        return CouponRedemption::query()->where('coupon_id', $coupon->id)->where('entry_type', 'redeem')->whereIn('patient_id', $ids)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('coupon_redemptions as rv')->whereColumn('rv.reverses_id', 'coupon_redemptions.id'))
            ->count();
    }

    public function redeem(Coupon $coupon, string $invoiceId, string $patientId, string $discountId, int $amountCents, User $by): CouponRedemption
    {
        return CouponRedemption::create([
            'coupon_id' => $coupon->id, 'entry_type' => 'redeem', 'invoice_id' => $invoiceId, 'patient_id' => $patientId, 'discount_id' => $discountId,
            'amount' => $amountCents / 100, 'redeemed_by' => $by->getKey(), 'redeemed_at' => now(),
        ]);
    }

    /** Give the coupon use back (order cancelled): a new `reverse` row, the original is never edited. */
    public function reverseForInvoice(string $invoiceId, User $by): int
    {
        $rows = CouponRedemption::query()->where('invoice_id', $invoiceId)->where('entry_type', 'redeem')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('coupon_redemptions as rv')->whereColumn('rv.reverses_id', 'coupon_redemptions.id'))->get();

        foreach ($rows as $r) {
            CouponRedemption::create([
                'coupon_id' => $r->coupon_id, 'entry_type' => 'reverse', 'reverses_id' => $r->id, 'invoice_id' => $r->invoice_id, 'patient_id' => $r->patient_id,
                'discount_id' => $r->discount_id, 'amount' => $r->amount, 'redeemed_by' => $by->getKey(), 'redeemed_at' => now(),
            ]);
        }

        return $rows->count();
    }

    private function freeLine(Coupon $coupon, array $lines, ?int &$only): int
    {
        $type = $coupon->kind === 'free_test' ? 'test' : 'package';
        $wanted = $coupon->kind === 'free_test' ? $coupon->test_id : $coupon->package_id;

        foreach ($lines as $i => $line) {
            if ($line['type'] === $type && $line['id'] === $wanted) {
                $only = $i;

                return $line['price_cents'];
            }
        }

        throw new LabRuleViolation('The free '.$type.' of this coupon is not on the order.', 'coupon_not_applicable');
    }
}
