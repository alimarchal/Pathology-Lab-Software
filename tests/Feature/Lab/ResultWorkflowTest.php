<?php

namespace Tests\Feature\Lab;

use App\Models\Platform\Setting;
use App\Models\Result\ResultAmendment;
use App\Services\Results\ResultSheetService;
use App\Services\Results\SheetLoader;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\Support\CountsQueries;
use Tests\TestCase;

class ResultWorkflowTest extends TestCase
{
    use BuildsLabFixtures, CountsQueries, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab();
        $this->openShift($this->lab);
    }

    /** @return array{order: string, patient: string} */
    private function orderFor(?array $patientAttrs = null, array $tests = ['hb', 'glu', 'lip']): array
    {
        $p = $this->patient($this->lab, $patientAttrs ?? []);
        $items = array_map(fn ($k) => ['type' => 'test', 'id' => $this->lab[$k]->id], $tests);
        $o = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $p->id, 'items' => $items])->assertCreated()->json('data.order.id');

        return ['order' => $o, 'patient' => $p->id];
    }

    private function item(string $orderId, string $testKey): string
    {
        return $this->asSystem(fn () => (string) DB::table('order_items')->where('order_id', $orderId)->where('test_id', $this->lab[$testKey]->id)->value('id'));
    }

    private function enter($user, string $orderId, array $values, string $mode = 'enter')
    {
        $entries = [];
        foreach ($values as $key => $value) {
            $testKey = ['hb' => 'hb', 'wbc' => 'wbc', 'glu' => 'glu', 'color' => 'glu', 'tc' => 'lip', 'hdl' => 'lip'][$key];
            $entries[] = ['order_item_id' => $this->item($orderId, $testKey), 'parameter_id' => $this->lab['params'][$key], 'value' => $value];
        }

        return $this->as($user)->postJson("/lab/orders/{$orderId}/results", ['entries' => $entries, 'mode' => $mode]);
    }

    private function results(string $orderId)
    {
        return $this->asSystem(fn () => DB::table('results as r')->join('order_items as oi', 'oi.id', '=', 'r.order_item_id')->where('oi.order_id', $orderId)->get(['r.*'])->keyBy('parameter_id'));
    }

    // ------------------------------------------------------------------ the sheet

    public function test_sheet_groups_tests_by_department_and_picks_the_range_for_this_patient(): void
    {
        $male = $this->orderFor(['sex' => 'male']);
        $female = $this->orderFor(['sex' => 'female']);

        $sheet = $this->as($this->lab['tech'])->getJson("/lab/orders/{$male['order']}/results")->assertOk()->json('sheet');
        $this->assertSame(['Biochemistry', 'Hematology'], collect($sheet['departments'])->pluck('department')->sort()->values()->all());
        $hb = collect($sheet['departments'])->flatMap(fn ($d) => $d['sections'])->firstWhere('test.code', 'HB')['rows'][0];
        $this->assertSame(13, $hb['reference']['low']);
        $this->assertArrayHasKey('method', collect($sheet['departments'])->flatMap(fn ($d) => $d['sections'])->firstWhere('test.code', 'HB')['test']);

        $f = $this->as($this->lab['tech'])->getJson("/lab/orders/{$female['order']}/results")->json('sheet');
        $hbF = collect($f['departments'])->flatMap(fn ($d) => $d['sections'])->firstWhere('test.code', 'HB')['rows'][0];
        $this->assertEquals(12, $hbF['reference']['low']);
        $this->assertEquals(15.5, $hbF['reference']['high']);
    }

    public function test_age_band_beats_the_adult_range_for_a_newborn(): void
    {
        $this->asSystem(fn () => $this->ins('reference_ranges', ['company_id' => $this->lab['company']->id, 'parameter_id' => $this->lab['params']['hb'], 'sex' => 'any', 'age_min_days' => 0, 'age_max_days' => 28, 'low' => 14, 'high' => 22, 'critical_low' => 9, 'critical_high' => 25]));
        $baby = $this->orderFor(['sex' => 'male', 'dob' => now()->subDays(10)->toDateString()], ['hb']);
        $row = collect($this->as($this->lab['tech'])->getJson("/lab/orders/{$baby['order']}/results")->json('sheet.departments.0.sections.0.rows'))->first();
        $this->assertEquals(14, $row['reference']['low']);

        $res = $this->enter($this->lab['tech'], $baby['order'], ['hb' => '13.5'])->assertOk()->json('data.results.0');
        $this->assertSame('low', $res['flag'], '13.5 is below the newborn lower limit of 14 (an adult range would call it normal)');
    }

    // ------------------------------------------------------------------ flags

    public function test_flags_at_the_edges_and_critical_values(): void
    {
        $o = $this->orderFor(['sex' => 'male'], ['hb']);
        foreach ([['13', 'normal'], ['17', 'normal'], ['12.9', 'low'], ['17.1', 'high'], ['7', 'critical_low'], ['7.1', 'low'], ['20', 'critical_high']] as [$v, $flag]) {
            $this->assertSame($flag, $this->enter($this->lab['tech'], $o['order'], ['hb' => $v], 'draft')->assertOk()->json('data.results.0.flag'), "value {$v}");
        }
        $this->enter($this->lab['tech'], $o['order'], ['hb' => 'abc'])->assertStatus(422);
    }

    public function test_live_evaluate_returns_flags_and_calculated_values_without_saving(): void
    {
        $o = $this->orderFor(['sex' => 'male'], ['hb', 'lip']);
        $lip = $this->item($o['order'], 'lip');
        $r = $this->as($this->lab['tech'])->postJson("/lab/orders/{$o['order']}/results/evaluate", ['inputs' => [$lip => [$this->lab['params']['tc'] => '200', $this->lab['params']['hdl'] => '50']]])->assertOk()->json('data');
        $this->assertEquals(150, $r['values'][$lip][$this->lab['params']['ldl']]['value']);
        $this->assertTrue($r['values'][$lip][$this->lab['params']['ldl']]['calculated']);
        $this->assertSame(0, $this->results($o['order'])->count(), 'evaluate never writes');
    }

    // ------------------------------------------------------------------ calculated parameters

    public function test_calculated_parameter_follows_its_inputs_and_blank_input_means_no_result(): void
    {
        $o = $this->orderFor(null, ['lip']);
        $p = $this->lab['params'];

        $this->enter($this->lab['tech'], $o['order'], ['tc' => '200'])->assertOk();
        $this->assertNull($this->results($o['order'])->get($p['ldl']), 'HDL is blank: LDL is not computed (and not zero)');

        $this->enter($this->lab['tech'], $o['order'], ['hdl' => '50'])->assertOk();
        $this->assertSame('150', rtrim(rtrim($this->results($o['order'])[$p['ldl']]->value_text, '0'), '.'));

        $this->enter($this->lab['tech'], $o['order'], ['hdl' => '60'])->assertOk();
        $this->assertSame('140', rtrim(rtrim($this->results($o['order'])[$p['ldl']]->value_text, '0'), '.'));

        $this->enter($this->lab['tech'], $o['order'], ['hdl' => ''])->assertOk();
        $this->assertNull($this->results($o['order'])->get($p['ldl']), 'clearing an input removes the calculated value');

        $ldl = [['order_item_id' => $this->item($o['order'], 'lip'), 'parameter_id' => $p['ldl'], 'value' => '5']];
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$o['order']}/results", ['entries' => $ldl])->assertStatus(422)->assertJsonPath('reason', 'calculated_parameter');
    }

    // ------------------------------------------------------------------ defaults

    public function test_defaults_are_drafts_until_the_section_is_confirmed(): void
    {
        $o = $this->orderFor(null, ['glu']);
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$o['order']}/results/prefill")->assertOk()->assertJsonPath('data.prefilled', 1);
        $row = $this->results($o['order'])->get($this->lab['params']['color']);
        $this->assertSame('draft', $row->status);
        $this->assertTrue((bool) $row->is_default_value);

        $this->enter($this->lab['tech'], $o['order'], ['glu' => '90'])->assertOk();
        $this->as($this->lab['path'])->postJson("/lab/orders/{$o['order']}/results/verify")->assertOk()->assertJsonPath('data.verified', 1);
        $this->assertSame('draft', $this->results($o['order'])[$this->lab['params']['color']]->status, 'an unconfirmed default is never verified');

        $item = $this->item($o['order'], 'glu');
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$o['order']}/results/items/{$item}/confirm")->assertOk()->assertJsonPath('data.confirmed', 1);
        $this->assertSame('entered', $this->results($o['order'])[$this->lab['params']['color']]->status);
    }

    public function test_bulk_all_normal_enters_qualitative_defaults_but_never_overwrites_a_typed_value(): void
    {
        $o = $this->orderFor(null, ['glu']);
        $item = $this->item($o['order'], 'glu');
        $this->enter($this->lab['tech'], $o['order'], ['color' => 'Dark amber'])->assertOk();
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$o['order']}/results/items/{$item}/all-normal")->assertOk()->assertJsonPath('data.entered', 0);
        $this->assertSame('Dark amber', $this->results($o['order'])[$this->lab['params']['color']]->value_text);

        $o2 = $this->orderFor(null, ['glu']);
        $item2 = $this->item($o2['order'], 'glu');
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$o2['order']}/results/items/{$item2}/all-normal")->assertOk()->assertJsonPath('data.entered', 1);
        $this->assertSame('Pale yellow', $this->results($o2['order'])[$this->lab['params']['color']]->value_text);
    }

    // ------------------------------------------------------------------ permission gates

    public function test_only_people_with_the_stage_permission_can_enter_verify_approve(): void
    {
        $o = $this->orderFor(['sex' => 'male'], ['hb']);
        $this->enter($this->lab['reception'], $o['order'], ['hb' => '14'])->assertForbidden();       // no results.enter
        $this->enter($this->lab['path'], $o['order'], ['hb' => '14'])->assertForbidden();            // pathologist verifies, does not type
        $this->enter($this->lab['tech'], $o['order'], ['hb' => '14'])->assertOk();

        $this->as($this->lab['tech'])->postJson("/lab/orders/{$o['order']}/results/verify")->assertForbidden();
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$o['order']}/results/approve")->assertForbidden();
        $this->as($this->lab['path'])->postJson("/lab/orders/{$o['order']}/results/approve")->assertStatus(422)->assertJsonPath('reason', 'not_verified');
        $this->as($this->lab['path'])->postJson("/lab/orders/{$o['order']}/results/verify")->assertOk()->assertJsonPath('data.verified', 1);
        $this->as($this->lab['path'])->postJson("/lab/orders/{$o['order']}/results/approve")->assertOk()->assertJsonPath('data.approved', 1);
        $this->assertSame('approved', $this->results($o['order'])->first()->status);
        $this->assertSame('completed', $this->asSystem(fn () => DB::table('orders')->where('id', $o['order'])->value('status')));
    }

    public function test_department_override_can_require_a_different_permission(): void
    {
        $o = $this->orderFor(null, ['hb']);
        $this->asSystem(fn () => $this->ins('department_workflow_settings', ['company_id' => $this->lab['company']->id, 'department_id' => $this->lab['hem']->id, 'enter_permission' => 'results.amend']));
        $this->enter($this->lab['tech'], $o['order'], ['hb' => '14'])->assertForbidden(); // tech has results.enter but this department now wants results.amend
    }

    public function test_self_verification_and_self_approval_rules(): void
    {
        $solo = $this->staff($this->lab, 'Branch Manager'); // holds enter + verify + approve for every department
        $o = $this->orderFor(['sex' => 'male'], ['hb']);
        $this->enter($solo, $o['order'], ['hb' => '14'])->assertOk();
        $this->as($solo)->postJson("/lab/orders/{$o['order']}/results/verify")->assertForbidden()->assertJsonPath('reason', 'self_verification');

        // second person verifies; the entering person may not approve their own entry
        $this->as($this->lab['path'])->postJson("/lab/orders/{$o['order']}/results/verify")->assertOk()->assertJsonPath('data.verified', 1);
        $this->as($solo)->postJson("/lab/orders/{$o['order']}/results/approve")->assertForbidden()->assertJsonPath('reason', 'self_approval');

        $this->inLab($this->lab, fn () => Setting::put('results', 'results.allow_self_approval', true));
        $this->as($solo)->postJson("/lab/orders/{$o['order']}/results/approve")->assertOk()->assertJsonPath('data.approved', 1);
    }

    // ------------------------------------------------------------------ critical-call gate

    public function test_critical_result_cannot_be_approved_until_the_call_is_logged(): void
    {
        $o = $this->orderFor(['sex' => 'male'], ['hb']);
        $this->enter($this->lab['tech'], $o['order'], ['hb' => '5'])->assertOk()->assertJsonPath('data.results.0.critical', true);
        $this->as($this->lab['path'])->postJson("/lab/orders/{$o['order']}/results/verify")->assertOk();

        $this->as($this->lab['path'])->postJson("/lab/orders/{$o['order']}/results/approve")->assertStatus(422)->assertJsonPath('reason', 'critical_call_required');

        $resultId = $this->results($o['order'])->first()->id;
        $this->as($this->lab['tech'])->postJson("/lab/results/{$resultId}/critical-call", ['called_to' => 'Dr Khan', 'role' => 'physician', 'read_back' => true])->assertForbidden();
        $this->as($this->lab['path'])->postJson("/lab/results/{$resultId}/critical-call", ['called_to' => 'Dr Khan', 'role' => 'physician', 'read_back' => false])->assertStatus(422);
        $this->as($this->lab['path'])->postJson("/lab/results/{$resultId}/critical-call", ['called_to' => 'Dr Khan', 'role' => 'physician', 'read_back' => true, 'contact' => '0300111'])->assertCreated();

        $this->as($this->lab['path'])->postJson("/lab/orders/{$o['order']}/results/approve")->assertOk()->assertJsonPath('data.approved', 1);
        $this->assertSame(1, $this->asSystem(fn () => DB::table('critical_notifications')->where('result_id', $resultId)->count()));
    }

    public function test_database_blocks_approving_a_critical_result_without_a_call_even_for_raw_sql(): void
    {
        $o = $this->orderFor(['sex' => 'male'], ['hb']);
        $this->enter($this->lab['tech'], $o['order'], ['hb' => '5'])->assertOk();
        $id = $this->results($o['order'])->first()->id;
        $this->expectException(QueryException::class);
        $this->asSystem(fn () => DB::table('results')->where('id', $id)->update(['status' => 'approved', 'verified_by' => $this->lab['path']->id, 'verified_at' => now(), 'approved_by' => $this->lab['path']->id, 'approved_at' => now()]));
    }

    // ------------------------------------------------------------------ amendments

    public function test_amendment_keeps_the_trail_and_needs_a_reason_and_permission(): void
    {
        $o = $this->orderFor(['sex' => 'male'], ['hb']);
        $this->enter($this->lab['tech'], $o['order'], ['hb' => '14'])->assertOk();
        $this->as($this->lab['path'])->postJson("/lab/orders/{$o['order']}/results/verify")->assertOk();
        $this->as($this->lab['path'])->postJson("/lab/orders/{$o['order']}/results/approve")->assertOk();
        $id = $this->results($o['order'])->first()->id;

        // an approved value cannot be edited through the entry endpoint
        $this->enter($this->lab['tech'], $o['order'], ['hb' => '15'])->assertStatus(409)->assertJsonPath('reason', 'use_amend');
        $this->as($this->lab['tech'])->postJson("/lab/results/{$id}/amend", ['value' => '15', 'reason' => 'typing error'])->assertForbidden();
        $this->as($this->lab['path'])->postJson("/lab/results/{$id}/amend", ['value' => '15', 'reason' => 'x'])->assertStatus(422);

        $manager = $this->staff($this->lab, 'Pathologist');
        $a = $this->as($manager)->postJson("/lab/results/{$id}/amend", ['value' => '15', 'reason' => 'typing error, re-checked on slip'])->assertCreated()->json('data');
        $this->assertSame('14', rtrim(rtrim((string) $a['old_value_text'], '0'), '.'));
        $this->assertSame('15', rtrim(rtrim((string) $a['new_value_text'], '0'), '.'));

        $trail = $this->as($manager)->getJson("/lab/results/{$id}/amendments")->assertOk()->json('data');
        $this->assertCount(1, $trail);
        $this->assertSame('amended', $this->results($o['order'])->first()->status);
        $this->assertSame('15', rtrim(rtrim($this->results($o['order'])->first()->value_text, '0'), '.'));

        // the ledger is append-only at the model level (only the approval stamp may be set, by the service)
        $this->expectException(\LogicException::class);
        $this->asSystem(fn () => ResultAmendment::query()->where('result_id', $id)->firstOrFail()->update(['reason' => 'tampered']));
    }

    public function test_critical_amendment_needs_a_documented_call(): void
    {
        $o = $this->orderFor(['sex' => 'male'], ['hb']);
        $this->enter($this->lab['tech'], $o['order'], ['hb' => '14'])->assertOk();
        $this->as($this->lab['path'])->postJson("/lab/orders/{$o['order']}/results/verify");
        $this->as($this->lab['path'])->postJson("/lab/orders/{$o['order']}/results/approve");
        $id = $this->results($o['order'])->first()->id;
        $other = $this->staff($this->lab, 'Pathologist');

        $this->as($other)->postJson("/lab/results/{$id}/amend", ['value' => '4', 'reason' => 'wrong sample mix-up'])->assertStatus(422)->assertJsonPath('reason', 'critical_call_required');
        $this->as($other)->postJson("/lab/results/{$id}/amend", ['value' => '4', 'reason' => 'wrong sample mix-up', 'critical_call' => ['called_to' => 'Dr Ali', 'role' => 'physician', 'read_back' => true]])->assertCreated();
    }

    // ------------------------------------------------------------------ delta check

    public function test_delta_check_compares_with_the_last_released_value_of_the_patient(): void
    {
        $first = $this->orderFor(['sex' => 'male', 'dob' => '1985-01-01'], ['hb']);
        $patientId = $first['patient'];
        $this->enter($this->lab['tech'], $first['order'], ['hb' => '10'])->assertOk();
        $this->as($this->lab['path'])->postJson("/lab/orders/{$first['order']}/results/verify");
        $this->as($this->lab['path'])->postJson("/lab/orders/{$first['order']}/results/approve");

        $second = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $patientId, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]]])->assertCreated()->json('data.order.id');
        $r = $this->enter($this->lab['tech'], $second, ['hb' => '16'])->assertOk()->json('data.results.0');
        $this->assertTrue($r['delta_flag'], '10 -> 16 is a 60% jump');
        $row = $this->results($second)->first();
        $this->assertNotNull($row->previous_result_id);
        $this->assertEquals(60.0, (float) $row->delta_percent);
    }

    // ------------------------------------------------------------------ budgets & isolation

    public function test_result_sheet_loads_in_at_most_nine_queries(): void
    {
        $o = $this->orderFor(['sex' => 'male'], ['hb', 'glu', 'lip']);
        $this->enter($this->lab['tech'], $o['order'], ['hb' => '14', 'tc' => '200', 'hdl' => '50'])->assertOk();
        $tech = $this->lab['tech'];

        $this->inLab($this->lab, function () use ($o, $tech) {
            $tech->can('results.enter'); // permission lookups are cached per request; warm them like the middleware does
            $tech->can('results.verify');
            $tech->can('results.approve');
            // 8 + the "not performed" switches of the order lines (one query, independent of the number of tests)
            $this->assertQueryCountAtMost(9, function () use ($o, $tech) {
                $ctx = app(SheetLoader::class)->load($o['order']);
                app(ResultSheetService::class)->present($ctx, $tech);
            }, 'result sheet load');
        });
    }

    public function test_another_labs_user_cannot_read_or_write_the_sheet(): void
    {
        $o = $this->orderFor(null, ['hb']);
        $other = $this->bootLab('Elsewhere');
        $this->as($other['tech'])->getJson("/lab/orders/{$o['order']}/results")->assertNotFound();
        $this->as($other['tech'])->postJson("/lab/orders/{$o['order']}/results", ['entries' => [['order_item_id' => $this->item($o['order'], 'hb'), 'parameter_id' => $this->lab['params']['hb'], 'value' => '1']]])->assertNotFound();
    }

    public function test_worklist_filters_by_department_and_stage_and_is_branch_scoped(): void
    {
        $o = $this->orderFor(null, ['hb', 'glu']);
        $all = $this->as($this->lab['tech'])->getJson('/lab/worklist')->assertOk()->json('items.data');
        $this->assertCount(2, $all);
        $hem = $this->as($this->lab['tech'])->getJson('/lab/worklist?filter[department_id]='.$this->lab['hem']->id)->json('items.data');
        $this->assertSame(['HB'], array_column($hem, 'test_code'));

        $this->enter($this->lab['tech'], $o['order'], ['hb' => '14'])->assertOk();
        $this->assertCount(1, $this->as($this->lab['path'])->getJson('/lab/worklist?filter[stage]=to_verify')->json('items.data'), 'resulted lines wait for verification');
        $this->assertCount(1, $this->as($this->lab['tech'])->getJson('/lab/worklist?filter[stage]=to_enter')->json('items.data'), 'the glucose line is still open');
        $this->as($this->lab['tech'])->getJson('/lab/worklist?filter[bogus]=1')->assertStatus(400);

        $n = $this->countQueries(fn () => $this->as($this->lab['tech'])->getJson('/lab/worklist')->assertOk());
        fwrite(STDERR, "\n[budget] worklist request: {$n} queries\n");
        $this->assertLessThanOrEqual(25, $n);
    }
}
