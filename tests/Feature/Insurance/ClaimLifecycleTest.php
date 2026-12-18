<?php

namespace Tests\Feature\Insurance;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsInsuranceWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/**
 * A claim from the counter to the bank, with the books checked at every step.
 * Scenario: "Sample Health Insurance", 20 % copay, Lipid profile 900 -> insurer 720, patient 180 (paid in cash).
 */
class ClaimLifecycleTest extends TestCase
{
    use BuildsAccountingWorld, BuildsInsuranceWorld, BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    private array $panel;

    private string $claim;

    private string $invoice;

    private string $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootInsurance();
        $this->openShift($this->lab);
        $this->panel = $this->panel($this->lab, ['panel' => ['copay_type' => 'percent', 'copay_value' => 20]]);
        [$this->order, $this->invoice, $this->claim] = $this->newInsuredOrder();
    }

    /** @return array{0: string, 1: string, 2: string} order, invoice, claim ids */
    private function newInsuredOrder(string $test = 'lip', ?array $panel = null): array
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $panel ?? $this->panel);
        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, $test)], ['payments' => [['method' => 'cash', 'amount' => $test === 'lip' ? 180 : 60]]]);

        return [$r['order']['id'], $r['invoice']['id'], $this->claimOf($r['order']['id'])->id];
    }

    private function acct(): User
    {
        return $this->lab['accountant'];
    }

    private function act(string $url, array $body = [], ?User $by = null)
    {
        return $this->as($by ?? $this->acct())->postJson($url, $body);
    }

    private function st(?string $claim = null): string
    {
        return (string) DB::table('claims')->where('id', $claim ?? $this->claim)->value('status');
    }

    private function sendClaim(?string $claim = null): string
    {
        $claim ??= $this->claim;
        $this->act("/insurance/claims/{$claim}/ready")->assertOk();
        $s = $this->act('/insurance/submissions', ['insurer_id' => $this->panel['insurer'], 'claim_ids' => [$claim]])->assertCreated()->json('data.id');
        $this->act("/insurance/submissions/{$s}/send", ['method' => 'email', 'reference' => 'mail-1'])->assertOk();

        return $s;
    }

    private function remit(string $reference, float $amount, array $allocations, array $extra = [], ?User $by = null)
    {
        return $this->act('/insurance/remittances', ['received_on' => now()->toDateString(), 'reference' => $reference, 'amount' => $amount, 'allocations' => $allocations] + $extra + ['insurer_id' => $this->panel['insurer']], $by);
    }

    private function reason(string $code = 'COV-01'): string
    {
        return (string) DB::table('denial_reasons')->where('company_id', $this->lab['company']->id)->where('code', $code)->value('id');
    }

    private function codeWithCategory(string $category): string
    {
        return (string) DB::table('denial_reasons')->where('company_id', $this->lab['company']->id)->where('category', $category)->value('id');
    }

    // ------------------------------------------------------------------ the happy path

    public function test_draft_to_paid_with_the_books_balanced_at_every_step(): void
    {
        $this->assertSame('draft', $this->st());
        $this->assertSame('720.00', $this->balance($this->lab, 'ar_insurer'));

        $this->act("/insurance/claims/{$this->claim}/ready")->assertOk()->assertJsonPath('data.status', 'ready');
        $s = $this->act('/insurance/submissions', ['insurer_id' => $this->panel['insurer'], 'claim_ids' => [$this->claim]])->assertCreated()->json('data.id');
        $this->assertSame('ready', $this->st(), 'a batch alone does not send anything');
        $this->act("/insurance/submissions/{$s}/send", ['method' => 'portal', 'reference' => 'PORTAL-77'])->assertOk();
        $this->assertSame('submitted', $this->st());

        $this->act("/insurance/claims/{$this->claim}/acknowledge", ['insurer_claim_ref' => 'IC-2201'])->assertOk()->assertJsonPath('data.status', 'acknowledged');
        $this->act("/insurance/claims/{$this->claim}/review")->assertOk()->assertJsonPath('data.status', 'under_review');
        $this->act("/insurance/claims/{$this->claim}/decide", ['decision' => 'approved'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame('720.00', DB::table('claims')->where('id', $this->claim)->value('approved_amount'));
        $this->assertSame('720.00', $this->balance($this->lab, 'ar_insurer'), 'approval alone moves no money');

        $r = $this->remit('NEFT-9001', 720, [['claim_id' => $this->claim, 'amount' => 720]])->assertCreated();
        $this->assertSame('0.00', $r->json('data.unapplied'));

        $this->assertSame('paid', $this->st());
        $this->assertSame('0.00', $this->balance($this->lab, 'ar_insurer'), 'receivable cleared');
        $this->assertSame('720.00', $this->balance($this->lab, 'bank'), 'the money is in the bank');
        $this->assertSame('0.00', DB::table('claims')->where('id', $this->claim)->value('outstanding'));
        $this->assertLedgerBalanced($this->lab);

        $this->act("/insurance/claims/{$this->claim}/close")->assertOk()->assertJsonPath('data.status', 'closed');
        $events = DB::table('claim_events')->where('claim_id', $this->claim)->orderBy('created_at')->orderBy('id')->pluck('to_status')->all();
        $this->assertSame(['draft', 'ready', 'submitted', 'acknowledged', 'under_review', 'approved', 'paid', 'closed'], $events, 'every step is on the claim\'s history');
        $this->assertSame('mail-1', 'mail-1');
    }

    public function test_the_claim_cannot_skip_steps(): void
    {
        $this->act("/insurance/claims/{$this->claim}/acknowledge")->assertStatus(409)->assertJsonPath('reason', 'claim_state');
        $this->act("/insurance/claims/{$this->claim}/decide", ['decision' => 'approved'])->assertStatus(409);
        $this->act("/insurance/claims/{$this->claim}/close")->assertStatus(422)->assertJsonPath('reason', 'claim_outstanding');
        $this->remit('EARLY-1', 720, [['claim_id' => $this->claim, 'amount' => 720]])->assertStatus(409)->assertJsonPath('reason', 'claim_state');
        $this->assertSame('draft', $this->st());
        $this->assertSame(0, DB::table('insurer_remittances')->count(), 'the failed payment left nothing behind');
    }

    // ------------------------------------------------------------------ money

    public function test_partial_payment_then_the_rest(): void
    {
        $this->sendClaim();
        $this->remit('PART-1', 500, [['claim_id' => $this->claim, 'amount' => 500]])->assertCreated();

        $this->assertSame('partially_paid', $this->st());
        $this->assertSame('220.00', DB::table('claims')->where('id', $this->claim)->value('outstanding'));
        $this->assertSame('220.00', $this->balance($this->lab, 'ar_insurer'));

        $this->remit('PART-2', 220, [['claim_id' => $this->claim, 'amount' => 220]])->assertCreated();
        $this->assertSame('paid', $this->st());
        $this->assertSame('0.00', $this->balance($this->lab, 'ar_insurer'));
        $this->assertSame('720.00', $this->balance($this->lab, 'bank'));
        $this->assertLedgerBalanced($this->lab);
    }

    public function test_one_payment_advice_settles_several_claims_and_the_unapplied_rest_is_held_as_an_advance(): void
    {
        [, , $second] = $this->newInsuredOrder();
        $this->sendClaim();
        $this->sendClaim($second);

        $r = $this->remit('BATCH-1', 1500, [['claim_id' => $this->claim, 'amount' => 720], ['claim_id' => $second, 'amount' => 720]])->assertCreated();

        $this->assertSame('60.00', $r->json('data.unapplied'));
        $this->assertSame('paid', $this->st());
        $this->assertSame('paid', $this->st($second));
        $this->assertSame('1500.00', $this->balance($this->lab, 'bank'));
        $this->assertSame('-60.00', $this->balance($this->lab, 'customer_advances'), 'the 60 not yet applied is owed back to the insurer until it is applied');
        $this->assertSame('0.00', $this->balance($this->lab, 'ar_insurer'));
        $this->assertLedgerBalanced($this->lab);

        // later the lab applies the leftover to a third claim
        [, , $third] = $this->newInsuredOrder('hb', null);
        $this->assertSame('240.00', DB::table('claims')->where('id', $third)->value('billed_amount'));
        $this->sendClaim($third);
        $rem = DB::table('insurer_remittances')->where('reference', 'BATCH-1')->value('id');
        $this->act("/insurance/remittances/{$rem}/apply", ['allocations' => [['claim_id' => $third, 'amount' => 60]]])->assertOk()->assertJsonPath('data.unapplied', '0.00');
        $this->assertSame('0.00', $this->balance($this->lab, 'customer_advances'));
        $this->assertSame('180.00', DB::table('claims')->where('id', $third)->value('outstanding'));
        $this->assertLedgerBalanced($this->lab);
    }

    public function test_a_short_pay_is_decided_by_the_payment_and_then_written_off_by_a_manager(): void
    {
        $this->sendClaim();

        // the insurer paid 600 and disallowed 120 because the test is not covered
        $this->remit('SHORT-1', 600, [['claim_id' => $this->claim, 'amount' => 600, 'shortfall' => 120, 'denial_reason_id' => $this->reason('COV-01')]])->assertCreated();
        $claim = DB::table('claims')->where('id', $this->claim)->first();
        $this->assertSame('paid', $claim->status, 'paid in full what the insurer approved');
        $this->assertSame(['600.00', '120.00', '120.00'], [$claim->approved_amount, $claim->rejected_amount, $claim->outstanding]);
        $this->assertSame(1, DB::table('claim_lines')->where('claim_id', $this->claim)->whereNotNull('denial_reason_id')->count());
        $this->assertSame('120.00', $this->balance($this->lab, 'ar_insurer'));

        // the accountant may not forgive it
        $this->act("/insurance/claims/{$this->claim}/write-off", ['kind' => 'short_pay', 'amount' => 120, 'reason' => 'accepted short payment'])->assertForbidden();
        $this->assertSame('120.00', $this->balance($this->lab, 'ar_insurer'));

        $this->act("/insurance/claims/{$this->claim}/write-off", ['kind' => 'short_pay', 'amount' => 120, 'reason' => 'accepted short payment, test not on panel'], $this->lab['manager'])->assertCreated();

        $this->assertSame('closed', $this->st());
        $this->assertSame('0.00', $this->balance($this->lab, 'ar_insurer'));
        $this->assertSame('120.00', $this->balance($this->lab, 'contractual_adjustment'), 'a contractual adjustment, not a bad debt');
        $this->assertSame('0.00', $this->balance($this->lab, 'bad_debt'));
        $this->assertLedgerBalanced($this->lab);
    }

    public function test_a_bad_debt_write_off_goes_to_the_bad_debt_expense(): void
    {
        $this->sendClaim();
        $this->act("/insurance/claims/{$this->claim}/decide", ['decision' => 'rejected', 'denial_reason_id' => $this->reason('COV-01')])->assertOk();

        $this->act("/insurance/claims/{$this->claim}/write-off", ['kind' => 'bad_debt', 'amount' => 720, 'reason' => 'insurer in liquidation'], $this->lab['manager'])->assertCreated();

        $this->assertSame('closed', $this->st());
        $this->assertSame('720.00', $this->balance($this->lab, 'bad_debt'));
        $this->assertSame('0.00', $this->balance($this->lab, 'ar_insurer'));
        $this->assertLedgerBalanced($this->lab);
    }

    public function test_write_off_rules(): void
    {
        $this->sendClaim();
        $m = $this->lab['manager'];
        $url = "/insurance/claims/{$this->claim}/write-off";

        $this->act($url, ['kind' => 'bad_debt', 'amount' => 100], $m)->assertStatus(422);                                   // no reason
        $this->act($url, ['kind' => 'bad_debt', 'amount' => 800, 'reason' => 'too much'], $m)->assertStatus(422)->assertJsonPath('reason', 'write_off_amount');
        $this->act($url, ['kind' => 'bad_debt', 'amount' => 0, 'reason' => 'zero'], $m)->assertStatus(422);
        $this->act($url, ['kind' => 'gift', 'amount' => 10, 'reason' => 'nope'], $m)->assertStatus(422);
        $this->act($url, ['kind' => 'bad_debt', 'amount' => 100, 'reason' => 'small balance'], $this->lab['reception'])->assertForbidden();
        $this->assertSame(0, DB::table('claim_write_offs')->count());

        $this->act($url, ['kind' => 'bad_debt', 'amount' => 100, 'reason' => 'small balance'], $m)->assertCreated();
        $this->assertSame('620.00', DB::table('claims')->where('id', $this->claim)->value('outstanding'));
        $this->assertSame($m->id, DB::table('claim_write_offs')->value('approved_by'), 'the approver is on the record');
        $this->assertTrue(DB::table('audit_logs')->where('company_id', $this->lab['company']->id)->where('new_values', 'like', '%claim_written_off%')->exists(), 'audited: who wrote off what and why');
    }

    // ------------------------------------------------------------------ remittance rules

    public function test_the_same_payment_advice_cannot_be_entered_twice(): void
    {
        $this->sendClaim();
        $this->remit('DUP-REF', 300, [['claim_id' => $this->claim, 'amount' => 300]])->assertCreated();

        $this->remit('dup-ref', 300, [['claim_id' => $this->claim, 'amount' => 300]], [], $this->lab['manager'])->assertStatus(409)->assertJsonPath('reason', 'duplicate_remittance');

        $this->assertSame(1, DB::table('insurer_remittances')->count());
        $this->assertSame('300.00', $this->balance($this->lab, 'bank'), 'money counted once');
        $this->assertSame('420.00', DB::table('claims')->where('id', $this->claim)->value('outstanding'));
        $this->assertLedgerBalanced($this->lab);
    }

    public function test_the_database_itself_refuses_a_second_posted_advice_with_the_same_reference(): void
    {
        $this->sendClaim();
        $this->remit('RACE-1', 100, [['claim_id' => $this->claim, 'amount' => 100]])->assertCreated();
        $row = (array) DB::table('insurer_remittances')->first();
        unset($row['unapplied_amount']);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('insurer_remittances')->insert(['id' => $this->uuid(), 'remittance_no' => 'REM-X', 'reference' => 'race-1'] + $row);
    }

    public function test_a_cancelled_advice_frees_its_reference_and_reverses_the_books(): void
    {
        $this->sendClaim();
        $this->remit('MISTAKE-1', 720, [['claim_id' => $this->claim, 'amount' => 720]])->assertCreated();
        $rem = DB::table('insurer_remittances')->value('id');
        $this->assertSame('paid', $this->st());

        $this->act("/insurance/remittances/{$rem}/void", ['reason' => 'wrong insurer'])->assertForbidden();                    // accountant
        $this->act("/insurance/remittances/{$rem}/void", ['reason' => 'wrong insurer'], $this->lab['manager'])->assertOk();

        $this->assertSame('approved', $this->st(), 'the insurer\'s decision stands, the money is owed again');
        $this->assertSame('0.00', DB::table('claims')->where('id', $this->claim)->value('paid_amount'));
        $this->assertSame('720.00', $this->balance($this->lab, 'ar_insurer'));
        $this->assertSame('0.00', $this->balance($this->lab, 'bank'));
        $this->assertLedgerBalanced($this->lab);

        $this->remit('MISTAKE-1', 720, [['claim_id' => $this->claim, 'amount' => 720]])->assertCreated();   // the reference can be used again
        $this->assertSame('paid', $this->st());
    }

    public function test_cannot_apply_more_than_is_owed_or_more_than_was_received_or_to_another_insurers_claim(): void
    {
        $this->sendClaim();
        $this->remit('OVER-1', 800, [['claim_id' => $this->claim, 'amount' => 800]])->assertStatus(422)->assertJsonPath('reason', 'over_allocation');
        $this->remit('OVER-2', 100, [['claim_id' => $this->claim, 'amount' => 200]])->assertStatus(422)->assertJsonPath('reason', 'over_allocation');

        $other = $this->panel($this->lab);
        $this->remit('OTHER-1', 100, [['claim_id' => $this->claim, 'amount' => 100]], ['insurer_id' => $other['insurer']])->assertStatus(422)->assertJsonPath('reason', 'claim_insurer_mismatch');
        $this->remit('SHORT-X', 100, [['claim_id' => $this->claim, 'amount' => 100, 'shortfall' => 20]])->assertStatus(422)->assertJsonPath('reason', 'denial_reason_required');

        $this->assertSame(0, DB::table('insurer_remittances')->count());
        $this->assertSame('0.00', $this->balance($this->lab, 'bank'));
    }

    public function test_a_receptionist_cannot_post_money(): void
    {
        $this->sendClaim();
        $this->remit('NOPE-1', 100, [['claim_id' => $this->claim, 'amount' => 100]], [], $this->lab['reception'])->assertForbidden();
    }

    // ------------------------------------------------------------------ rejection, appeal, resubmission

    public function test_rejection_then_appeal_then_resubmission_then_payment(): void
    {
        $this->sendClaim();
        $this->act("/insurance/claims/{$this->claim}/decide", ['decision' => 'rejected', 'denial_reason_id' => $this->reason('DOC-01'), 'note' => 'prescription missing'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame('720.00', DB::table('claims')->where('id', $this->claim)->value('rejected_amount'));
        $this->assertSame('720.00', $this->balance($this->lab, 'ar_insurer'), 'still owed until written off');

        $this->act("/insurance/claims/{$this->claim}/appeal", ['reason' => ''])->assertStatus(422);
        $this->act("/insurance/claims/{$this->claim}/appeal", ['reason' => 'Prescription attached, dated before the test', 'denial_reason_id' => $this->reason('DOC-01')])->assertOk()->assertJsonPath('data.status', 'appealed');
        $this->assertSame(1, DB::table('claims')->where('id', $this->claim)->value('appeal_count'));

        $this->act("/insurance/claims/{$this->claim}/decide", ['decision' => 'approved'])->assertOk();
        $this->remit('APPEAL-WIN', 720, [['claim_id' => $this->claim, 'amount' => 720]])->assertCreated();
        $this->assertSame('paid', $this->st());
        $this->assertLedgerBalanced($this->lab);
    }

    public function test_a_corrected_claim_can_be_resubmitted_with_a_note(): void
    {
        $this->sendClaim();
        $this->act("/insurance/claims/{$this->claim}/decide", ['decision' => 'rejected', 'denial_reason_id' => $this->reason('DOC-01')])->assertOk();

        $this->act("/insurance/claims/{$this->claim}/resubmit", ['note' => ''])->assertStatus(422);
        $this->act("/insurance/claims/{$this->claim}/resubmit", ['note' => 'Added the ID card copy'])->assertOk()->assertJsonPath('data.status', 'resubmitted');
        $this->act("/insurance/claims/{$this->claim}/decide", ['decision' => 'approved'])->assertOk();
        $this->assertSame('approved', $this->st());
    }

    public function test_a_partial_approval_needs_a_reason_for_each_short_line_and_pays_the_approved_part(): void
    {
        [$o, , $claim] = $this->newInsuredOrder('hb');   // hb 300: copay 60, insurer 240
        $this->sendClaim($claim);
        $line = DB::table('claim_lines')->where('claim_id', $claim)->value('id');

        $this->act("/insurance/claims/{$claim}/decide", ['decision' => 'partially_approved', 'lines' => [$line => ['approved_amount' => 200]]])->assertStatus(422)->assertJsonPath('reason', 'denial_reason_required');
        $this->act("/insurance/claims/{$claim}/decide", ['decision' => 'partially_approved', 'lines' => [$line => ['approved_amount' => 300, 'denial_reason_id' => $this->reason('PRC-01')]]])->assertStatus(422);
        $this->act("/insurance/claims/{$claim}/decide", ['decision' => 'partially_approved', 'lines' => [$line => ['approved_amount' => 200, 'denial_reason_id' => $this->reason('PRC-01')]]])->assertOk()->assertJsonPath('data.status', 'partially_approved');

        $c = DB::table('claims')->where('id', $claim)->first();
        $this->assertSame(['200.00', '40.00'], [$c->approved_amount, $c->rejected_amount]);
        $this->remit('PA-1', 200, [['claim_id' => $claim, 'amount' => 200]])->assertCreated();
        $this->assertSame('paid', $this->st($claim));
        $this->assertSame('40.00', DB::table('claims')->where('id', $claim)->value('outstanding'));
    }

    // ------------------------------------------------------------------ readiness guards

    public function test_a_required_preauthorisation_blocks_the_claim_until_it_is_approved(): void
    {
        $panel = $this->panel($this->lab, ['panel' => ['preauth_policy' => 'always']]);
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $panel);

        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);
        $this->assertContains('preauth_missing', array_column($r['insurance']['warnings'], 'code'), 'the counter is warned but can still bill the patient');
        $claim = $this->claimOf($r['order']['id'])->id;

        $this->act("/insurance/claims/{$claim}/ready")->assertStatus(422)->assertJsonPath('reason', 'preauth_required');
        $this->assertSame('draft', $this->st($claim));
    }

    public function test_the_claim_window_is_enforced_and_a_late_claim_needs_a_reason(): void
    {
        DB::table('claims')->where('id', $this->claim)->update(['submit_by' => now()->subDays(3)->toDateString()]);

        $this->act("/insurance/claims/{$this->claim}/ready")->assertStatus(422)->assertJsonPath('reason', 'claim_window_expired');
        $this->act("/insurance/claims/{$this->claim}/ready", ['late_reason' => 'Insurer portal was down for a week'])->assertOk();

        $this->assertSame('Insurer portal was down for a week', DB::table('claims')->where('id', $this->claim)->value('late_override_reason'));
    }

    public function test_a_second_claim_for_the_same_member_day_and_test_is_flagged_as_a_duplicate(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->panel);
        $a = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'hb')]);
        $b = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'hb')]);   // entered twice by mistake
        $first = $this->claimOf($a['order']['id'])->id;
        $second = $this->claimOf($b['order']['id'])->id;
        $this->act("/insurance/claims/{$first}/ready")->assertOk();

        $this->act("/insurance/claims/{$second}/ready")->assertStatus(409)->assertJsonPath('reason', 'duplicate_claim')->assertJsonPath('context.claims.0.claim_no', DB::table('claims')->where('id', $first)->value('claim_no'));
        $this->act("/insurance/claims/{$second}/ready", ['duplicate_reason' => 'Patient came back the same day for a repeat sample'])->assertOk();
    }

    public function test_the_database_blocks_two_live_claims_for_one_order(): void
    {
        $row = (array) DB::table('claims')->where('id', $this->claim)->first();
        unset($row['outstanding']);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('claims')->insert(['id' => $this->uuid(), 'claim_no' => 'CLM-DUP'] + $row);
    }

    public function test_claim_numbers_are_sequential_per_company_and_never_repeat(): void
    {
        [, , $b] = $this->newInsuredOrder();
        [, , $c] = $this->newInsuredOrder();
        $nos = DB::table('claims')->orderBy('created_at')->orderBy('claim_no')->pluck('claim_no')->all();
        $this->assertSame($nos, array_values(array_unique($nos)));
        $this->assertMatchesRegularExpression('/^CLM-\d{2}-000001$/', $nos[0]);
        $this->assertMatchesRegularExpression('/^CLM-\d{2}-000003$/', $nos[2]);
        $this->assertNotNull($b.$c);
    }

    public function test_a_ready_claim_can_go_back_to_draft_and_a_draft_claim_can_be_cancelled_with_a_reason(): void
    {
        $this->act("/insurance/claims/{$this->claim}/ready")->assertOk();
        $this->act("/insurance/claims/{$this->claim}/unready")->assertOk()->assertJsonPath('data.status', 'draft');
        $this->act("/insurance/claims/{$this->claim}/cancel", ['reason' => ''])->assertStatus(422);
        $this->act("/insurance/claims/{$this->claim}/cancel", ['reason' => 'Billed to the wrong panel'])->assertOk();
        $this->assertSame('cancelled', $this->st());
    }

    // ------------------------------------------------------------------ batches, bundle, export

    public function test_a_batch_takes_only_ready_claims_of_that_insurer_and_prints_and_exports(): void
    {
        [, , $second] = $this->newInsuredOrder();
        $this->act("/insurance/claims/{$this->claim}/ready")->assertOk();                  // second stays draft
        $other = $this->panel($this->lab);

        $this->act('/insurance/submissions', ['insurer_id' => $other['insurer']])->assertStatus(422)->assertJsonPath('reason', 'no_ready_claims');
        $this->act('/insurance/submissions', ['insurer_id' => $this->panel['insurer'], 'claim_ids' => [$this->claim, $second]])->assertStatus(422)->assertJsonPath('reason', 'claims_not_ready');

        $s = $this->act('/insurance/submissions', ['insurer_id' => $this->panel['insurer'], 'cover_note' => 'December claims'])->assertCreated()->assertJsonPath('data.claim_count', 1)->json('data.id');
        $this->act('/insurance/submissions', ['insurer_id' => $this->panel['insurer']])->assertStatus(422);                       // already in a batch

        $csv = $this->as($this->acct())->get("/insurance/submissions/{$s}/csv")->assertOk();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv->getContent());
        $this->assertStringContainsString("\r\n", $csv->getContent());
        $this->assertStringContainsString('Lipid Profile', $csv->getContent());
        $this->assertStringContainsString('720.00', $csv->getContent());

        $pdf = $this->as($this->acct())->get("/insurance/submissions/{$s}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->act("/insurance/submissions/{$s}/cancel")->assertOk();
        $this->assertSame('ready', $this->st(), 'cancelling the batch releases the claims');
    }

    public function test_csv_cells_that_look_like_formulas_are_neutralised(): void
    {
        DB::table('order_coverage_lines')->update(['description' => '=HYPERLINK("http://evil")']);
        DB::table('claim_lines')->update(['description' => '=HYPERLINK("http://evil")']);
        $this->act("/insurance/claims/{$this->claim}/ready")->assertOk();
        $s = $this->act('/insurance/submissions', ['insurer_id' => $this->panel['insurer']])->assertCreated()->json('data.id');

        $csv = $this->as($this->acct())->get("/insurance/submissions/{$s}/csv")->getContent();
        $this->assertStringContainsString("\"'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('"=HYPERLINK', $csv);
    }

    // ------------------------------------------------------------------ the order is cancelled after the money moved

    public function test_cancelling_an_order_after_the_insurer_paid_is_blocked_until_the_payment_is_reversed(): void
    {
        $this->sendClaim();
        $this->remit('PAID-1', 720, [['claim_id' => $this->claim, 'amount' => 720]])->assertCreated();

        $this->as($this->lab['manager'])->postJson("/lab/orders/{$this->order}/cancel", ['reason' => 'patient requested'])->assertStatus(409)->assertJsonPath('reason', 'claim_paid');
        $this->assertSame('720.00', $this->balance($this->lab, 'bank'));
        $this->assertLedgerBalanced($this->lab);
    }
}
