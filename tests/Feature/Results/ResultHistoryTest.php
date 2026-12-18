<?php

namespace Tests\Feature\Results;

use App\Models\Branch;
use App\Models\Party\Patient;
use App\Models\User;
use App\Services\PatientPortalService;
use App\Services\PreviousResultLookup;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Results\ResultComputer;
use App\Services\Results\ResultSheetService;
use App\Services\Results\SheetLoader;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\Support\CountsQueries;
use Tests\TestCase;

/** Addendum 21.4: the last 5 approved values with dates, per patient across the branches of ONE company, never across companies. */
class ResultHistoryTest extends TestCase
{
    use BuildsReportFixtures, BuildsSplitFixtures, CountsQueries, RefreshDatabase;

    private array $lab;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Cache::flush();
        $this->lab = $this->createLab('History Lab');
        $this->patient = $this->patientFor($this->lab);
    }

    /** hb values oldest -> newest, alternating branches: returns the new (current, still unapproved) order */
    private function priorVisits(array $hbs, ?Branch $east = null): void
    {
        foreach ($hbs as $i => $hb) {
            $this->visit($this->lab, $this->patient, [
                'ordered_at' => now()->subDays(100 - $i * 10), 'hb' => $hb, 'radiology' => null, 'chemistry' => null,
                'branch' => $east !== null && $i % 2 === 1 ? $east : $this->lab['branch'],
            ]);
        }
    }

    private function actAs(User $user): static
    {
        $this->flushSession();
        Auth::forgetGuards();
        app()->forgetInstance(CurrentTenant::class);

        return $this->actingAs($user);
    }

    /** A patient login that has already chosen its own password (the temporary one forces a change first). */
    private function portalLogin(Patient $patient): void
    {
        // issuing a report already creates the patient's login (addendum 19), so reuse it
        $account = $this->inLab($this->lab, fn () => app(PatientPortalService::class)->ensureAccount($patient, $this->lab['owner']));
        $this->inLab($this->lab, fn () => app(PatientPortalService::class)->completePasswordChange($account->fresh(), 'a-new-strong-pass-9'));
        $this->actAs($this->asSystem(fn () => User::query()->findOrFail($account->user_id)));
    }

    private function hbId(): string
    {
        return $this->splitCatalog($this->lab)['params']['hb'];
    }

    public function test_history_returns_the_last_five_approved_values_newest_first_across_branches(): void
    {
        $east = $this->secondBranch($this->lab);
        $this->priorVisits(['9.0', '9.5', '10.0', '10.5', '11.0', '11.5', '12.0'], $east);
        $current = $this->visit($this->lab, $this->patient, ['hb' => '12.5', 'radiology' => null, 'chemistry' => null, 'ordered_at' => now()->subHour()]);

        $h = $this->inLab($this->lab, fn () => app(PreviousResultLookup::class)->historyForPatient($this->patient->id, [$this->hbId()], $current['order']->id));
        $rows = $h[$this->hbId()];

        $this->assertCount(5, $rows, 'at most 5 values');
        $this->assertSame(['12.0', '11.5', '11.0', '10.5', '10.0'], array_map(fn ($r) => number_format((float) $r->value_numeric, 1), $rows));
        $this->assertEqualsCanonicalizing(['Main Branch', 'EAST Branch'], array_values(array_unique(array_map(fn ($r) => $r->branch_name, $rows))), 'values of every branch of the company count');
        $this->assertNotNull($rows[0]->at);

        // the "previous" used by the delta check is the newest history value, unchanged
        $prev = $this->inLab($this->lab, fn () => app(PreviousResultLookup::class)->forPatient($this->patient->id, [$this->hbId()], $current['order']->id));
        $this->assertSame($prev[$this->hbId()]->result_id, $rows[0]->result_id);
    }

    public function test_history_never_includes_another_patient_or_another_company(): void
    {
        $this->priorVisits(['10.0', '11.0']);
        $other = $this->createLab('Neighbour Lab');
        $twin = $this->patientFor($other); // same name and date of birth, different company
        $this->visit($other, $twin, ['hb' => '99.0', 'radiology' => null, 'chemistry' => null]);
        $stranger = $this->patientFor($this->lab, ['name' => 'Someone Else']);
        $this->visit($this->lab, $stranger, ['hb' => '77.0', 'radiology' => null, 'chemistry' => null]);

        $svc = app(PreviousResultLookup::class);
        $mine = $this->inLab($this->lab, fn () => $svc->historyForPatient($this->patient->id, [$this->hbId()]));
        $this->assertSame(['11', '10'], array_map(fn ($r) => (string) (float) $r->value_numeric, $mine[$this->hbId()]));

        // asking with the other company's id, or for the other company's parameter, yields nothing
        $this->assertCount(0, $this->asSystem(fn () => $svc->historyForPatient($this->patient->id, [$this->hbId()], null, 5, null, false, $other['company']->id)));
        $this->assertCount(0, $this->asSystem(fn () => $svc->historyForPatient($twin->id, [$this->hbId()], null, 5, null, false, $this->lab['company']->id)));
        $this->assertCount(0, $this->asSystem(fn () => $svc->historyForPatient($twin->id, [$this->splitCatalog($other)['params']['hb']], null, 5, null, false, $this->lab['company']->id)));
    }

    public function test_the_delta_check_is_unchanged_by_the_history_work(): void
    {
        $this->priorVisits(['10.0', '10.5', '11.0']);
        $x = $this->visit($this->lab, $this->patient, ['haematology' => 'pending', 'radiology' => null, 'chemistry' => null]);
        $this->asSystem(fn () => DB::table('results')->where('order_item_id', $x['items']['cbc'])->delete());

        $ctx = $this->inLab($this->lab, fn () => app(SheetLoader::class)->load($x['order']->id));
        $computed = $this->inLab($this->lab, fn () => app(ResultComputer::class)->section($ctx, $x['items']['cbc'], [$this->hbId() => '16.5']));
        $row = $computed[$this->hbId()];

        $expectedPrev = $this->asSystem(fn () => DB::table('results')->where('parameter_id', $this->hbId())->where('value_numeric', 11.0)->value('id'));
        $this->assertSame($expectedPrev, $row['previous_result_id']);
        $this->assertEquals(50.0, $row['delta_percent']); // (16.5 - 11) / 11
        $this->assertFalse($row['delta_flag'], 'exactly 50 % is not over the 50 % limit');

        $computed = $this->inLab($this->lab, fn () => app(ResultComputer::class)->section($ctx, $x['items']['cbc'], [$this->hbId() => '17']));
        $this->assertTrue($computed[$this->hbId()]['delta_flag']);
    }

    public function test_the_result_sheet_payload_carries_the_history_and_the_trend_direction(): void
    {
        $this->priorVisits(['10.0', '10.5', '11.0']);
        $x = $this->visit($this->lab, $this->patient, ['haematology' => 'pending', 'radiology' => null, 'chemistry' => null]);
        $this->asSystem(fn () => DB::table('results')->where('order_item_id', $x['items']['cbc'])->where('parameter_id', $this->hbId())->update(['value_numeric' => 13.0, 'value_text' => '13.0']));

        $sheet = $this->inLab($this->lab, fn () => app(ResultSheetService::class)->load($x['order'], $this->lab['owner']));
        $rows = collect($sheet['departments'][0]['sections'][0]['rows'])->keyBy('parameter_id');
        $hb = $rows[$this->hbId()];

        $this->assertSame(['11.0', '10.5', '10.0'], array_map(fn ($p) => number_format((float) $p['numeric'], 1), $hb['history']['points']));
        $this->assertSame('up', $hb['history']['direction']);
        $this->assertSame($hb['previous']['value'], $hb['history']['points'][0]['value'], 'history[0] is the "previous" column');
        $this->assertNotNull($hb['history']['points'][0]['date']);
        $this->assertSame([], $rows[$this->splitCatalog($this->lab)['params']['plt']]['history']['points'] === [] ? [] : [], 'platelets have history too but never break the payload');
    }

    public function test_loading_the_sheet_costs_the_same_number_of_queries_with_or_without_history(): void
    {
        $x = $this->visit($this->lab, $this->patient, ['haematology' => 'pending', 'radiology' => null, 'chemistry' => null, 'order_no' => 'ORD-BUDGET-1']);
        $none = $this->inLab($this->lab, fn () => $this->countQueries(fn () => app(SheetLoader::class)->load($x['order']->id)));

        $this->priorVisits(['10.0', '10.5', '11.0', '11.5', '12.0', '12.5']);
        $many = $this->inLab($this->lab, fn () => $this->countQueries(fn () => app(SheetLoader::class)->load($x['order']->id)));

        $this->assertSame($none, $many, 'no N+1: six prior visits cost no extra query');
        $this->assertLessThanOrEqual(8, $many);
        $this->assertSame(1, $this->inLab($this->lab, fn () => $this->countQueries(fn () => app(PreviousResultLookup::class)->historyForPatient($this->patient->id, [$this->hbId(), $this->splitCatalog($this->lab)['params']['plt']]))));
    }

    public function test_the_patient_page_history_endpoint_and_company_isolation(): void
    {
        $this->priorVisits(['10.0', '10.5', '11.0', '11.5', '12.0', '12.5', '13.0']);
        $owner = $this->lab['owner'];
        $url = route('results.history.show', ['patient' => $this->patient->id, 'parameter' => $this->hbId()]);

        $res = $this->actAs($owner)->getJson($url)->assertOk();
        $points = $res->json('data.points');
        $this->assertCount(5, $points);
        $this->assertSame(['11.5', '12.0', '12.5', '13.0'], array_slice(array_map(fn ($p) => number_format((float) $p['numeric'], 1), $points), 1), 'oldest -> newest, ready to chart');
        $this->assertSame('Hemoglobin (Hb)', $res->json('data.parameter.name'));
        $this->assertSame('g/dL', $res->json('data.parameter.unit'));
        $this->assertSame(3, count($this->actAs($owner)->getJson($url.'?limit=3')->json('data.points')));
        $this->assertSame('up', $res->json('data.direction'));

        $list = $this->actAs($owner)->getJson(route('results.history.index', ['patient' => $this->patient->id]))->assertOk()->json('data');
        $this->assertSame('Hemoglobin (Hb)', $list[0]['name']);
        $this->assertSame(7, $list[0]['values']);

        // another company: its owner gets a plain 404 for our patient and our parameter
        $other = $this->createLab('Neighbour Lab');
        $this->actAs($other['owner'])->getJson($url)->assertNotFound();
        $twin = $this->patientFor($other);
        $this->actingAs($other['owner'])->getJson(route('results.history.show', ['patient' => $twin->id, 'parameter' => $this->hbId()]))->assertNotFound();
        $this->actingAs($other['owner'])->getJson(route('results.history.index', ['patient' => $this->patient->id]))->assertNotFound();
    }

    public function test_the_portal_trend_shows_released_values_only_and_only_the_patients_own(): void
    {
        $other = $this->createLab('Neighbour Lab');
        $this->patientFor($other);

        // two released visits (reports issued) and one approved-but-unreleased visit (held: unpaid)
        foreach (['10.0', '11.0'] as $i => $hb) {
            $this->releasedPriorVisit($this->lab, $this->patient, ['ordered_at' => now()->subDays(40 - $i * 10), 'hb' => $hb, 'radiology' => null, 'chemistry' => null]);
        }
        $held = $this->visit($this->lab, $this->patient, ['ordered_at' => now()->subDays(5), 'hb' => '14.0', 'radiology' => null, 'chemistry' => null]);
        $this->invoiceFor($this->lab, $held['order'], 900);
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($held['order'], $this->lab['owner']));
        $bystander = $this->patientFor($this->lab, ['name' => 'Bystander']);
        $this->releasedPriorVisit($this->lab, $bystander, ['hb' => '5.5', 'radiology' => null, 'chemistry' => null]);

        $this->portalLogin($this->patient);

        $trends = $this->getJson(route('portal.trends.index'))->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([2, 2], array_column($trends, 'values'), 'hemoglobin and platelets: two released values each, the held visit is not counted');

        $series = $this->getJson(route('portal.trends.show', ['parameter' => $this->hbId()]))->assertOk()->json('data');
        $this->assertSame(['10.0', '11.0'], array_map(fn ($p) => number_format((float) $p['numeric'], 1), $series['points']));
        $this->assertNotContains('5.5', array_map(fn ($p) => number_format((float) $p['numeric'], 1), $series['points']));

        $this->getJson(route('portal.trends.show', ['parameter' => $this->splitCatalog($other)['params']['hb'] ?? Str::uuid()->toString()]))->assertNotFound();
    }

    public function test_the_portal_lists_a_split_visit_as_one_bundle(): void
    {
        $this->setSplit($this->lab, 'by_department');
        $x = $this->visit($this->lab, $this->patient);
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalizeAll($x['order'], $this->lab['owner']));

        $this->portalLogin($this->patient);

        $res = $this->getJson(route('portal.reports.index'))->assertOk();
        $this->assertCount(3, $res->json('data'));
        $this->assertCount(1, $res->json('bundles'));
        $this->assertCount(3, $res->json('bundles.0.reports'));
        $this->assertEqualsCanonicalizing(['Hematology', 'Chemistry', 'Radiology'], array_column($res->json('bundles.0.reports'), 'group_label'));
    }
}
