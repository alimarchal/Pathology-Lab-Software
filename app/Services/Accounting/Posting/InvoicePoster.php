<?php

namespace App\Services\Accounting\Posting;

use Illuminate\Support\Facades\DB;

/**
 * Invoice: Dr receivable (party, invoice reference) = total; Cr revenue by department = gross; Dr discount allowed = discounts (waivers and
 * coupons included); Cr tax payable = tax; and the referrer commission accrued on its lines: Dr commission expense, Cr commission payable (referrer).
 * Lines added, removed, discounted or voided later simply change the desired state, and the engine posts the difference.
 */
class InvoicePoster extends SourcePoster
{
    public function type(): string
    {
        return 'invoice';
    }

    public function state(string $companyId, string $id, bool $posted): ?SourceState
    {
        $inv = DB::table('invoices')->where('company_id', $companyId)->where('id', $id)->first();
        if ($inv === null || $inv->status === 'draft' || $inv->issued_at === null) {
            return null;
        }

        $state = new SourceState($inv->branch_id, $this->day($companyId, $inv->issued_at), 'SV', 'issued', "Invoice {$inv->invoice_no}", $inv->invoice_no);
        $items = DB::table('invoice_items as ii')
            ->leftJoin('order_items as oi', fn ($j) => $j->on('oi.id', '=', 'ii.order_item_id')->on('oi.company_id', '=', 'ii.company_id'))
            ->leftJoin('tests as t', fn ($j) => $j->on('t.id', '=', 'oi.test_id')->on('t.company_id', '=', 'oi.company_id'))
            ->where('ii.company_id', $companyId)->where('ii.invoice_id', $id)
            ->get(['ii.quantity', 'ii.unit_price', 'ii.discount_amount', 'ii.tax_amount', 'ii.order_item_id', 'oi.package_id', 't.department_id']);

        if ($inv->status === 'void') {
            return $state;
        }

        $gross = $discount = $tax = 0;
        foreach ($items as $i) {
            $gross += $this->cents((float) $i->quantity * (float) $i->unit_price);
            $discount += $this->cents($i->discount_amount);
            $tax += $this->cents($i->tax_amount);
        }

        // the header and the lines are written in separate statements: wait until they agree
        if ($gross !== $this->cents($inv->subtotal) || $discount !== $this->cents($inv->discount_total) || $tax !== $this->cents($inv->tax_total)) {
            return null;
        }

        foreach ($items as $i) {
            $g = $this->cents((float) $i->quantity * (float) $i->unit_price);
            $d = $this->cents($i->discount_amount);
            $department = $i->department_id;
            $revenue = $i->package_id !== null ? $this->roles->accountId($companyId, 'revenue_package')
                : ($department !== null ? $this->roles->accountId($companyId, 'revenue', null, $department) : $this->roles->accountId($companyId, 'revenue_other'));

            $state->add($revenue, -$g, null, $department);
            $state->add($this->roles->accountId($companyId, 'discount_allowed'), $d, null, $department);
        }

        if ($tax > 0) {
            $state->add($this->roles->accountId($companyId, 'tax_payable'), -$tax);
        }

        // an insured order: the insurer owes its share (its own receivable account and party, same invoice reference), the patient only the rest
        $insurer = $this->cents($inv->insurer_share ?? 0);
        [$ar, $party] = $this->receivable($companyId, $inv->corporate_client_id, $inv->patient_id);
        $state->add($ar, $gross - $discount + $tax - $insurer, null, null, $party, 'invoice', $id);
        if ($insurer > 0 && $inv->insurer_id !== null) {
            $state->add($this->roles->accountId($companyId, 'ar_insurer'), $insurer, null, null, $this->parties->forEntity($companyId, 'insurer', $inv->insurer_id), 'invoice', $id);
        }

        $commissions = DB::table('referrer_commissions as rc')
            ->join('invoice_items as ii', fn ($j) => $j->on('ii.id', '=', 'rc.invoice_item_id')->on('ii.company_id', '=', 'rc.company_id'))
            ->leftJoin('order_items as oi', fn ($j) => $j->on('oi.id', '=', 'ii.order_item_id')->on('oi.company_id', '=', 'ii.company_id'))
            ->leftJoin('tests as t', fn ($j) => $j->on('t.id', '=', 'oi.test_id')->on('t.company_id', '=', 'oi.company_id'))
            ->where('rc.company_id', $companyId)->where('ii.invoice_id', $id)->where('rc.status', '<>', 'cancelled')
            ->groupBy('rc.referrer_id', 't.department_id')->selectRaw('rc.referrer_id, t.department_id, SUM(rc.commission_amount) AS amount')->get();

        foreach ($commissions as $c) {
            $cents = $this->cents($c->amount);
            $state->add($this->roles->accountId($companyId, 'commission_expense'), $cents, null, $c->department_id);
            $state->add($this->roles->accountId($companyId, 'commission_payable'), -$cents, null, null, $this->parties->forEntity($companyId, 'referrer', $c->referrer_id));
        }

        return $state;
    }
}
