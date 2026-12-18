<?php

namespace Tests\Feature\Insurance;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsInsuranceWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/**
 * The counter: what the patient pays and what the insurer owes, from realistic panel agreements.
 * Lab catalogue: Hemoglobin 300, WBC 250, Glucose 200, Lipid profile 900, "Blood Profile" package 450 (standard prices).
 */
class InsuranceBillingTest extends TestCase
{
    use BuildsAccountingWorld, BuildsInsuranceWorld, BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootInsurance();
        $this->openShift($this->lab);
    }

    private function split(string $orderId): array
    {
        $oc = DB::table('order_coverages')->where('order_id', $orderId)->first();

        return [$oc->billed_total, $oc->insurer_share, $oc->patient_share, $oc->copay_total];
    }

    public function test_percentage_copay_the_insurer_pays_80_percent_and_the_patient_20(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['panel' => ['copay_type' => 'percent', 'copay_value' => 20]]));

        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);

        $this->assertSame(['900.00', '720.00', '180.00', '180.00'], $this->split($r['order']['id']));
        $this->assertSame('720.00', $this->insurerShare($r['invoice']['id']));
        $this->assertSame('180.00', number_format((float) DB::table('invoices')->where('id', $r['invoice']['id'])->value('balance'), 2, '.', ''), 'the counter collects only the patient share');
        $this->assertSame('720.00', $r['insurance']['totals']['insurer']);
        $this->assertSame('180.00', $r['insurance']['totals']['patient']);
    }

    public function test_the_patient_pays_the_copay_at_the_counter_and_the_invoice_is_settled_for_the_patient(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['panel' => ['copay_type' => 'percent', 'copay_value' => 20]]));

        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')], ['payments' => [['method' => 'cash', 'amount' => 180]]]);

        $this->assertSame('paid', DB::table('invoices')->where('id', $r['invoice']['id'])->value('status'), 'nothing more is asked from the patient');
        $this->assertSame('0.00', $this->balance($this->lab, 'ar'), 'patient receivable cleared');
        $this->assertSame('720.00', $this->balance($this->lab, 'ar_insurer'), 'the insurer owes the rest');
        $this->assertSame('180.00', $this->balance($this->lab, 'cash', $this->lab['branch']->id));
        $this->assertLedgerBalanced($this->lab);
    }

    public function test_paying_more_than_the_patient_share_is_refused(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['panel' => ['copay_type' => 'percent', 'copay_value' => 20]]));

        $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'items' => [$this->testItem($this->lab, 'lip')], 'insurance' => ['patient_coverage_id' => $cov], 'payments' => [['method' => 'cash', 'amount' => 900]]])
            ->assertStatus(422);
        $this->assertSame(0, DB::table('orders')->count(), 'nothing half-saved');
    }

    public function test_fixed_copay_per_visit(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['panel' => ['copay_type' => 'fixed', 'copay_value' => 100]]));

        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'hb'), $this->testItem($this->lab, 'glu')]);

        $this->assertSame(['500.00', '400.00', '100.00', '100.00'], $this->split($r['order']['id']));
    }

    public function test_a_fixed_copay_larger_than_the_bill_is_capped_at_the_bill(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['panel' => ['copay_type' => 'fixed', 'copay_value' => 500]]));

        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'glu')]);

        $this->assertSame(['200.00', '0.00', '200.00', '200.00'], $this->split($r['order']['id']));
        $this->assertSame(0, DB::table('claims')->count(), 'no claim for nothing');
    }

    public function test_percentage_copay_with_a_cap(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['panel' => ['copay_type' => 'percent', 'copay_value' => 50, 'copay_cap' => 150]]));

        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);

        $this->assertSame(['900.00', '750.00', '150.00', '150.00'], $this->split($r['order']['id']));
    }

    public function test_member_copay_overrides_plan_and_panel(): void
    {
        $patient = $this->patient($this->lab);
        $panel = $this->panel($this->lab, ['panel' => ['copay_type' => 'percent', 'copay_value' => 20], 'plan' => ['copay_type' => 'percent', 'copay_value' => 10]]);
        $cov = $this->coverage($this->lab, $patient, $panel, ['copay_type' => 'none', 'copay_value' => 0]);

        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);

        $this->assertSame(['900.00', '900.00', '0.00', '0.00'], $this->split($r['order']['id']), 'a member with no copay pays nothing');
    }

    public function test_the_plan_copay_overrides_the_panel_copay(): void
    {
        $patient = $this->patient($this->lab);
        $panel = $this->panel($this->lab, ['panel' => ['copay_type' => 'percent', 'copay_value' => 20], 'plan' => ['copay_type' => 'percent', 'copay_value' => 10]]);

        $r = $this->insuredOrder($this->lab, $patient, $this->coverage($this->lab, $patient, $panel), [$this->testItem($this->lab, 'lip')]);

        $this->assertSame(['900.00', '810.00', '90.00', '90.00'], $this->split($r['order']['id']));
    }

    public function test_percent_off_contract_price_is_used_for_billing_and_the_standard_price_is_kept(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['panel' => ['discount_percent' => 10]]));

        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);

        $this->assertSame('810.00', DB::table('invoices')->where('id', $r['invoice']['id'])->value('subtotal'));
        $line = DB::table('order_coverage_lines')->first();
        $this->assertSame(['900.00', '810.00'], [$line->standard_price, $line->contract_price]);
        $this->assertSame('percent_off', DB::table('order_coverages')->value('price_basis'));
        $this->assertSame('810.00', number_format((float) DB::table('order_items')->where('order_id', $r['order']['id'])->whereNull('parent_item_id')->value('net_price'), 2, '.', ''));
    }

    public function test_the_panel_contract_price_list_beats_the_standard_price(): void
    {
        $patient = $this->patient($this->lab);
        $list = $this->ins('price_lists', ['company_id' => $this->lab['company']->id, 'name' => 'Panel contract list']);
        $this->ins('price_list_items', ['company_id' => $this->lab['company']->id, 'price_list_id' => $list, 'test_id' => $this->lab['hb']->id, 'price' => 250]);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['panel' => ['price_list_id' => $list, 'discount_percent' => 10]]));

        // HB is on the contract list (250); Glucose is not, so the panel's 10 % off the standard 200 applies
        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'hb'), $this->testItem($this->lab, 'glu')]);

        $this->assertSame('430.00', DB::table('invoices')->where('id', $r['invoice']['id'])->value('subtotal'));
        $this->assertSame('panel_list', DB::table('order_coverages')->value('price_basis'));
    }

    public function test_a_per_test_contract_price_rule_wins_over_the_list(): void
    {
        $patient = $this->patient($this->lab);
        $panel = $this->panel($this->lab, ['panel' => ['discount_percent' => 10]]);
        $this->ins('panel_test_rules', ['company_id' => $this->lab['company']->id, 'panel_id' => $panel['panel'], 'test_id' => $this->lab['lip']->id, 'coverage' => 'covered', 'contract_price' => 600]);

        $r = $this->insuredOrder($this->lab, $patient, $this->coverage($this->lab, $patient, $panel), [$this->testItem($this->lab, 'lip')]);

        $this->assertSame('600.00', DB::table('invoices')->where('id', $r['invoice']['id'])->value('subtotal'));
    }

    public function test_an_excluded_test_is_paid_by_the_patient_and_never_claimed(): void
    {
        $patient = $this->patient($this->lab);
        $panel = $this->panel($this->lab, ['panel' => ['copay_type' => 'percent', 'copay_value' => 20]]);
        $this->ins('panel_test_rules', ['company_id' => $this->lab['company']->id, 'panel_id' => $panel['panel'], 'test_id' => $this->lab['glu']->id, 'coverage' => 'excluded']);

        $r = $this->insuredOrder($this->lab, $patient, $this->coverage($this->lab, $patient, $panel), [$this->testItem($this->lab, 'hb'), $this->testItem($this->lab, 'glu')]);

        // HB 300 covered: copay 60, insurer 240. GLU 200 excluded: patient 200
        $this->assertSame(['500.00', '240.00', '260.00', '60.00'], $this->split($r['order']['id']));
        $lines = collect($r['insurance']['lines'])->keyBy('name');
        $this->assertFalse($lines['Glucose Fasting']['covered']);
        $this->assertSame('panel_rule', $lines['Glucose Fasting']['exclusion']);
        $this->assertSame(1, DB::table('claim_lines')->count(), 'only the covered test is claimed');
    }

    public function test_a_whole_department_can_be_excluded(): void
    {
        $patient = $this->patient($this->lab);
        $panel = $this->panel($this->lab);
        $this->ins('panel_test_rules', ['company_id' => $this->lab['company']->id, 'panel_id' => $panel['panel'], 'department_id' => $this->lab['bio']->id, 'coverage' => 'excluded']);

        $r = $this->insuredOrder($this->lab, $patient, $this->coverage($this->lab, $patient, $panel), [$this->testItem($this->lab, 'hb'), $this->testItem($this->lab, 'glu'), $this->testItem($this->lab, 'lip')]);

        $this->assertSame(['1400.00', '300.00', '1100.00', '0.00'], $this->split($r['order']['id']), 'only haematology is covered');
    }

    public function test_annual_limit_exhausted_the_patient_pays_the_part_above_it(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['plan' => ['annual_limit' => 1000]]));

        $first = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);   // 900 of 1000 used
        $this->assertSame(['900.00', '900.00', '0.00', '0.00'], $this->split($first['order']['id']));

        $second = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'hb'), $this->testItem($this->lab, 'glu')]);   // 500, only 100 left
        $this->assertSame(['500.00', '100.00', '400.00', '0.00'], $this->split($second['order']['id']));
        $this->assertSame('400.00', $second['insurance']['totals']['patient']);
        $this->assertContains('limit_reached', array_column($second['insurance']['warnings'], 'code'));

        $third = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'wbc')]);   // nothing left
        $this->assertSame(['250.00', '0.00', '250.00', '0.00'], $this->split($third['order']['id']));
        $this->assertContains('limit_exhausted', array_column($third['insurance']['warnings'], 'code'));
    }

    public function test_the_member_limit_override_beats_the_plan_limit(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['plan' => ['annual_limit' => 100000]]), ['annual_limit' => 300]);

        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);

        $this->assertSame(['900.00', '300.00', '600.00', '0.00'], $this->split($r['order']['id']));
    }

    public function test_a_family_floater_limit_is_shared_by_the_members_of_the_policy(): void
    {
        $holder = $this->patient($this->lab);
        $child = $this->patient($this->lab);
        $panel = $this->panel($this->lab, ['policy' => ['family_limit' => 1000]]);
        $holderCov = $this->coverage($this->lab, $holder, $panel);
        $childCov = $this->coverage($this->lab, $child, $panel, ['relationship' => 'child']);

        $this->insuredOrder($this->lab, $holder, $holderCov, [$this->testItem($this->lab, 'lip')]);   // 900 used by the holder
        $r = $this->insuredOrder($this->lab, $child, $childCov, [$this->testItem($this->lab, 'hb')]);    // only 100 left for the whole family

        $this->assertSame(['300.00', '100.00', '200.00', '0.00'], $this->split($r['order']['id']));
    }

    public function test_a_per_visit_limit_applies_to_each_order(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['plan' => ['per_visit_limit' => 500]]));

        $a = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);
        $b = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);

        $this->assertSame(['900.00', '500.00', '400.00', '0.00'], $this->split($a['order']['id']));
        $this->assertSame(['900.00', '500.00', '400.00', '0.00'], $this->split($b['order']['id']));
    }

    public function test_the_shares_always_add_up_to_the_paisa_across_the_lines(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['panel' => ['copay_type' => 'percent', 'copay_value' => 33.33, 'discount_percent' => 7.5]]));

        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'hb'), $this->testItem($this->lab, 'wbc'), $this->testItem($this->lab, 'glu'), $this->testItem($this->lab, 'lip')]);

        $sum = DB::table('order_coverage_lines')->selectRaw('SUM(insurer_amount) AS i, SUM(patient_amount) AS p, SUM(contract_price) AS c')->first();
        $this->assertSame((float) $sum->c, (float) $sum->i + (float) $sum->p);
        $this->assertSame((float) DB::table('order_coverages')->value('insurer_share'), (float) $sum->i);
        $this->assertSame((float) DB::table('claims')->value('billed_amount'), (float) $sum->i);
        $this->assertSame((float) DB::table('claim_lines')->sum('billed_amount'), (float) $sum->i);
        $this->assertLedgerBalanced($this->lab);
    }

    public function test_a_package_is_priced_and_claimed_as_one_line(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['panel' => ['copay_type' => 'percent', 'copay_value' => 10]]));

        $r = $this->insuredOrder($this->lab, $patient, $cov, [['type' => 'package', 'id' => $this->lab['pkg']->id]]);

        $this->assertSame(['450.00', '405.00', '45.00', '45.00'], $this->split($r['order']['id']));
        $this->assertSame(1, DB::table('claim_lines')->count());
    }

    // ---- refusals

    public function test_an_expired_coverage_is_refused(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab), ['valid_from' => now()->subYear()->toDateString(), 'valid_to' => now()->subDay()->toDateString()]);

        $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'items' => [$this->testItem($this->lab, 'hb')], 'insurance' => ['patient_coverage_id' => $cov]])
            ->assertStatus(422)->assertJsonPath('reason', 'coverage_expired');
    }

    public function test_a_coverage_that_has_not_started_is_refused(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab), ['valid_from' => now()->addDays(5)->toDateString(), 'valid_to' => now()->addYear()->toDateString()]);

        $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'items' => [$this->testItem($this->lab, 'hb')], 'insurance' => ['patient_coverage_id' => $cov]])
            ->assertStatus(422)->assertJsonPath('reason', 'coverage_not_started');
    }

    public function test_a_suspended_member_is_refused(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab), ['status' => 'suspended']);

        $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'items' => [$this->testItem($this->lab, 'hb')], 'insurance' => ['patient_coverage_id' => $cov]])
            ->assertStatus(422)->assertJsonPath('reason', 'coverage_inactive');
    }

    public function test_a_coverage_of_another_patient_is_refused(): void
    {
        $holder = $this->patient($this->lab);
        $other = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $holder, $this->panel($this->lab));

        $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $other->id, 'items' => [$this->testItem($this->lab, 'hb')], 'insurance' => ['patient_coverage_id' => $cov]])
            ->assertStatus(422)->assertJsonPath('reason', 'patient_mismatch');
    }

    public function test_a_panel_agreement_that_ended_is_refused(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['panel' => ['effective_from' => now()->subYear()->toDateString(), 'effective_to' => now()->subDays(2)->toDateString()]]));

        $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'items' => [$this->testItem($this->lab, 'hb')], 'insurance' => ['patient_coverage_id' => $cov]])
            ->assertStatus(422)->assertJsonPath('reason', 'panel_not_effective');
    }

    public function test_discounts_coupons_and_corporate_accounts_cannot_be_mixed_with_insurance(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab));
        $base = ['patient_id' => $patient->id, 'items' => [$this->testItem($this->lab, 'hb')], 'insurance' => ['patient_coverage_id' => $cov]];
        $this->grant($this->lab['reception'], 'discounts.apply');

        $this->as($this->lab['reception'])->postJson('/lab/orders', $base + ['discount' => ['mode' => 'percent', 'value' => 5, 'reason' => 'regular']])->assertStatus(422)->assertJsonPath('reason', 'insurance_discount');
        $this->as($this->lab['reception'])->postJson('/lab/orders', $base + ['coupon_code' => 'ABC'])->assertStatus(422)->assertJsonPath('reason', 'insurance_discount');
        $corp = $this->asSystem(fn () => $this->ins('corporate_clients', ['company_id' => $this->lab['company']->id, 'code' => 'ACME', 'name' => 'Acme', 'credit_limit' => 100000, 'payment_terms_days' => 30]));
        $this->as($this->lab['reception'])->postJson('/lab/orders', $base + ['corporate_client_id' => $corp])->assertStatus(422)->assertJsonPath('reason', 'insurance_corporate');
        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_a_user_without_insurance_permission_cannot_bill_insurance(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab));

        $this->as($this->lab['tech'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'items' => [$this->testItem($this->lab, 'hb')], 'insurance' => ['patient_coverage_id' => $cov]])->assertForbidden();
    }

    public function test_an_ordinary_order_is_not_touched_by_the_module(): void
    {
        $patient = $this->patient($this->lab);
        $o = $this->placeOrder($this->lab, ['patient_id' => $patient->id, 'items' => [$this->testItem($this->lab, 'hb')], 'payments' => [['method' => 'cash', 'amount' => 300]]]);

        $this->assertSame('300.00', number_format((float) DB::table('invoices')->where('id', $o['invoice']['id'])->value('subtotal'), 2, '.', ''));
        $this->assertSame('0.00', $this->insurerShare($o['invoice']['id']));
        $this->assertSame(0, DB::table('claims')->count());
        $this->assertSame('0.00', $this->balance($this->lab, 'ar_insurer'));
    }

    // ---- the quote the counter shows before saving

    public function test_the_quote_shows_covered_and_not_covered_tests_copay_and_writes_nothing(): void
    {
        $patient = $this->patient($this->lab);
        $panel = $this->panel($this->lab, ['panel' => ['copay_type' => 'percent', 'copay_value' => 20]]);
        $this->ins('panel_test_rules', ['company_id' => $this->lab['company']->id, 'panel_id' => $panel['panel'], 'test_id' => $this->lab['glu']->id, 'coverage' => 'excluded']);
        $cov = $this->coverage($this->lab, $patient, $panel);

        $q = $this->as($this->lab['reception'])->postJson('/lab/orders/quote', ['patient_id' => $patient->id, 'items' => [$this->testItem($this->lab, 'hb'), $this->testItem($this->lab, 'glu')], 'insurance' => ['patient_coverage_id' => $cov]])
            ->assertOk()->json('data');

        $this->assertSame('500.00', $q['total']);
        $this->assertSame('260.00', $q['patient_total']);
        $this->assertSame('240.00', $q['insurance']['totals']['insurer']);
        $this->assertSame([true, false], array_column($q['insurance']['lines'], 'covered'));
        $this->assertContains('not_covered', array_column($q['insurance']['warnings'], 'code'));
        $this->assertContains('not_verified', array_column($q['insurance']['warnings'], 'code'));
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('order_coverages')->count());
    }

    // ---- cancel / change

    public function test_cancelling_the_order_reverses_the_insurer_share_and_cancels_the_claim(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['panel' => ['copay_type' => 'percent', 'copay_value' => 20]]));
        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);
        $this->assertSame('720.00', $this->balance($this->lab, 'ar_insurer'));

        $this->as($this->lab['manager'])->postJson("/lab/orders/{$r['order']['id']}/cancel", ['reason' => 'patient left'])->assertOk();

        $this->assertSame('0.00', $this->balance($this->lab, 'ar_insurer'));
        $this->assertSame('0.00', $this->balance($this->lab, 'ar'));
        $this->assertSame('cancelled', DB::table('claims')->value('status'));
        $this->assertSame('cancelled', DB::table('order_coverages')->value('status'));
        $this->assertSame('0.00', $this->balance($this->lab, 'revenue', null, $this->lab['bio']->id));
        $this->assertLedgerBalanced($this->lab);
    }

    public function test_cancelling_one_test_resplits_the_order_and_the_draft_claim(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['panel' => ['copay_type' => 'percent', 'copay_value' => 20]]));
        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'hb'), $this->testItem($this->lab, 'lip')]);   // 1200: insurer 960, patient 240
        $this->assertSame('960.00', $this->insurerShare($r['invoice']['id']));

        $lipItem = DB::table('order_items')->where('order_id', $r['order']['id'])->where('test_id', $this->lab['lip']->id)->value('id');
        $this->as($this->lab['manager'])->postJson("/lab/orders/{$r['order']['id']}/items/{$lipItem}/cancel", ['reason' => 'doctor changed mind'])->assertOk();

        $this->assertSame('240.00', $this->insurerShare($r['invoice']['id']));
        $this->assertSame(['300.00', '240.00', '60.00', '60.00'], $this->split($r['order']['id']));
        $this->assertSame('240.00', DB::table('claims')->value('billed_amount'));
        $this->assertSame(1, DB::table('claim_lines')->count());
        $this->assertSame('240.00', $this->balance($this->lab, 'ar_insurer'));
        $this->assertLedgerBalanced($this->lab);
    }

    public function test_adding_a_test_to_an_insured_order_uses_the_contract_price_and_resplits(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab, ['panel' => ['discount_percent' => 10, 'copay_type' => 'percent', 'copay_value' => 20]]));
        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'hb')]);   // 270: insurer 216, patient 54

        $this->as($this->lab['reception'])->putJson("/lab/orders/{$r['order']['id']}", ['items' => [$this->testItem($this->lab, 'glu')]])->assertOk();   // glu 200 - 10 % = 180

        $this->assertSame(['450.00', '360.00', '90.00', '90.00'], $this->split($r['order']['id']));
        $this->assertSame('360.00', $this->balance($this->lab, 'ar_insurer'));
        $this->assertSame(2, DB::table('claim_lines')->count());
        $this->assertLedgerBalanced($this->lab);
    }

    public function test_a_claim_already_sent_to_the_insurer_locks_the_order_lines(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab));
        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'hb'), $this->testItem($this->lab, 'glu')]);
        DB::table('claims')->update(['status' => 'submitted', 'submitted_at' => now()]);

        $item = DB::table('order_items')->where('order_id', $r['order']['id'])->where('test_id', $this->lab['glu']->id)->value('id');
        $this->as($this->lab['manager'])->postJson("/lab/orders/{$r['order']['id']}/items/{$item}/cancel", ['reason' => 'entered twice'])->assertStatus(409)->assertJsonPath('reason', 'claim_locked');
        $this->assertSame('500.00', $this->insurerShare($r['invoice']['id']));
    }

    public function test_cancelling_an_order_with_a_claim_that_was_paid_is_refused(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab));
        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'hb')]);
        DB::table('claims')->update(['status' => 'submitted', 'submitted_at' => now()]);
        DB::table('claims')->update(['paid_amount' => 100]);

        $this->as($this->lab['manager'])->postJson("/lab/orders/{$r['order']['id']}/cancel", ['reason' => 'entered twice'])->assertStatus(409)->assertJsonPath('reason', 'claim_paid');
        $this->assertNotSame('cancelled', DB::table('orders')->value('status'));
    }

    public function test_cancelling_an_order_whose_claim_is_with_the_insurer_but_unpaid_withdraws_the_claim(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel($this->lab));
        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'hb')]);
        DB::table('claims')->update(['status' => 'submitted', 'submitted_at' => now()]);

        $this->as($this->lab['manager'])->postJson("/lab/orders/{$r['order']['id']}/cancel", ['reason' => 'duplicate registration'])->assertOk();

        $this->assertSame('cancelled', DB::table('claims')->value('status'));
        $this->assertSame('order_cancelled', DB::table('claim_events')->where('to_status', 'cancelled')->value('event'));
        $this->assertSame('0.00', $this->balance($this->lab, 'ar_insurer'));
    }
}
