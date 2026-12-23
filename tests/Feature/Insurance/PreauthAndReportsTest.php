<?php

namespace Tests\Feature\Insurance;

use App\Services\Insurance\PreauthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsInsuranceWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Pre-authorisation from request to claim, deadline alerts, and the reports (aging, rejections, turnaround, outstanding). */
class PreauthAndReportsTest extends TestCase
{
    use BuildsAccountingWorld, BuildsInsuranceWorld, BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootInsurance();
        $this->openShift($this->lab);
    }

    /** A panel where the lipid profile always needs the insurer's permission first. */
    private function preauthPanel(): array
    {
        $panel = $this->panel($this->lab, ['panel' => ['preauth_policy' => 'per_test']]);
        $this->ins('panel_test_rules', ['company_id' => $this->lab['company']->id, 'panel_id' => $panel['panel'], 'test_id' => $this->lab['lip']->id, 'coverage' => 'preauth']);

        return $panel;
    }

    private function request(string $cov, array $items, ?array $extra = null)
    {
        return $this->as($this->lab['reception'])->postJson('/insurance/preauths', ['patient_coverage_id' => $cov, 'items' => $items] + ($extra ?? []));
    }

    public function test_request_approve_and_bill_with_the_approval_code_on_the_claim(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->preauthPanel());

        $id = $this->request($cov, [$this->testItem($this->lab, 'lip')], ['notes' => 'Doctor suspects dyslipidaemia'])->assertCreated()->json('data.id');
        $pre = DB::table('preauthorizations')->where('id', $id)->first();
        $this->assertSame(['requested', '900.00'], [$pre->status, $pre->estimated_amount]);
        $this->assertMatchesRegularExpression('/^PRE-\d{2}-00001$/', $pre->preauth_no);

        // before approval the order is billed but flagged
        $before = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);
        $this->assertContains('preauth_missing', array_column($before['insurance']['warnings'], 'code'));
        $this->as($this->lab['accountant'])->postJson('/insurance/claims/'.$this->claimOf($before['order']['id'])->id.'/ready')->assertStatus(422)->assertJsonPath('reason', 'preauth_required');
        $this->as($this->lab['manager'])->postJson("/lab/orders/{$before['order']['id']}/cancel", ['reason' => 'will bill after approval'])->assertOk();

        $this->as($this->lab['reception'])->postJson("/insurance/preauths/{$id}/decide", ['decision' => 'approved'])->assertStatus(422)->assertJsonPath('reason', 'approval_code_required');
        $this->as($this->lab['reception'])->postJson("/insurance/preauths/{$id}/decide", ['decision' => 'approved', 'approval_code' => 'AUTH-55012', 'insurer_reference' => 'call 14:20'])->assertOk()->assertJsonPath('data.status', 'approved');
        $pre = DB::table('preauthorizations')->where('id', $id)->first();
        $this->assertSame('900.00', $pre->approved_amount);
        $this->assertSame(now()->addDays(15)->toDateString(), (string) $pre->valid_until, 'default validity from the lab setting');

        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);   // picks the approval up by itself
        $this->assertSame('approved', $r['insurance']['lines'][0]['preauth']);
        $this->assertSame('AUTH-55012', $r['insurance']['preauth']['approval_code']);
        $this->assertNotContains('preauth_missing', array_column($r['insurance']['warnings'], 'code'));

        $claim = $this->claimOf($r['order']['id'])->id;
        $this->as($this->lab['accountant'])->postJson("/insurance/claims/{$claim}/ready")->assertOk();
        $s = $this->as($this->lab['accountant'])->postJson('/insurance/submissions', ['insurer_id' => DB::table('insurers')->value('id')])->assertCreated()->json('data.id');
        $this->assertStringContainsString('AUTH-55012', $this->as($this->lab['accountant'])->get("/insurance/submissions/{$s}/csv")->getContent(), 'the approval code travels with the claim');
    }

    public function test_the_approved_amount_caps_what_the_insurer_pays(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->preauthPanel());
        $id = $this->request($cov, [$this->testItem($this->lab, 'lip')])->assertCreated()->json('data.id');
        $this->as($this->lab['reception'])->postJson("/insurance/preauths/{$id}/decide", ['decision' => 'approved', 'approval_code' => 'A-1', 'approved_amount' => 500])->assertOk();

        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);

        $this->assertSame(['900.00', '500.00', '400.00'], [$r['insurance']['totals']['billed'], $r['insurance']['totals']['insurer'], $r['insurance']['totals']['patient']]);

        // the approval is used up: the next order for the same member gets no more cover from it
        $again = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);
        $this->assertSame('0.00', $again['insurance']['totals']['insurer']);
    }

    public function test_a_partial_approval_rejects_some_tests_and_the_patient_pays_those(): void
    {
        $patient = $this->patient($this->lab);
        $panel = $this->panel($this->lab, ['panel' => ['preauth_policy' => 'always']]);
        $cov = $this->coverage($this->lab, $patient, $panel);
        $id = $this->request($cov, [$this->testItem($this->lab, 'lip'), $this->testItem($this->lab, 'hb')])->assertCreated()->json('data.id');
        $items = DB::table('preauthorization_items')->where('preauth_id', $id)->get()->keyBy('description');

        $this->as($this->lab['reception'])->postJson("/insurance/preauths/{$id}/decide", ['decision' => 'approved', 'approval_code' => 'PART-9', 'items' => [$items['Lipid Profile']->id => 'approved', $items['Hemoglobin']->id => 'rejected']])
            ->assertOk()->assertJsonPath('data.status', 'partially_approved');
        $this->assertSame('900.00', DB::table('preauthorizations')->where('id', $id)->value('approved_amount'));

        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip'), $this->testItem($this->lab, 'hb')]);
        $byName = collect($r['insurance']['lines'])->keyBy('name');
        $this->assertSame('approved', $byName['Lipid Profile']['preauth']);
        $this->assertSame('rejected', $byName['Hemoglobin']['preauth']);
        $this->assertFalse($byName['Hemoglobin']['covered'] && (float) $byName['Hemoglobin']['insurer'] > 0);
        $this->assertSame(['1200.00', '900.00', '300.00'], [$r['insurance']['totals']['billed'], $r['insurance']['totals']['insurer'], $r['insurance']['totals']['patient']]);
    }

    public function test_a_rejected_request_cannot_be_used_and_its_decision_is_final(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->preauthPanel());
        $id = $this->request($cov, [$this->testItem($this->lab, 'lip')])->assertCreated()->json('data.id');

        $this->as($this->lab['reception'])->postJson("/insurance/preauths/{$id}/decide", ['decision' => 'rejected', 'note' => 'not medically necessary'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->as($this->lab['reception'])->postJson("/insurance/preauths/{$id}/decide", ['decision' => 'approved', 'approval_code' => 'X'])->assertStatus(409)->assertJsonPath('reason', 'preauth_state');
        $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'items' => [$this->testItem($this->lab, 'lip')], 'insurance' => ['patient_coverage_id' => $cov, 'preauth_id' => $id]])
            ->assertStatus(422)->assertJsonPath('reason', 'preauth_not_usable');
    }

    public function test_an_expired_approval_is_not_used_and_the_sweep_marks_it_expired(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->preauthPanel());
        $id = $this->request($cov, [$this->testItem($this->lab, 'lip')])->assertCreated()->json('data.id');
        $this->as($this->lab['reception'])->postJson("/insurance/preauths/{$id}/decide", ['decision' => 'approved', 'approval_code' => 'OLD-1', 'valid_until' => now()->addDay()->toDateString()])->assertOk();
        DB::table('preauthorizations')->where('id', $id)->update(['valid_until' => now()->subDay()->toDateString()]);

        $this->assertSame(1, $this->inLab($this->lab, fn () => app(PreauthService::class)->expireDue()));
        $this->assertSame('expired', DB::table('preauthorizations')->where('id', $id)->value('status'));

        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);
        $this->assertContains('preauth_missing', array_column($r['insurance']['warnings'], 'code'));
    }

    public function test_an_approval_cannot_be_back_dated_and_one_in_use_cannot_be_cancelled(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->preauthPanel());
        $id = $this->request($cov, [$this->testItem($this->lab, 'lip')])->assertCreated()->json('data.id');
        $this->as($this->lab['reception'])->postJson("/insurance/preauths/{$id}/decide", ['decision' => 'approved', 'approval_code' => 'Z', 'valid_until' => now()->subDay()->toDateString()])->assertStatus(422)->assertJsonPath('reason', 'preauth_validity');
        $this->as($this->lab['reception'])->postJson("/insurance/preauths/{$id}/decide", ['decision' => 'approved', 'approval_code' => 'Z'])->assertOk();
        $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'lip')]);

        $this->as($this->lab['reception'])->postJson("/insurance/preauths/{$id}/cancel")->assertStatus(409)->assertJsonPath('reason', 'preauth_in_use');
    }

    public function test_requests_need_real_tests_a_usable_coverage_and_the_permission(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->preauthPanel());
        $this->request($cov, [])->assertStatus(422);
        $this->request($cov, [['type' => 'test', 'id' => $this->uuid()]])->assertStatus(422)->assertJsonPath('reason', 'unknown_test');
        $this->as($this->lab['accountant'])->postJson('/insurance/preauths', ['patient_coverage_id' => $cov, 'items' => [$this->testItem($this->lab, 'lip')]])->assertForbidden();
        $this->as($this->lab['accountant'])->getJson('/insurance/preauths')->assertOk();

        DB::table('patient_coverages')->where('id', $cov)->update(['valid_to' => now()->subDay()->toDateString(), 'valid_from' => now()->subYear()->toDateString()]);
        $this->request($cov, [$this->testItem($this->lab, 'lip')])->assertStatus(422)->assertJsonPath('reason', 'coverage_expired');
    }

    // ------------------------------------------------------------------ alerts

    public function test_the_dashboard_warns_about_claims_to_file_and_approvals_about_to_expire(): void
    {
        $patient = $this->patient($this->lab);
        $cov = $this->coverage($this->lab, $patient, $this->preauthPanel());
        $r = $this->insuredOrder($this->lab, $patient, $cov, [$this->testItem($this->lab, 'hb')]);
        $claim = $this->claimOf($r['order']['id'])->id;
        DB::table('claims')->where('id', $claim)->update(['submit_by' => now()->addDays(3)->toDateString()]);

        $id = $this->request($cov, [$this->testItem($this->lab, 'lip')])->assertCreated()->json('data.id');
        $this->as($this->lab['reception'])->postJson("/insurance/preauths/{$id}/decide", ['decision' => 'approved', 'approval_code' => 'EXP-1', 'valid_until' => now()->addDays(2)->toDateString()])->assertOk();

        $alerts = $this->as($this->lab['accountant'])->getJson('/insurance')->assertOk()->json('dashboard.alerts');
        $this->assertCount(1, $alerts['claims_to_file']);
        $this->assertFalse($alerts['claims_to_file'][0]['overdue']);
        $this->assertCount(1, $alerts['preauth_expiring']);

        DB::table('claims')->where('id', $claim)->update(['submit_by' => now()->subDay()->toDateString()]);
        $this->assertTrue($this->as($this->lab['accountant'])->getJson('/insurance')->json('dashboard.alerts.claims_to_file.0.overdue'));
    }

    // ------------------------------------------------------------------ reports

    /** Four claims of 240 each for insurer A aged 10, 45, 75 and 120 days, one for insurer B aged 20. */
    private function agedClaims(): array
    {
        $a = $this->panel($this->lab, ['insurer' => ['name' => 'Alpha Health']]);
        $b = $this->panel($this->lab, ['insurer' => ['name' => 'Beta Takaful']]);
        $make = function (array $panel, int $days) {
            $patient = $this->patient($this->lab);
            $r = $this->insuredOrder($this->lab, $patient, $this->coverage($this->lab, $patient, $panel), [$this->testItem($this->lab, 'hb')]);
            $claim = $this->claimOf($r['order']['id'])->id;
            DB::table('claims')->where('id', $claim)->update(['service_date' => now()->subDays($days)->toDateString()]);

            return $claim;
        };
        $ids = [$make($a, 10), $make($a, 45), $make($a, 75), $make($a, 120), $make($b, 20)];

        return [$ids, $a, $b];
    }

    public function test_aging_buckets_per_insurer_tie_to_the_insurer_receivable_in_the_books(): void
    {
        $this->agedClaims();

        $aging = $this->as($this->lab['accountant'])->getJson('/insurance/reports')->assertOk()->json('aging');
        $byName = collect($aging)->keyBy('insurer');
        $this->assertSame(['0-30' => '300.00', '31-60' => '300.00', '61-90' => '300.00', '90+' => '300.00'], $byName['Alpha Health']['buckets']);
        $this->assertSame('1200.00', $byName['Alpha Health']['total']);
        $this->assertSame(['0-30' => '300.00', '31-60' => '0.00', '61-90' => '0.00', '90+' => '0.00'], $byName['Beta Takaful']['buckets']);

        $total = array_sum(array_map(fn ($r) => (float) $r['total'], $aging));
        $this->assertSame(number_format($total, 2, '.', ''), $this->balance($this->lab, 'ar_insurer'), 'the aging report equals the ledger');
    }

    public function test_aging_edges_day_30_and_day_31_day_90_and_day_91(): void
    {
        $this->travelTo(now()->setTime(7, 0)); // midday in the lab: the UTC date and the lab's date are the same day
        [$ids] = $this->agedClaims();
        foreach ([30, 31, 90, 91] as $i => $d) {
            DB::table('claims')->where('id', $ids[$i])->update(['service_date' => now()->subDays($d)->toDateString()]);
        }
        $b = collect($this->as($this->lab['accountant'])->getJson('/insurance/reports')->json('aging'))->keyBy('insurer')['Alpha Health']['buckets'];
        $this->assertSame(['0-30' => '300.00', '31-60' => '300.00', '61-90' => '300.00', '90+' => '300.00'], $b);
    }

    public function test_a_paid_claim_leaves_the_aging_and_a_partly_paid_one_shows_only_what_is_left(): void
    {
        [$ids] = $this->agedClaims();
        foreach ([$ids[0], $ids[1]] as $c) {
            $this->as($this->lab['accountant'])->postJson("/insurance/claims/{$c}/ready")->assertOk();
        }
        $a = DB::table('claims')->where('id', $ids[0])->value('insurer_id');
        $s = $this->as($this->lab['accountant'])->postJson('/insurance/submissions', ['insurer_id' => $a, 'claim_ids' => [$ids[0], $ids[1]]])->assertCreated()->json('data.id');
        $this->as($this->lab['accountant'])->postJson("/insurance/submissions/{$s}/send", ['method' => 'hand'])->assertOk();
        $this->as($this->lab['accountant'])->postJson('/insurance/remittances', ['insurer_id' => $a, 'received_on' => now()->toDateString(), 'reference' => 'AG-1', 'amount' => 400, 'allocations' => [['claim_id' => $ids[0], 'amount' => 300], ['claim_id' => $ids[1], 'amount' => 100]]])->assertCreated();

        $alpha = collect($this->as($this->lab['accountant'])->getJson('/insurance/reports')->json('aging'))->keyBy('insurer')['Alpha Health'];
        $this->assertSame(['0-30' => '0.00', '31-60' => '200.00', '61-90' => '300.00', '90+' => '300.00'], $alpha['buckets']);
        $this->assertSame('800.00', $alpha['total']);
    }

    public function test_status_outstanding_and_rejection_reason_reports_with_csv(): void
    {
        [$ids, $a] = $this->agedClaims();
        $reason = DB::table('denial_reasons')->where('company_id', $this->lab['company']->id)->where('code', 'DOC-01')->value('id');
        $this->as($this->lab['accountant'])->postJson("/insurance/claims/{$ids[0]}/ready")->assertOk();
        $s = $this->as($this->lab['accountant'])->postJson('/insurance/submissions', ['insurer_id' => $a['insurer'], 'claim_ids' => [$ids[0]]])->assertCreated()->json('data.id');
        $this->as($this->lab['accountant'])->postJson("/insurance/submissions/{$s}/send", ['method' => 'email'])->assertOk();
        $this->as($this->lab['accountant'])->postJson("/insurance/claims/{$ids[0]}/decide", ['decision' => 'rejected', 'denial_reason_id' => $reason])->assertOk();

        $rep = $this->as($this->lab['accountant'])->getJson('/insurance/reports')->assertOk()->json();
        $this->assertSame(4, $rep['status']['draft']['count']);
        $this->assertSame(1, $rep['status']['rejected']['count']);
        $this->assertSame('300.00', $rep['rejections'][0]['amount']);
        $this->assertSame('DOC-01', $rep['rejections'][0]['code']);
        $alpha = collect($rep['outstanding'])->keyBy('insurer')['Alpha Health'];
        $this->assertSame(['4', '1200.00', '1200.00'], [(string) $alpha['claims'], $alpha['billed'], $alpha['outstanding']]);

        $filtered = $this->as($this->lab['accountant'])->getJson('/insurance/reports?insurer_id='.$a['insurer'])->json('status');
        $this->assertSame(4, array_sum(array_column($filtered, 'count')), 'filter by insurer');

        foreach (['status', 'rejections', 'aging', 'turnaround', 'outstanding'] as $r) {
            $csv = $this->as($this->lab['accountant'])->get("/insurance/reports/{$r}/csv")->assertOk();
            $this->assertStringStartsWith("\xEF\xBB\xBF", $csv->getContent(), $r);
            $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
        }
        $this->as($this->lab['accountant'])->get('/insurance/reports/everything/csv')->assertNotFound();
        $this->as($this->lab['reception'])->get('/insurance/reports/aging/csv')->assertForbidden();
    }

    public function test_insurer_turnaround_is_measured_from_sending_to_decision_and_to_payment(): void
    {
        [$ids, $a] = $this->agedClaims();
        $c = $ids[0];
        $this->as($this->lab['accountant'])->postJson("/insurance/claims/{$c}/ready")->assertOk();
        $s = $this->as($this->lab['accountant'])->postJson('/insurance/submissions', ['insurer_id' => $a['insurer'], 'claim_ids' => [$c]])->assertCreated()->json('data.id');
        $this->as($this->lab['accountant'])->postJson("/insurance/submissions/{$s}/send", ['method' => 'email'])->assertOk();
        $this->as($this->lab['accountant'])->postJson("/insurance/claims/{$c}/decide", ['decision' => 'approved'])->assertOk();
        $this->as($this->lab['accountant'])->postJson('/insurance/remittances', ['insurer_id' => $a['insurer'], 'received_on' => now()->toDateString(), 'reference' => 'TA-1', 'amount' => 300, 'allocations' => [['claim_id' => $c, 'amount' => 300]]])->assertCreated();
        DB::table('claims')->where('id', $c)->update(['submitted_at' => now()->subDays(20)]);
        DB::table('claim_events')->where('claim_id', $c)->where('event', 'decision')->update(['created_at' => now()->subDays(12)]);
        DB::table('claim_events')->where('claim_id', $c)->where('event', 'payment_received')->update(['created_at' => now()->subDays(2)]);

        $row = collect($this->as($this->lab['accountant'])->getJson('/insurance/reports')->json('turnaround'))->keyBy('insurer')['Alpha Health'];
        $this->assertEquals([1, 8.0, 1, 18.0], [$row['decided'], $row['avg_days_to_decision'], $row['paid'], $row['avg_days_to_payment']]);
    }

    public function test_the_dashboard_funnel_counts_each_stage(): void
    {
        [$ids, $a] = $this->agedClaims();
        $this->as($this->lab['accountant'])->postJson("/insurance/claims/{$ids[0]}/ready")->assertOk();
        $d = $this->as($this->lab['accountant'])->getJson('/insurance')->assertOk()->json('dashboard');
        $funnel = collect($d['funnel'])->keyBy('key');
        $this->assertSame([4, 1, 0, 0, 0], [$funnel['draft']['count'], $funnel['ready']['count'], $funnel['sent']['count'], $funnel['decided']['count'], $funnel['paid']['count']]);
        $this->assertSame('1500.00', $d['outstanding_total']);
        $this->assertNotEmpty($d['aging']);
        $this->assertNotNull($a);
    }

    // ------------------------------------------------------------------ two people at once

    public function test_two_users_cannot_both_apply_money_to_the_same_claim_beyond_what_is_owed(): void
    {
        [$ids, $a] = $this->agedClaims();
        $c = $ids[0];
        $this->as($this->lab['accountant'])->postJson("/insurance/claims/{$c}/ready")->assertOk();
        $s = $this->as($this->lab['accountant'])->postJson('/insurance/submissions', ['insurer_id' => $a['insurer'], 'claim_ids' => [$c]])->assertCreated()->json('data.id');
        $this->as($this->lab['accountant'])->postJson("/insurance/submissions/{$s}/send", ['method' => 'email'])->assertOk();

        $body = fn (string $ref) => ['insurer_id' => $a['insurer'], 'received_on' => now()->toDateString(), 'reference' => $ref, 'amount' => 300, 'allocations' => [['claim_id' => $c, 'amount' => 300]]];
        $this->as($this->lab['accountant'])->postJson('/insurance/remittances', $body('USER-A'))->assertCreated();
        $this->as($this->lab['manager'])->postJson('/insurance/remittances', $body('USER-B'))->assertStatus(422)->assertJsonPath('reason', 'over_allocation');

        $this->assertSame(1, DB::table('insurer_remittances')->count());
        $this->assertSame('300.00', $this->balance($this->lab, 'bank'), 'received once');
        $this->assertLedgerBalanced($this->lab);
    }

    public function test_the_same_advice_entered_by_two_users_in_a_row_is_accepted_once(): void
    {
        [$ids, $a] = $this->agedClaims();
        $c = $ids[0];
        $this->as($this->lab['accountant'])->postJson("/insurance/claims/{$c}/ready")->assertOk();
        $s = $this->as($this->lab['accountant'])->postJson('/insurance/submissions', ['insurer_id' => $a['insurer'], 'claim_ids' => [$c]])->assertCreated()->json('data.id');
        $this->as($this->lab['accountant'])->postJson("/insurance/submissions/{$s}/send", ['method' => 'email'])->assertOk();
        $body = ['insurer_id' => $a['insurer'], 'received_on' => now()->toDateString(), 'reference' => 'SAME-1', 'amount' => 100, 'allocations' => [['claim_id' => $c, 'amount' => 100]]];

        $codes = [$this->as($this->lab['accountant'])->postJson('/insurance/remittances', $body)->status(), $this->as($this->lab['manager'])->postJson('/insurance/remittances', $body)->status()];

        $this->assertSame([201, 409], $codes);
        $this->assertSame('100.00', $this->balance($this->lab, 'bank'));
    }
}
