<?php

namespace Tests\Feature\Lab;

use App\Models\Branch;
use App\Models\Party\Patient;
use App\Models\User;
use App\Support\Lab\RepeatWindows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsLabFixtures;
use Tests\Support\CountsQueries;
use Tests\TestCase;

/** Addendum 26: repeat-test awareness (warn, never block). */
class RepeatTestTest extends TestCase
{
    use BuildsLabFixtures, CountsQueries, RefreshDatabase;

    private array $lab;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab();
        $this->openShift($this->lab);
        $this->patient = $this->patient($this->lab);
        $this->asSystem(function () {
            DB::table('tests')->where('id', $this->lab['hb']->id)->update(['repeat_warning_days' => 3]);
            DB::table('tests')->where('id', $this->lab['lip']->id)->update(['repeat_warning_days' => 30]);
            DB::table('tests')->where('id', $this->lab['glu']->id)->update(['repeat_warning_days' => 0]);
        });
    }

    /** An order for the patient placed N days ago; optionally with approved results. */
    private function orderDaysAgo(int $days, array $tests, ?Patient $patient = null, ?string $hb = null, string $status = 'registered'): string
    {
        $patient ??= $this->patient;
        $id = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'items' => array_map(fn ($k) => ['type' => 'test', 'id' => $this->lab[$k]->id], $tests)])->assertCreated()->json('data.order.id');

        $this->asSystem(function () use ($id, $days, $hb, $status) {
            DB::table('orders')->where('id', $id)->update(['ordered_at' => now()->subDays($days), 'status' => $status]);
            if ($hb !== null) {
                $item = DB::table('order_items')->where('order_id', $id)->where('test_id', $this->lab['hb']->id)->value('id');
                $this->ins('results', ['company_id' => $this->lab['company']->id, 'order_item_id' => $item, 'parameter_id' => $this->lab['params']['hb'], 'value_numeric' => $hb, 'unit_snapshot' => 'g/dL', 'flag' => (float) $hb < 13 ? 'low' : 'normal', 'status' => 'approved', 'entered_by' => $this->lab['tech']->id, 'entered_at' => now()->subDays($days), 'verified_by' => $this->lab['path']->id, 'verified_at' => now()->subDays($days), 'approved_by' => $this->lab['path']->id, 'approved_at' => now()->subDays($days)]);
            }
        });

        return $id;
    }

    private function check(array $items, ?Patient $patient = null, $user = null)
    {
        $q = implode(',', array_map(fn ($i) => $i[0].':'.$i[1], $items));

        return ($user ? $this->as($user) : $this->as($this->lab['reception']))->getJson('/lab/patients/'.($patient ?? $this->patient)->id.'/repeat-check?items='.$q);
    }

    public function test_never_done_gives_no_badge(): void
    {
        $r = $this->check([['test', $this->lab['hb']->id]])->assertOk();
        $this->assertNull($r->json('data.0.status'));
        $this->assertSame([], $r->json('data.0.tests'));
    }

    public function test_inside_the_window_is_amber_with_days_ago_and_last_result(): void
    {
        $this->orderDaysAgo(2, ['hb'], hb: '10.5', status: 'completed');

        $row = $this->check([['test', $this->lab['hb']->id]])->assertOk()->json('data.0');
        $this->assertSame('within_window', $row['status']);
        $t = $row['tests'][0];
        $this->assertSame(2, $t['days_ago']);
        $this->assertSame(3, $t['window_days']);
        $this->assertSame('10.5', $t['result']['value']);
        $this->assertSame('low', $t['result']['flag']);
        $this->assertSame('g/dL', $t['result']['unit']);
        $this->assertNotNull($t['order_no']);
    }

    public function test_outside_the_window_or_without_a_window_is_neutral_info(): void
    {
        $this->orderDaysAgo(10, ['hb', 'glu'], hb: '14', status: 'completed');

        $rows = collect($this->check([['test', $this->lab['hb']->id], ['test', $this->lab['glu']->id]])->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('info', $rows[$this->lab['hb']->id]['status'], 'done 10 days ago, window 3');
        $this->assertSame('info', $rows[$this->lab['glu']->id]['status'], 'window 0 = never warns');
        $this->assertSame(10, $rows[$this->lab['hb']->id]['tests'][0]['days_ago']);
    }

    public function test_an_identical_open_order_today_is_red_and_beats_the_window(): void
    {
        $this->orderDaysAgo(0, ['hb']);

        $row = $this->check([['test', $this->lab['hb']->id]])->assertOk()->json('data.0');
        $this->assertSame('open_today', $row['status']);
        $this->assertNotNull($row['tests'][0]['open_order_no']);

        // a completed order of today is no longer open: amber (inside the window), not red
        $this->asSystem(fn () => DB::table('orders')->where('patient_id', $this->patient->id)->update(['status' => 'completed']));
        $this->assertSame('within_window', $this->check([['test', $this->lab['hb']->id]])->json('data.0.status'));

        // a cancelled order counts as nothing
        $this->asSystem(fn () => DB::table('orders')->where('patient_id', $this->patient->id)->update(['status' => 'cancelled', 'cancelled_at' => now()]));
        $this->assertNull($this->check([['test', $this->lab['hb']->id]])->json('data.0.status'));
    }

    public function test_a_package_warns_per_contained_test(): void
    {
        $this->orderDaysAgo(1, ['hb'], hb: '15', status: 'completed'); // Blood Profile = HB + WBC

        $row = $this->check([['package', $this->lab['pkg']->id]])->assertOk()->json('data.0');
        $this->assertSame('package', $row['type']);
        $this->assertSame('within_window', $row['status']);
        $this->assertCount(1, $row['tests'], 'only the contained test that was done before is listed');
        $this->assertSame('HB', $row['tests'][0]['code']);
        $this->assertSame(2, $row['tests_total']);
    }

    public function test_other_patients_never_count(): void
    {
        $other = $this->patient($this->lab, ['name' => 'Someone Else']);
        $this->orderDaysAgo(1, ['hb'], $other, hb: '15', status: 'completed');
        $this->assertNull($this->check([['test', $this->lab['hb']->id]])->json('data.0.status'));
    }

    public function test_ordering_anyway_is_never_blocked_and_the_override_is_audited(): void
    {
        $this->orderDaysAgo(1, ['hb', 'lip'], status: 'completed');

        $id = $this->as($this->lab['reception'])->postJson('/lab/orders', [
            'patient_id' => $this->patient->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['wbc']->id]], 'repeat_note' => 'Doctor asked for a recheck',
        ])->assertCreated()->json('data.order.id');

        $log = $this->asSystem(fn () => DB::table('audit_logs')->where('auditable_id', $id)->where('new_values->action', 'repeat_test_override')->first());
        $this->assertNotNull($log, 'the override is in the audit log');
        $new = json_decode($log->new_values, true);
        $this->assertSame(['HB'], array_column($new['tests'], 'test'));
        $this->assertSame('Doctor asked for a recheck', $new['note']);

        // an order without any warning writes no override entry
        $clean = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $this->patient($this->lab)->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]]])->assertCreated()->json('data.order.id');
        $this->assertSame(0, $this->asSystem(fn () => DB::table('audit_logs')->where('auditable_id', $clean)->where('new_values->action', 'repeat_test_override')->count()));
    }

    public function test_previous_result_is_one_call_and_the_read_is_audited(): void
    {
        $this->orderDaysAgo(5, ['hb'], hb: '11.2', status: 'completed');

        $r = $this->as($this->lab['reception'])->getJson("/lab/patients/{$this->patient->id}/previous-result/{$this->lab['hb']->id}")->assertOk();
        $this->assertSame('11.2', $r->json('data.parameters.0.value'));
        $this->assertSame('low', $r->json('data.parameters.0.flag'));
        $this->assertNotNull($r->json('data.order_id'));
        $this->assertSame(1, $this->asSystem(fn () => DB::table('audit_logs')->where('auditable_id', $this->patient->id)->where('event', 'viewed')->where('new_values->via', 'previous-result')->count()));

        $this->as($this->lab['reception'])->getJson("/lab/patients/{$this->patient->id}/previous-result/{$this->lab['wbc']->id}")->assertOk()->assertJsonPath('data', null);
    }

    public function test_query_budget_is_constant_whatever_the_basket_size(): void
    {
        $this->orderDaysAgo(1, ['hb', 'glu', 'lip'], hb: '14', status: 'completed');
        $one = [['test', $this->lab['hb']->id]];
        $many = [['test', $this->lab['hb']->id], ['test', $this->lab['wbc']->id], ['test', $this->lab['glu']->id], ['test', $this->lab['lip']->id]];

        $this->check($one); // warm permission caches
        $small = $this->countQueries(fn () => $this->check($one)->assertOk());
        $big = $this->countQueries(fn () => $this->check($many)->assertOk());
        $this->assertSame($small, $big, 'one set of queries for the whole basket');

        $withPackage = $this->countQueries(fn () => $this->check([...$many, ['package', $this->lab['pkg']->id]])->assertOk());
        $this->assertLessThanOrEqual($small + 2, $withPackage);
    }

    public function test_another_company_and_unknown_patients_get_404_and_history_never_leaks(): void
    {
        $other = $this->bootLab('Lab B');
        $this->orderDaysAgo(1, ['hb'], hb: '15', status: 'completed');

        $this->check([['test', $this->lab['hb']->id]], $this->patient, $other['reception'])->assertNotFound();
        $this->as($other['reception'])->getJson("/lab/patients/{$this->patient->id}/previous-result/{$this->lab['hb']->id}")->assertNotFound();

        // the other lab's own patient with the same test code sees nothing of ours
        $op = $this->asSystem(fn () => Patient::factory()->forBranch($other['branch'])->create(['sex' => 'male', 'dob' => now()->subYears(30)->toDateString()]));
        $this->assertSame([], $this->as($other['reception'])->getJson("/lab/patients/{$op->id}/recent-tests")->assertOk()->json('data'));
        $this->check([['test', $this->lab['hb']->id]], $op, $other['reception'])->assertOk()->assertJsonPath('data.0.status', null); // foreign test id: nothing resolves
    }

    public function test_history_across_branches_of_the_same_company_counts_for_the_patient(): void
    {
        $this->orderDaysAgo(2, ['hb'], hb: '12', status: 'completed');
        $second = $this->asSystem(fn () => Branch::factory()->create(['company_id' => $this->lab['company']->id]));
        $user = $this->staff($this->lab, 'Receptionist', $second);
        $this->asSystem(fn () => DB::table('branch_user')->where('user_id', $user->id)->count());

        // a patient belongs to the company: a receptionist at another branch still sees that HB was done 2 days ago
        $row = $this->check([['test', $this->lab['hb']->id]], $this->patient, $user)->assertOk()->json('data.0');
        $this->assertSame('within_window', $row['status']);
    }

    public function test_the_receptionist_without_any_counter_permission_is_refused(): void
    {
        $this->check([['test', $this->lab['hb']->id]], $this->patient, $this->lab['tech'])->assertOk(); // technician has orders.view
        $nobody = $this->asSystem(fn () => User::factory()->forCompany($this->lab['company'], $this->lab['branch'])->create());
        $this->check([['test', $this->lab['hb']->id]], $this->patient, $nobody)->assertForbidden();
    }

    public function test_recent_tests_list_for_the_patient_page(): void
    {
        $this->orderDaysAgo(4, ['hb', 'lip'], hb: '14', status: 'completed');
        $rows = $this->as($this->lab['reception'])->getJson("/lab/patients/{$this->patient->id}/recent-tests")->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['HB', 'LIP'], array_column($rows, 'code'));
        $this->assertSame('within_window', collect($rows)->firstWhere('code', 'LIP')['status']);
        $this->assertSame('info', collect($rows)->firstWhere('code', 'HB')['status']);
    }

    public function test_default_windows_fill_only_empty_tests_and_never_overwrite_a_lab_value(): void
    {
        $this->asSystem(function () {
            $cid = $this->lab['company']->id;
            DB::table('tests')->where('company_id', $cid)->update(['repeat_warning_days' => null]);
            DB::table('tests')->where('id', $this->lab['lip']->id)->update(['code' => 'LIPID', 'name' => 'Lipid Profile']);
            DB::table('tests')->where('id', $this->lab['hb']->id)->update(['code' => 'HBA1C', 'name' => 'HbA1c (Glycated Haemoglobin)', 'repeat_warning_days' => 0]);
            $this->assertGreaterThan(0, RepeatWindows::applyDefaults($cid));
            $this->assertSame(30, (int) DB::table('tests')->where('id', $this->lab['lip']->id)->value('repeat_warning_days'));
            $this->assertSame(0, (int) DB::table('tests')->where('id', $this->lab['hb']->id)->value('repeat_warning_days'), 'a lab-chosen 0 survives');
        });
        $this->assertSame(['HBA1C' => 60, 'LIPID' => 30, 'CBC' => 3, 'VITD' => 90, 'TSH' => 60], $this->asSystem(function () {
            $out = [];
            foreach (['HBA1C' => 'HbA1c', 'LIPID' => 'Lipid Profile', 'CBC' => 'Complete Blood Count', 'VITD' => 'Vitamin D 25-OH', 'TSH' => 'TSH'] as $code => $name) {
                $id = DB::table('tests')->insertGetId(['id' => (string) Str::uuid7(), 'company_id' => $this->lab['company']->id, 'department_id' => $this->lab['hem']->id, 'code' => 'Z'.$code, 'name' => $name]) ?: null;
            }

            RepeatWindows::applyDefaults($this->lab['company']->id);

            return collect(['HBA1C' => 'HbA1c', 'LIPID' => 'Lipid Profile', 'CBC' => 'Complete Blood Count', 'VITD' => 'Vitamin D 25-OH', 'TSH' => 'TSH'])
                ->mapWithKeys(fn ($name, $code) => [$code => (int) DB::table('tests')->where('code', 'Z'.$code)->value('repeat_warning_days')])->all();
        }));
    }

    public function test_the_window_is_editable_in_the_test_editor_endpoint(): void
    {
        $admin = $this->lab['owner'];
        $this->as($admin)->patchJson('/admin/api/catalog/tests/'.$this->lab['hb']->id, ['repeat_warning_days' => 45])->assertOk();
        $this->assertSame(45, $this->as($admin)->getJson('/admin/api/catalog/tests/'.$this->lab['hb']->id)->json('data.repeat_warning_days'));
        $this->as($admin)->patchJson('/admin/api/catalog/tests/'.$this->lab['hb']->id, ['repeat_warning_days' => -1])->assertStatus(422);
        $this->as($admin)->patchJson('/admin/api/catalog/tests/'.$this->lab['hb']->id, ['repeat_warning_days' => null])->assertOk();
    }
}
