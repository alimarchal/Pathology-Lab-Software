<?php

namespace Tests\Feature\Results;

use App\Models\Catalog\Test as CatalogTest;
use App\Models\Party\Patient;
use App\Models\Result\CriticalNotification;
use App\Models\Result\Result;
use App\Services\PreviousResultLookup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Tests\Support\AssertsPostgresRejects;
use Tests\Support\CountsQueries;
use Tests\TestCase;

/** Result sheet: qualitative defaults stay draft until confirmed, critical calls are logged, delta lookup, DB-level guards. */
class ResultSheetTest extends TestCase
{
    use AssertsPostgresRejects, CountsQueries, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->createLab('Sheet Lab');
    }

    private function makeResult(array $attrs = [], ?string $itemId = null, ?string $parameterId = null): Result
    {
        $itemId ??= $this->makeOrderItem($this->lab)->id;
        $parameterId ??= $this->makeParameter($this->lab)->id;

        return $this->asSystem(fn () => Result::factory()->state(['company_id' => $this->lab['company']->id, 'order_item_id' => $itemId, 'parameter_id' => $parameterId])->create($attrs))->refresh();
    }

    public function test_numeric_and_formula_parameters_can_never_carry_a_default(): void
    {
        $this->assertPgRejects(fn () => $this->makeParameter($this->lab, null, ['allow_default' => true, 'default_value' => '5.0', 'result_type' => 'numeric']), 'test_parameters_default_qualitative_chk');
        $this->assertPgRejects(fn () => $this->makeParameter($this->lab, null, ['allow_default' => true, 'default_value' => '  ', 'result_type' => 'text']), 'test_parameters_default_chk');

        $p = $this->makeParameter($this->lab, null, ['allow_default' => true, 'default_value' => 'Pale yellow', 'result_type' => 'text']);
        $this->assertTrue($p->fresh()->allow_default);
    }

    public function test_prefilled_default_stays_draft_until_the_technician_confirms_it(): void
    {
        $tech = $this->staff($this->lab, 'Technician');
        $this->actingAs($tech);

        $draft = $this->makeResult(['status' => 'draft', 'value_text' => 'Pale yellow', 'is_default_value' => true, 'source' => 'manual']);
        $this->assertSame('draft', $draft->status);
        $this->assertNull($draft->entered_by);

        // the database refuses to skip the confirmation
        $this->assertPgRejects(fn () => DB::table('results')->where('id', $draft->id)->update(['status' => 'entered', 'entered_by' => $tech->id, 'entered_at' => now()]), 'results_default_must_be_confirmed_chk');

        $draft->confirmDefaults($tech);

        $draft->refresh();
        $this->assertSame('entered', $draft->status);
        $this->assertSame($tech->id, $draft->defaults_confirmed_by);
        $this->assertNotNull($draft->defaults_confirmed_at);
        $this->assertSame($tech->id, $draft->entered_by);
    }

    public function test_only_defaults_can_be_confirmed_and_pending_rows_follow_the_normal_flow(): void
    {
        $tech = $this->staff($this->lab, 'Technician');
        $this->actingAs($tech);

        $pending = $this->makeResult();
        $this->expectException(InvalidArgumentException::class);
        $pending->confirmDefaults($tech);
    }

    public function test_critical_value_needs_a_documented_call_before_approval(): void
    {
        $tech = $this->staff($this->lab, 'Technician');
        $path = $this->staff($this->lab, 'Pathologist');
        $this->actingAs($path);

        $r = $this->makeResult(['value_numeric' => 7.9, 'value_text' => null, 'flag' => 'critical_high', 'status' => 'entered', 'entered_by' => $tech->id, 'entered_at' => now()]);
        $this->assertTrue($r->is_critical);
        $r->markVerified($path);

        try {
            $r->markApproved($path);
            $this->fail('approval without a call must be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('notification call', $e->getMessage());
        }

        // and the database refuses it too, whatever the application does
        $this->assertPgRejects(fn () => DB::table('results')->where('id', $r->id)->update(['status' => 'approved', 'approved_by' => $path->id, 'approved_at' => now()]), 'results_critical_call_before_release_chk');

        $r->markCriticalNotified($path, 'Dr. Khan', 'physician', true, '0300-1112223', 'Told to repeat sample');
        $r->markApproved($path);

        $this->assertSame('approved', $r->refresh()->status);
        $log = CriticalNotification::query()->where('result_id', $r->id)->sole();
        $this->assertSame('Dr. Khan', $log->called_to_name);
        $this->assertTrue($log->read_back_confirmed);
        $this->assertSame($path->id, $log->called_by);
    }

    public function test_critical_call_log_is_append_only_and_requires_read_back(): void
    {
        $path = $this->staff($this->lab, 'Pathologist');
        $this->actingAs($path);
        $r = $this->makeResult(['value_numeric' => 1.0, 'value_text' => null, 'flag' => 'critical_low', 'status' => 'entered', 'entered_by' => $path->id, 'entered_at' => now()]);

        $this->expectException(InvalidArgumentException::class);
        try {
            $r->markCriticalNotified($path, 'Nurse Amna', 'nurse', false);
        } finally {
            $this->assertSame(0, CriticalNotification::query()->count());
        }
    }

    public function test_critical_notification_rows_cannot_be_edited_or_deleted(): void
    {
        $path = $this->staff($this->lab, 'Pathologist');
        $this->actingAs($path);
        $r = $this->makeResult(['value_numeric' => 1.0, 'value_text' => null, 'flag' => 'critical_low', 'status' => 'entered', 'entered_by' => $path->id, 'entered_at' => now()]);
        $r->markCriticalNotified($path, 'Dr. Ali');
        $log = CriticalNotification::query()->sole();

        $this->assertPgRejects(fn () => DB::table('critical_notifications')->where('id', $log->id)->update(['called_to_name' => 'Someone else']), 'append-only');
        $this->assertPgRejects(fn () => DB::table('critical_notifications')->where('id', $log->id)->delete(), 'append-only');

        $this->expectException(LogicException::class);
        $log->update(['notes' => 'tampered']);
    }

    public function test_analyzer_results_must_name_their_instrument(): void
    {
        $this->assertPgRejects(fn () => $this->makeResult(['source' => 'analyzer', 'instrument_id' => null, 'value_text' => '5']), 'results_analyzer_instrument_chk');
    }

    public function test_previous_released_value_lookup_is_one_query_and_ignores_unreleased_and_other_patients(): void
    {
        $patient = $this->asSystem(fn () => Patient::factory()->forBranch($this->lab['branch'])->create());
        $other = $this->asSystem(fn () => Patient::factory()->forBranch($this->lab['branch'])->create());
        $test = $this->asSystem(fn () => CatalogTest::factory()->state(['company_id' => $this->lab['company']->id])->create());
        $param = $this->makeParameter($this->lab, $test);
        $user = $this->staff($this->lab, 'Pathologist');

        $released = fn ($patient, $value, $when) => $this->makeResult(
            ['value_numeric' => $value, 'value_text' => null, 'flag' => 'normal', 'status' => 'approved', 'entered_by' => $user->id, 'entered_at' => $when, 'verified_by' => $user->id, 'verified_at' => $when, 'approved_by' => $user->id, 'approved_at' => $when],
            tap($this->makeOrderItem($this->lab, $patient, $test), fn ($item) => DB::table('orders')->where('id', $item->order_id)->update(['ordered_at' => $when]))->id, $param->id);

        $old = $released($patient, 10, now()->subDays(60));
        $latest = $released($patient, 12, now()->subDays(30));
        $released($other, 99, now()->subDays(1)); // another patient: must never show
        $this->makeResult(['value_numeric' => 50, 'value_text' => null, 'status' => 'entered', 'entered_by' => $user->id, 'entered_at' => now()], $this->makeOrderItem($this->lab, $patient, $test)->id, $param->id); // not released

        $this->actingAs($user);

        $found = null;
        $this->assertQueryCountAtMost(1, function () use (&$found, $patient, $param) {
            $found = app(PreviousResultLookup::class)->forPatient($patient->id, [$param->id]);
        });

        $this->assertCount(1, $found);
        $this->assertSame($latest->id, $found[$param->id]->result_id);
        $this->assertNotSame($old->id, $found[$param->id]->result_id);
        $this->assertEquals(12, $found[$param->id]->value_numeric);

        $this->assertSame(20.0, PreviousResultLookup::deltaPercent(10, 12));
        $this->assertNull(PreviousResultLookup::deltaPercent(0, 5));
        $this->assertTrue(PreviousResultLookup::exceedsDelta(PreviousResultLookup::deltaPercent(10, 20)));
        $this->assertFalse(PreviousResultLookup::exceedsDelta(PreviousResultLookup::deltaPercent(10, 12)));
    }

    public function test_company_b_never_sees_company_a_previous_values(): void
    {
        $b = $this->createLab('Other Lab');
        $patient = $this->asSystem(fn () => Patient::factory()->forBranch($this->lab['branch'])->create());
        $param = $this->makeParameter($this->lab);
        $user = $this->staff($this->lab, 'Pathologist');
        $this->makeResult(['value_numeric' => 5, 'value_text' => null, 'status' => 'approved', 'entered_by' => $user->id, 'entered_at' => now(), 'verified_by' => $user->id, 'verified_at' => now(), 'approved_by' => $user->id, 'approved_at' => now()], $this->makeOrderItem($this->lab, $patient)->id, $param->id);

        $this->actingAs($b['owner']);
        $this->assertTrue(app(PreviousResultLookup::class)->forPatient($patient->id, [$param->id])->isEmpty());
    }

    public function test_result_company_is_pinned_by_composite_foreign_keys(): void
    {
        $b = $this->createLab('Other Lab');
        $foreignParam = $this->makeParameter($b);
        $item = $this->makeOrderItem($this->lab);

        $this->assertPgRejects(fn () => $this->asSystem(fn () => Result::factory()->state(['company_id' => $this->lab['company']->id, 'order_item_id' => $item->id, 'parameter_id' => $foreignParam->id])->create()), 'violates foreign key');
    }
}
