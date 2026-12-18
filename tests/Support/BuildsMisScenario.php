<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Party\Patient;
use App\Models\User;
use App\Services\DailyStatsRefresher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * A small but complete trading period for the MIS report tests. TODAY is 2026-12-18 12:00 (company timezone); all trading is 10-16 December.
 *
 *  Company A: branch A1 (main) and A2, owner, accountant at A1, receptionist at A2.      Company B: one branch B1 (must never leak into A's numbers).
 *  Tests: HB 300 (Hematology, TAT 4 h, repeat warning 7 days), GLU 200 and LIP 900 (Biochemistry).
 *
 *  Orders (all 10:00 local):
 *   o1 A1 10 Dec  P1 Dr Ahmed        HB 300 + LIP 900          invoice 1200, paid cash 1200 (shift S1, cashier Rida)
 *   o2 A1 11 Dec  P2 Dr Bilal+centre GLU 200 + HB 300-50       invoice 500-50, paid card 200 + cash 100 (shift S2 open), balance 150, manual discount 50
 *   o3 A1 12 Dec  P1 Dr Ahmed        HB 300 (repeat of o1)     invoice 300, paid wallet 300; 100 cash refunded on 13 Dec; HB not yet released (overdue)
 *   o4 A1 12 Dec  cancelled order
 *   o5 A2 11 Dec  P3 no doctor       LIP 900                   invoice 900, paid bank transfer 900
 *   o6 A2 14 Dec  P4 corporate ACME  GLU 200 + HB 300          invoice 500 to ACME due 1 Dec, unpaid; waiver 100; GLU not yet released (overdue)
 *   B  o7 B1 11 Dec  HB 300 paid cash 300
 *
 *  Expected: collected A = 2700 (A1 1800, A2 900), refunded 100, billed 3400, discount 50, net 3350; revenue A1 1950, A2 1400; Hematology 1150 (4), Biochemistry 2200 (4).
 */
trait BuildsMisScenario
{
    use BuildsLabFixtures;

    /** @var array<string, mixed> */
    protected array $m = [];

    protected string $tz = 'Asia/Karachi';

    protected function at(string $localTime): string
    {
        return CarbonImmutable::parse($localTime, $this->tz)->utc()->toDateTimeString();
    }

    protected function buildMis(): void
    {
        config(['inertia.testing.ensure_pages_exist' => false]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18 12:00:00', $this->tz));
        Carbon::setTestNow(Carbon::parse('2026-12-18 12:00:00', $this->tz));

        $a = $this->createLab('Mis Alpha');
        $b = $this->createLab('Mis Beta');
        $this->asSystem(fn () => DB::table('companies')->whereIn('id', [$a['company']->id, $b['company']->id])->update(['timezone' => $this->tz]));
        $a1 = $a['branch'];
        $a2 = $this->asSystem(function () use ($a) {
            $branch = (new Branch)->forceFill(['company_id' => $a['company']->id, 'code' => 'A2', 'name' => 'Alpha Branch 2', 'is_main' => false, 'numbering_prefix' => 'A2']);
            $branch->save();

            return $branch;
        });
        $this->asSystem(fn () => $a['owner']->grantBranches([$a2->id]));
        $labA = ['company' => $a['company'], 'branch' => $a1, 'owner' => $a['owner']] + $this->catalog($a);
        $labB = ['company' => $b['company'], 'branch' => $b['branch'], 'owner' => $b['owner']] + $this->catalog($b);
        $cid = $a['company']->id;

        // HB is the repeat-warning test
        $this->asSystem(fn () => DB::table('tests')->where('company_id', $cid)->where('code', 'HB')->update(['repeat_warning_days' => 7]));

        $m = ['A' => $a, 'B' => $b, 'a1' => $a1, 'a2' => $a2, 'b1' => $b['branch'], 'labA' => $labA, 'labB' => $labB];
        $m['accountant'] = $this->staff($labA, 'Accountant', $a1);
        $m['recA2'] = $this->staff(['company' => $a['company'], 'branch' => $a2], 'Receptionist', $a2);
        $m['recA1'] = $this->staff($labA, 'Receptionist', $a1);
        $m['rida'] = $this->staff($labA, 'Receptionist', $a1);          // cashier
        $m['second'] = $this->staff($labA, 'Receptionist', $a1);        // second cashier / approver
        $m['ownerB'] = $b['owner'];
        $m['storeKeeper'] = $this->staff($labA, 'Store Keeper', $a1);

        $ahmed = $this->ins('referrers', ['company_id' => $cid, 'code' => 'AHM', 'name' => 'Dr. Ahmed', 'kind' => 'doctor']);
        $bilal = $this->ins('referrers', ['company_id' => $cid, 'code' => 'BIL', 'name' => 'Dr. Bilal', 'kind' => 'hospital']);
        $centre = $this->ins('collection_centres', ['company_id' => $cid, 'branch_id' => $a1->id, 'code' => 'GUL', 'name' => 'Gulberg Collection Point']);
        $acme = $this->ins('corporate_clients', ['company_id' => $cid, 'code' => 'ACME', 'name' => 'ACME Industries']);
        $m += compact('ahmed', 'bilal', 'centre', 'acme');

        $p = fn (Branch $br, string $mrn, string $name) => $this->asSystem(fn () => Patient::factory()->forBranch($br)->create(['mrn' => $mrn, 'name' => $name, 'sex' => 'male', 'dob' => '1990-01-01', 'created_at' => $this->at('2026-12-10 08:00')]));
        $p1 = $p($a1, 'MIS-001', 'Patient One');
        $p2 = $p($a1, 'MIS-002', 'Patient Two');
        $p3 = $p($a2, 'MIS-003', 'Patient Three');
        $p4 = $p($a2, 'MIS-004', 'Patient Four');
        $pb = $p($b['branch'], 'MIS-B01', 'Patient Bee');

        $user = $a['owner']->id;
        $hem = $labA['hem']->id;
        // an order with its lines. Each line: [test, list, discount, release minutes after order|null, result flag, critical]
        $order = function (array $lab, Branch $br, Patient $pt, string $no, string $when, array $lines, array $o = []) {
            return $this->asSystem(function () use ($lab, $br, $pt, $no, $when, $lines, $o) {
                $ordered = $this->at($when);
                $order = Order::factory()->forBranch($br)->create(['order_no' => $no, 'patient_id' => $pt->id, 'ordered_at' => $ordered, 'referrer_id' => $o['referrer'] ?? null, 'collection_centre_id' => $o['centre'] ?? null,
                    'corporate_client_id' => $o['corporate'] ?? null] + (($o['cancelled'] ?? false) ? ['status' => 'cancelled', 'cancelled_at' => $ordered, 'cancel_reason' => 'Patient left'] : []));
                $items = [];

                foreach ($lines as [$test, $list, $disc, $release, $flag, $crit]) {
                    $hours = $test->tat_hours;
                    $item = OrderItem::factory()->state(['company_id' => $lab['company']->id, 'order_id' => $order->id, 'test_id' => $test->id])->create([
                        'item_type' => 'test', 'list_price' => $list, 'discount_amount' => $disc, 'status' => ($o['cancelled'] ?? false) ? 'cancelled' : ($release === null ? 'in_progress' : 'approved'),
                        'tat_due_at' => CarbonImmutable::parse($ordered)->addHours($hours),
                    ]);
                    $items[] = [$item, $test, $release, $flag, $crit];
                }

                return [$order, $items];
            });
        };
        $result = function (array $lab, $item, $test, int $release, string $flag, bool $crit, string $ordered, string $by) {
            $this->asSystem(function () use ($lab, $item, $test, $release, $flag, $crit, $ordered, $by) {
                $param = $this->makeParameter($lab, $test);
                $entered = CarbonImmutable::parse($ordered)->addHour();
                $approved = CarbonImmutable::parse($ordered)->addMinutes($release);
                $id = $this->ins('results', ['company_id' => $lab['company']->id, 'order_item_id' => $item->id, 'parameter_id' => $param->id, 'value_numeric' => 12.5, 'status' => 'approved', 'flag' => $flag,
                    'entered_by' => $by, 'entered_at' => $entered, 'verified_by' => $by, 'verified_at' => $entered, 'approved_by' => $by, 'approved_at' => $approved] + ($crit ? ['critical_notified_at' => $entered, 'critical_notified_by' => $by, 'critical_notified_to' => 'Dr. Ahmed'] : []));
                $this->m['results'][$item->id] = $id;
            });
        };
        $this->m = $m;
        $T = $labA;
        $B = $labB;

        // ---- company A -------------------------------------------------------------------------------------------------------------
        [$o1, $i1] = $order($labA, $a1, $p1, 'A1-0001', '2026-12-10 10:00', [[$T['hb'], 300, 0, 330, 'high', false], [$T['lip'], 900, 0, 120, 'critical_high', true]], ['referrer' => $ahmed]);
        [$o2, $i2] = $order($labA, $a1, $p2, 'A1-0002', '2026-12-11 10:00', [[$T['glu'], 200, 0, 120, 'normal', false], [$T['hb'], 300, 50, 120, 'low', false]], ['referrer' => $bilal, 'centre' => $centre]);
        [$o3, $i3] = $order($labA, $a1, $p1, 'A1-0003', '2026-12-12 10:00', [[$T['hb'], 300, 0, null, 'normal', false]], ['referrer' => $ahmed]);
        [$o4] = $order($labA, $a1, $p2, 'A1-0004', '2026-12-12 11:00', [[$T['glu'], 200, 0, null, 'normal', false]], ['cancelled' => true]);
        [$o5, $i5] = $order($labA, $a2, $p3, 'A2-0001', '2026-12-11 10:00', [[$T['lip'], 900, 0, 120, 'normal', false]]);
        [$o6, $i6] = $order($labA, $a2, $p4, 'A2-0002', '2026-12-14 10:00', [[$T['glu'], 200, 0, null, 'normal', false], [$T['hb'], 300, 0, 120, 'normal', false]], ['corporate' => $acme]);

        foreach ([[$o1, $i1, '2026-12-10 10:00'], [$o2, $i2, '2026-12-11 10:00'], [$o5, $i5, '2026-12-11 10:00'], [$o6, $i6, '2026-12-14 10:00']] as [$o, $items, $when]) {
            foreach ($items as [$item, $test, $release, $flag, $crit]) {
                if ($release !== null) {
                    $result($labA, $item, $test, $release, $flag, $crit, $this->at($when), $user);
                }
            }
        }

        $this->asSystem(function () use ($i2, $user) {
            $hbResult = $this->m['results'][$i2[1][0]->id];
            $this->ins('result_amendments', ['company_id' => DB::table('results')->where('id', $hbResult)->value('company_id'), 'result_id' => $hbResult, 'reason' => 'Transcription error', 'amended_by' => $user, 'amended_at' => $this->at('2026-12-12 09:00'), 'new_value_numeric' => 11.9, 'old_value_numeric' => 12.5]);
        });

        // invoices and money
        $invoice = fn (string $no, Order $o, Branch $br, ?Patient $pt, string $issued, float $sub, float $disc, float $paid, array $x = []) => $this->ins('invoices', [
            'company_id' => $cid, 'branch_id' => $br->id, 'invoice_no' => $no, 'order_id' => $o->id, 'patient_id' => $pt?->id, 'status' => $paid >= $sub - $disc ? 'paid' : ($paid > 0 ? 'partially_paid' : 'issued'),
            'issued_at' => $this->at($issued), 'subtotal' => $sub, 'discount_total' => $disc, 'tax_total' => 0, 'amount_paid' => $paid, 'created_by' => $user] + $x);
        $inv1 = $invoice('INV-1', $o1, $a1, $p1, '2026-12-10 10:30', 1200, 0, 1200);
        $inv2 = $invoice('INV-2', $o2, $a1, $p2, '2026-12-11 10:30', 500, 50, 300);
        $inv3 = $invoice('INV-3', $o3, $a1, $p1, '2026-12-12 10:30', 300, 0, 300);
        $inv5 = $invoice('INV-5', $o5, $a2, $p3, '2026-12-11 10:30', 900, 0, 900);
        $inv6 = $invoice('INV-6', $o6, $a2, null, '2026-12-14 10:30', 500, 0, 0, ['corporate_client_id' => $acme, 'due_date' => '2026-12-01']);
        $this->m['inv'] = compact('inv1', 'inv2', 'inv3', 'inv5', 'inv6');

        $shift1 = $this->ins('cashier_shifts', ['company_id' => $cid, 'branch_id' => $a1->id, 'user_id' => $m['rida']->id, 'status' => 'closed', 'opened_at' => $this->at('2026-12-10 09:00'), 'opening_cash' => 5000, 'closed_at' => $this->at('2026-12-10 18:00'), 'expected_cash' => 6200, 'counted_cash' => 6150]);
        $shift2 = $this->ins('cashier_shifts', ['company_id' => $cid, 'branch_id' => $a1->id, 'user_id' => $m['second']->id, 'status' => 'open', 'opened_at' => $this->at('2026-12-11 09:00'), 'opening_cash' => 2000]);
        $pay = fn (string $no, string $inv, Branch $br, string $method, float $amt, string $when, string $by, ?string $shift = null, ?Patient $pt = null) => $this->ins('payments', ['company_id' => $cid, 'branch_id' => $br->id, 'receipt_no' => $no, 'invoice_id' => $inv, 'patient_id' => $pt?->id,
            'method' => $method, 'amount' => $amt, 'status' => 'posted', 'received_at' => $this->at($when), 'received_by' => $by, 'shift_id' => $shift]);
        $pay1 = $pay('R-1', $inv1, $a1, 'cash', 1200, '2026-12-10 10:35', $m['rida']->id, $shift1, $p1);
        $pay('R-2', $inv2, $a1, 'card', 200, '2026-12-11 10:35', $m['second']->id, $shift2, $p2);
        $pay2 = $pay('R-3', $inv2, $a1, 'cash', 100, '2026-12-11 10:36', $m['second']->id, $shift2, $p2);
        $pay('R-4', $inv3, $a1, 'wallet', 300, '2026-12-12 10:35', $m['rida']->id, null, $p1);
        $pay('R-5', $inv5, $a2, 'bank_transfer', 900, '2026-12-11 10:35', $m['recA2']->id, null, $p3);
        $this->ins('payments', ['company_id' => $cid, 'branch_id' => $a1->id, 'receipt_no' => 'R-VOID', 'invoice_id' => $inv3, 'shift_id' => $shift1, 'method' => 'cash', 'amount' => 999, 'status' => 'void', 'received_at' => $this->at('2026-12-12 11:00'), 'received_by' => $m['rida']->id, 'voided_at' => $this->at('2026-12-12 11:05'), 'voided_by' => $user, 'void_reason' => 'Wrong amount']);
        $this->ins('refunds', ['company_id' => $cid, 'branch_id' => $a1->id, 'refund_no' => 'RF-1', 'payment_id' => $pay2, 'shift_id' => $shift2, 'method' => 'cash', 'amount' => 100, 'reason' => 'Test cancelled by patient', 'refunded_at' => $this->at('2026-12-13 10:00'), 'created_by' => $m['second']->id, 'approved_by' => $user]);
        $this->ins('discounts', ['company_id' => $cid, 'invoice_id' => $inv2, 'mode' => 'amount', 'value' => 50, 'amount' => 50, 'reason' => 'Senior citizen', 'requested_by' => $m['second']->id, 'approved_by' => $user, 'approved_at' => $this->at('2026-12-11 10:20'), 'source' => 'manual', 'created_at' => $this->at('2026-12-11 10:20')]);
        $this->ins('waivers', ['company_id' => $cid, 'branch_id' => $a2->id, 'invoice_id' => $inv6, 'category' => 'charity', 'amount' => 100, 'reason' => 'Charity ward', 'requested_by' => $m['recA2']->id, 'approved_by' => $user, 'approved_at' => $this->at('2026-12-14 11:00'), 'created_at' => $this->at('2026-12-14 11:00')]);
        // one revoked waiver must NOT be counted
        $this->ins('waivers', ['company_id' => $cid, 'branch_id' => $a2->id, 'invoice_id' => $inv6, 'category' => 'other', 'amount' => 77, 'reason' => 'Mistake', 'requested_by' => $m['recA2']->id, 'approved_by' => $user, 'approved_at' => $this->at('2026-12-14 11:10'), 'revoked_by' => $user, 'revoked_at' => $this->at('2026-12-14 11:20'), 'revoke_reason' => 'Entered twice', 'created_at' => $this->at('2026-12-14 11:10')]);

        // commissions: Ahmed accrued 120 + approved 30; Bilal cancelled 45
        $line = fn (string $inv, float $amt) => $this->ins('invoice_items', ['company_id' => $cid, 'invoice_id' => $inv, 'description' => 'Test', 'quantity' => 1, 'unit_price' => $amt]);
        $c = fn (string $ref, string $line, float $basis, float $amt, string $status, string $when) => $this->ins('referrer_commissions', ['company_id' => $cid, 'referrer_id' => $ref, 'invoice_item_id' => $line, 'basis_amount' => $basis, 'rate_type' => 'percent', 'rate' => 10, 'commission_amount' => $amt, 'status' => $status, 'accrued_at' => $this->at($when)]);
        $c($ahmed, $line($inv1, 1200), 1200, 120, 'accrued', '2026-12-10 11:00');
        $c($ahmed, $line($inv3, 300), 300, 30, 'approved', '2026-12-12 11:00');
        $c($bilal, $line($inv2, 450), 450, 45, 'cancelled', '2026-12-11 11:00');
        $payout = $this->ins('commission_payouts', ['company_id' => $cid, 'branch_id' => $a1->id, 'payout_no' => 'PO-1', 'referrer_id' => $bilal, 'period_from' => '2026-12-01', 'period_to' => '2026-12-09', 'total_amount' => 60, 'method' => 'cash', 'status' => 'paid', 'paid_at' => $this->at('2026-12-12 12:00')]);
        $this->ins('referrer_commissions', ['company_id' => $cid, 'referrer_id' => $bilal, 'invoice_item_id' => $line($inv2, 600), 'basis_amount' => 600, 'rate_type' => 'percent', 'rate' => 10, 'commission_amount' => 60, 'status' => 'paid', 'payout_id' => $payout, 'accrued_at' => $this->at('2026-12-11 12:00')]);

        // samples: one rejected (A1), one collected-not-received (A1), one pending (A2)
        $reason = $this->ins('rejection_reasons', ['company_id' => $cid, 'code' => 'HEM', 'name' => 'Hemolyzed', 'requires_recollection' => true]);
        $mk = fn (Branch $br, Order $o, string $barcode, array $x) => $this->asSystem(fn () => $this->ins('samples', ['company_id' => $cid, 'branch_id' => $br->id, 'order_id' => $o->id, 'sample_type_id' => $T['edta']->id, 'barcode' => $barcode] + $x));
        $mk($a1, $o3, 'BC-REJ-1', ['status' => 'rejected', 'rejected_at' => $this->at('2026-12-12 12:00'), 'rejection_reason_id' => $reason, 'rejection_note' => 'Clotted tube']);
        $mk($a1, $o3, 'BC-COL-1', ['status' => 'collected', 'collected_at' => $this->at('2026-12-12 10:30')]);
        $mk($a2, $o6, 'BC-PEN-1', ['status' => 'pending']);

        // stock (A1): gloves low, tubes expiring in 20 days, reagent expired yesterday, saline fine
        $item = fn (string $sku, string $name, int $reorder) => $this->ins('items', ['company_id' => $cid, 'sku' => $sku, 'name' => $name, 'category' => 'consumable', 'reorder_level' => $reorder, 'track_expiry' => true]);
        $batch = fn (string $it, Branch $br, float $qty, ?string $expiry) => $this->ins('stock_batches', ['company_id' => $cid, 'branch_id' => $br->id, 'item_id' => $it, 'batch_no' => 'B-'.Str::random(5), 'quantity_received' => $qty, 'quantity_on_hand' => $qty, 'unit_cost' => 1, 'expiry_date' => $expiry, 'received_at' => $this->at('2026-12-01 09:00')]);
        $batch($item('GLV', 'Gloves M', 50), $a1, 30, '2027-06-30');
        $batch($item('TUB', 'EDTA tubes', 100), $a1, 500, '2027-01-07');
        $batch($item('RGT', 'CBC reagent', 10), $a1, 10, '2026-12-17');
        $batch($item('SAL', 'Saline', 20), $a1, 400, '2028-01-01');

        // ---- company B ---------------------------------------------------------------------------------------------------------------
        [$o7, $i7] = $order($labB, $b['branch'], $pb, 'B1-0001', '2026-12-11 10:00', [[$B['hb'], 300, 0, 120, 'normal', false]]);
        $invB = $this->ins('invoices', ['company_id' => $b['company']->id, 'branch_id' => $b['branch']->id, 'invoice_no' => 'B-INV-1', 'order_id' => $o7->id, 'patient_id' => $pb->id, 'status' => 'paid', 'issued_at' => $this->at('2026-12-11 10:30'), 'subtotal' => 300, 'discount_total' => 0, 'tax_total' => 0, 'amount_paid' => 300]);
        $shiftB = $this->ins('cashier_shifts', ['company_id' => $b['company']->id, 'branch_id' => $b['branch']->id, 'user_id' => $b['owner']->id, 'status' => 'open', 'opened_at' => $this->at('2026-12-11 09:00'), 'opening_cash' => 0]);
        $this->ins('payments', ['company_id' => $b['company']->id, 'branch_id' => $b['branch']->id, 'receipt_no' => 'B-R-1', 'invoice_id' => $invB, 'shift_id' => $shiftB, 'method' => 'cash', 'amount' => 300, 'status' => 'posted', 'received_at' => $this->at('2026-12-11 10:35'), 'received_by' => $b['owner']->id]);

    }

    protected function misDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
    }

    protected function mis(User $user, string $key, array $q = []): TestResponse
    {
        $this->flushSession();

        return $this->actingAs($user)->getJson("/mis/{$key}/data?".http_build_query($q + ['from' => '2026-12-10', 'to' => '2026-12-16']));
    }

    /** @return array<string, mixed> */
    protected function misData(User $user, string $key, array $q = []): array
    {
        return $this->mis($user, $key, $q)->assertOk()->json('data');
    }

    protected function refreshStats(string $companyId, string $from = '2026-12-10', string $to = '2026-12-17'): void
    {
        app(DailyStatsRefresher::class)->refresh($companyId, CarbonImmutable::parse($from), CarbonImmutable::parse($to));
    }
}
