<?php

namespace Tests\Feature\Results;

use App\Exceptions\LabRuleViolation;
use App\Models\Catalog\ClinicalSignoff;
use App\Models\Platform\Setting;
use App\Models\User;
use App\Services\Catalog\ClinicalSignoffService;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportLifecycleService;
use App\Support\Lab\ReferenceRangeSelector;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BuildsLabFixtures;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** Clinical sign-off enforced in code: page, audited sign-off, row-level invalidation, sheet marker, report footer, approval block, pregnancy context. */
class ClinicalSignoffTest extends TestCase
{
    use BuildsLabFixtures, BuildsReportFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        $this->lab = $this->bootLab();
        $this->openShift($this->lab);
    }

    private function unreview(?string $paramKey = null): void
    {
        $q = DB::table('reference_ranges')->where('company_id', $this->lab['company']->id);
        if ($paramKey !== null) {
            $q->where('parameter_id', $this->lab['params'][$paramKey]);
        }
        $this->asSystem(fn () => $q->update(['condition' => 'needs_review', 'reviewed_by' => null, 'reviewed_at' => null]));
    }

    private function rangeStatus(string $paramKey): ?string
    {
        return $this->asSystem(fn () => DB::table('reference_ranges')->where('parameter_id', $this->lab['params'][$paramKey])->value('condition'));
    }

    private function pathologist(): User
    {
        return $this->lab['path'];
    }

    // ------------------------------------------------------------------ the page

    public function test_owner_and_pathologist_see_the_page_others_do_not(): void
    {
        $this->unreview();

        $this->as($this->lab['owner'])->getJson('/settings/clinical-signoff')->assertOk()->assertJsonPath('totals.ranges_unreviewed', 4)->assertJsonPath('can_sign', true);
        $page = $this->as($this->pathologist())->getJson('/settings/clinical-signoff')->assertOk()->json();
        $this->assertSame(['Biochemistry', 'Hematology'], collect($page['departments'])->pluck('name')->sort()->values()->all());
        $this->assertEquals(['Hematology' => 3, 'Biochemistry' => 1], collect($page['departments'])->pluck('ranges_unreviewed', 'name')->all());

        $this->assertSame(4, $page['totals']['critical_unreviewed'], 'every fixture range carries critical limits');

        $this->as($this->lab['manager'])->getJson('/settings/clinical-signoff')->assertForbidden();
        $this->as($this->lab['tech'])->getJson('/settings/clinical-signoff')->assertForbidden();
        $this->as($this->lab['reception'])->postJson('/settings/clinical-signoff', ['scope' => 'all'])->assertForbidden();
    }

    public function test_it_is_on_the_settings_hub_only_for_those_who_may_open_it(): void
    {
        $keys = fn ($u) => collect($this->as($u)->get('/settings', ['Accept' => 'text/html'])->viewData('page')['props']['groups'] ?? [])->flatMap(fn ($g) => collect($g['items'])->pluck('key'))->all();

        $this->assertContains('signoff', $keys($this->lab['owner']));
        $this->assertContains('signoff', $keys($this->pathologist()));
        $this->assertNotContains('signoff', $keys($this->lab['manager']));
    }

    // ------------------------------------------------------------------ sign-off

    public function test_a_department_sign_off_marks_only_that_department_and_is_audited_with_the_catalog_hash(): void
    {
        $this->unreview();
        $before = $this->as($this->pathologist())->getJson('/settings/clinical-signoff')->json('catalog_hash');

        $r = $this->as($this->pathologist())->postJson('/settings/clinical-signoff', ['scope' => 'department', 'department_id' => $this->lab['hem']->id, 'note' => 'Reviewed against our analyser inserts'])->assertCreated();
        $r->assertJsonPath('signed.ranges', 3)->assertJsonPath('totals.ranges_unreviewed', 1);

        $this->assertNull($this->rangeStatus('hb'));
        $this->assertNull($this->rangeStatus('wbc'));
        $this->assertSame('needs_review', $this->rangeStatus('glu'), 'Biochemistry was not part of the sign-off');
        $this->assertSame($this->pathologist()->id, $this->asSystem(fn () => DB::table('reference_ranges')->where('parameter_id', $this->lab['params']['hb'])->where('sex', 'male')->value('reviewed_by')));

        $row = $this->asSystem(fn () => DB::table('clinical_signoffs')->where('company_id', $this->lab['company']->id)->first());
        $this->assertSame('department', $row->scope);
        $this->assertSame($this->lab['hem']->id, $row->department_id);
        $this->assertSame($this->pathologist()->id, $row->signed_by);
        $this->assertSame(3, $row->ranges_signed);
        $this->assertSame('Reviewed against our analyser inserts', $row->note);
        $this->assertSame(32, strlen($row->catalog_hash));

        $audit = $this->asSystem(fn () => DB::table('audit_logs')->where('company_id', $this->lab['company']->id)->where('auditable_id', $row->id)->first());
        $this->assertNotNull($audit, 'sign-off is written to the audit log');
        $this->assertStringContainsString('clinical_signoff', (string) $audit->new_values);

        $this->expectException(\LogicException::class);   // the sign-off record is append-only
        $this->asSystem(fn () => ClinicalSignoff::query()->firstOrFail()->update(['note' => 'x']));
    }

    public function test_sign_off_all_covers_templates_too_and_needs_a_pathologist(): void
    {
        $this->unreview();
        $this->asSystem(fn () => $this->ins('narrative_templates', ['company_id' => $this->lab['company']->id, 'department_id' => null, 'code' => 'USG1', 'name' => 'Abdomen', 'modality' => 'ultrasound', 'review_status' => 'needs_review']));

        $page = $this->as($this->pathologist())->getJson('/settings/clinical-signoff')->json();
        $this->assertSame(1, $page['totals']['templates_unreviewed']);
        $this->assertContains('No department', collect($page['departments'])->pluck('name')->all());

        $this->as($this->pathologist())->postJson('/settings/clinical-signoff', ['scope' => 'department'])->assertUnprocessable();   // department needed
        $r = $this->as($this->pathologist())->postJson('/settings/clinical-signoff', ['scope' => 'all'])->assertCreated();
        $r->assertJsonPath('signed.ranges', 4)->assertJsonPath('signed.templates', 1)->assertJsonPath('totals.ranges_unreviewed', 0)->assertJsonPath('totals.templates_unreviewed', 0);
        $this->assertSame('reviewed', $this->asSystem(fn () => DB::table('narrative_templates')->where('code', 'USG1')->value('review_status')));
        $this->assertTrue($r->json('matches_last_signoff'));
    }

    public function test_editing_a_reviewed_range_invalidates_only_that_row(): void
    {
        $this->unreview();
        $this->as($this->pathologist())->postJson('/settings/clinical-signoff', ['scope' => 'all'])->assertCreated();
        $signed = $this->as($this->pathologist())->getJson('/settings/clinical-signoff')->json('catalog_hash');

        // any code path (editor, import, raw SQL): the database resets the changed row only
        $this->asSystem(fn () => DB::table('reference_ranges')->where('parameter_id', $this->lab['params']['wbc'])->update(['high' => 11]));
        $this->assertSame('needs_review', $this->rangeStatus('wbc'));
        $this->assertNull($this->rangeStatus('hb'));
        $this->assertNull($this->rangeStatus('glu'));
        $this->assertNull($this->asSystem(fn () => DB::table('reference_ranges')->where('parameter_id', $this->lab['params']['wbc'])->value('reviewed_by')));

        // a critical limit is part of the same row: same treatment
        $this->asSystem(fn () => DB::table('reference_ranges')->where('parameter_id', $this->lab['params']['glu'])->update(['critical_high' => 450]));
        $this->assertSame('needs_review', $this->rangeStatus('glu'));

        // a non-clinical column does not invalidate
        $this->asSystem(fn () => DB::table('reference_ranges')->where('parameter_id', $this->lab['params']['hb'])->update(['updated_at' => now()]));
        $this->assertNull($this->rangeStatus('hb'));

        $page = $this->as($this->pathologist())->getJson('/settings/clinical-signoff')->assertJsonPath('totals.ranges_unreviewed', 2)->assertJsonPath('matches_last_signoff', false)->json();
        $this->assertNotSame($signed, $page['catalog_hash']);
    }

    public function test_a_reviewed_template_goes_back_to_review_when_its_wording_changes(): void
    {
        $id = $this->asSystem(fn () => $this->ins('narrative_templates', ['company_id' => $this->lab['company']->id, 'code' => 'XR1', 'name' => 'Chest', 'modality' => 'xray', 'review_status' => 'needs_review']));
        $this->as($this->pathologist())->postJson('/settings/clinical-signoff', ['scope' => 'unassigned'])->assertCreated()->assertJsonPath('signed.templates', 1);
        $this->assertSame('reviewed', $this->asSystem(fn () => DB::table('narrative_templates')->where('id', $id)->value('review_status')));

        $this->asSystem(fn () => $this->ins('narrative_template_sections', ['company_id' => $this->lab['company']->id, 'template_id' => $id, 'key' => 'lungs', 'title' => 'Lungs']));
        $this->assertSame('needs_review', $this->asSystem(fn () => DB::table('narrative_templates')->where('id', $id)->value('review_status')));
    }

    // ------------------------------------------------------------------ the sheet

    private function orderFor(array $tests = ['hb']): array
    {
        $p = $this->patient($this->lab, ['sex' => 'male']);
        $items = array_map(fn ($k) => ['type' => 'test', 'id' => $this->lab[$k]->id], $tests);
        $o = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $p->id, 'items' => $items])->assertCreated()->json('data.order.id');

        return ['order' => $o, 'patient' => $p->id];
    }

    private function enterHb(string $order, string $value = '14'): void
    {
        $item = $this->asSystem(fn () => (string) DB::table('order_items')->where('order_id', $order)->value('id'));
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$order}/results", ['entries' => [['order_item_id' => $item, 'parameter_id' => $this->lab['params']['hb'], 'value' => $value]]])->assertOk();
    }

    public function test_the_result_sheet_marks_rows_that_use_an_unreviewed_range_until_it_is_signed_off(): void
    {
        $o = $this->orderFor(['hb', 'glu']);
        $this->unreview('hb');

        $sheet = $this->as($this->lab['tech'])->getJson("/lab/orders/{$o['order']}/results")->assertOk()->json('sheet');
        $rows = collect($sheet['departments'])->flatMap(fn ($d) => $d['sections'])->flatMap(fn ($s) => $s['rows'])->keyBy('code');
        $this->assertTrue($rows['HB']['reference']['unreviewed']);
        $this->assertFalse($rows['GLU']['reference']['unreviewed']);
        $this->assertSame(1, $sheet['range_review']['unreviewed']);
        $this->assertFalse($sheet['range_review']['blocking']);

        // the snapshot on a saved result keeps pointing at the range that was used
        $this->enterHb($o['order']);
        $this->assertTrue($this->as($this->lab['tech'])->getJson("/lab/orders/{$o['order']}/results")->json('sheet.range_review.unreviewed') >= 1);

        $this->as($this->pathologist())->postJson('/settings/clinical-signoff', ['scope' => 'all'])->assertCreated();
        $after = $this->as($this->lab['tech'])->getJson("/lab/orders/{$o['order']}/results")->json('sheet');
        $this->assertSame(0, $after['range_review']['unreviewed']);
    }

    // ------------------------------------------------------------------ the approval block

    private function readyToApprove(string $order, string $value = '14'): void
    {
        $this->enterHb($order, $value);
        $this->as($this->pathologist())->postJson("/lab/orders/{$order}/results/verify")->assertOk();
    }

    public function test_approval_is_not_blocked_by_default_but_the_sheet_still_warns(): void
    {
        $o = $this->orderFor();
        $this->unreview('hb');
        $this->readyToApprove($o['order']);

        $this->as($this->pathologist())->postJson("/lab/orders/{$o['order']}/results/approve")->assertOk()->assertJsonPath('data.approved', 1);
    }

    public function test_with_the_block_on_approval_fails_naming_the_parameter_until_the_range_is_signed_off(): void
    {
        $o = $this->orderFor();
        $this->unreview('hb');
        $this->readyToApprove($o['order']);
        $this->as($this->lab['owner'])->putJson('/settings/clinical-signoff/block', ['enabled' => true])->assertOk()->assertJsonPath('block_unreviewed_ranges', true);
        $this->as($this->pathologist())->putJson('/settings/clinical-signoff/block', ['enabled' => false])->assertForbidden();   // the owner's switch

        $r = $this->as($this->pathologist())->postJson("/lab/orders/{$o['order']}/results/approve")->assertStatus(422)->assertJsonPath('reason', 'range_unreviewed');
        $this->assertStringContainsString('Hemoglobin', $r->json('message'));
        $this->assertStringContainsString('Hemoglobin', $r->json('context.parameters.0.parameter'));
        $this->assertSame('verified', $this->asSystem(fn () => DB::table('results')->where('parameter_id', $this->lab['params']['hb'])->value('status')), 'nothing was approved');

        // the sheet tells the verifier that approval is blocked
        $this->assertTrue($this->as($this->pathologist())->getJson("/lab/orders/{$o['order']}/results")->json('sheet.range_review.blocking'));

        $this->as($this->pathologist())->postJson('/settings/clinical-signoff', ['scope' => 'all'])->assertCreated();
        $this->as($this->pathologist())->postJson("/lab/orders/{$o['order']}/results/approve")->assertOk()->assertJsonPath('data.approved', 1);
    }

    public function test_the_block_covers_every_branch_and_can_be_switched_off_again_from_a_branch(): void
    {
        $this->withSession(['current_branch_id' => (string) $this->lab['branch']->id]);
        $rows = fn () => $this->asSystem(fn () => DB::table('settings')->where('company_id', $this->lab['company']->id)->where('key', ClinicalSignoffService::BLOCK_SETTING)->get(['branch_id', 'value'])
            ->map(fn ($r) => [$r->branch_id, json_decode($r->value)])->all());

        foreach ([true, false, true] as $on) {
            $this->as($this->lab['owner'])->putJson('/settings/clinical-signoff/block', ['enabled' => $on])->assertOk()->assertJsonPath('block_unreviewed_ranges', $on);
            $this->assertSame([[null, $on]], $rows(), 'one company-wide row');
        }
    }

    public function test_the_migration_moves_a_branch_block_to_the_company_and_keeps_it_on(): void
    {
        $company = $this->lab['company']->id;
        $row = fn (?string $branch, string $key, mixed $value, int $age) => DB::table('settings')->insert(['id' => (string) Str::uuid7(), 'company_id' => $company, 'branch_id' => $branch,
            'group' => 'x', 'key' => $key, 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()->subDays($age)]);

        $this->asSystem(function () use ($company, $row): void {
            DB::table('settings')->where('company_id', $company)->whereIn('key', [ClinicalSignoffService::BLOCK_SETTING, 'print.default_format'])->delete();
            $row(null, ClinicalSignoffService::BLOCK_SETTING, false, 1);
            $row($this->lab['branch']->id, ClinicalSignoffService::BLOCK_SETTING, true, 5);
            $row($this->lab['branch']->id, 'print.default_format', 'a5', 1);

            (require database_path('migrations/2027_01_25_000001_make_lab_wide_settings_company_wide.php'))->up();

            $this->assertSame([null, 'true'], array_values((array) DB::table('settings')->where('company_id', $company)->where('key', ClinicalSignoffService::BLOCK_SETTING)->sole(['branch_id', 'value'])));
            $this->assertSame([null, '"a5"'], array_values((array) DB::table('settings')->where('company_id', $company)->where('key', 'print.default_format')->sole(['branch_id', 'value'])));
        });
    }

    public function test_a_range_edited_after_sign_off_blocks_again(): void
    {
        $o = $this->orderFor();
        $this->as($this->pathologist())->postJson('/settings/clinical-signoff', ['scope' => 'all'])->assertCreated();
        $this->as($this->lab['owner'])->putJson('/settings/clinical-signoff/block', ['enabled' => true])->assertOk();
        $this->readyToApprove($o['order']);

        $this->asSystem(fn () => DB::table('reference_ranges')->where('parameter_id', $this->lab['params']['hb'])->where('sex', 'male')->update(['critical_low' => 6]));
        $this->as($this->pathologist())->postJson("/lab/orders/{$o['order']}/results/approve")->assertStatus(422)->assertJsonPath('reason', 'range_unreviewed');
    }

    public function test_the_company_default_is_off_and_the_installer_default_follows_the_environment(): void
    {
        $this->assertFalse($this->inLab($this->lab, fn () => ClinicalSignoffService::blockEnabled()));
        $this->assertFalse(config('lab.defaults')['results.block_unreviewed_ranges']);
        $this->inLab($this->lab, fn () => Setting::put('results', ClinicalSignoffService::BLOCK_SETTING, true));
        $this->assertTrue($this->inLab($this->lab, fn () => ClinicalSignoffService::blockEnabled()));
    }

    // ------------------------------------------------------------------ the printed report

    private function reportWithRange(string $condition): array
    {
        $this->signatureProfile($this->lab, $this->lab['owner']);
        $x = $this->orderWithApprovedCbc($this->lab);
        $cid = $this->lab['company']->id;
        $this->asSystem(function () use ($x, $cid, $condition) {
            $hb = DB::table('test_parameters')->where('test_id', $x['test']->id)->where('code', 'HB')->value('id');
            $range = $this->ins('reference_ranges', ['company_id' => $cid, 'parameter_id' => $hb, 'sex' => 'any', 'low' => 12, 'high' => 15, 'critical_low' => 7, 'critical_high' => 20, 'condition' => $condition === 'needs_review' ? 'needs_review' : null]);
            DB::table('results')->where('order_item_id', $x['item'])->where('parameter_id', $hb)->update(['reference_range_id' => $range]);
        });

        return $x;
    }

    public function test_the_printed_report_carries_the_footer_only_while_a_used_range_is_unreviewed(): void
    {
        $x = $this->reportWithRange('needs_review');
        $report = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalize($x['order'], $this->lab['owner']));
        $text = fn () => $this->pdfText($this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->pdf($report->refresh())));

        $this->assertStringContainsString('Some reference ranges in this report have not been clinically reviewed by the laboratory', preg_replace('/\s+/', ' ', $text()));

        $this->as($this->pathologist())->postJson('/settings/clinical-signoff', ['scope' => 'all'])->assertCreated();
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->regenerate($report->refresh()));
        $this->assertStringNotContainsString('have not been clinically reviewed', preg_replace('/\s+/', ' ', $text()));
    }

    public function test_the_footer_is_bilingual_and_absent_for_reviewed_ranges(): void
    {
        $x = $this->reportWithRange('needs_review');
        $doc = fn () => $this->inLab($this->lab, fn () => app(ReportEngine::class)->render($x['order'], ['status' => 'draft', 'include_unapproved' => true, 'verify_url' => null]));

        $this->assertTrue($doc()['doc']['ranges_unreviewed']);
        // The document view renders the Urdu line in an RTL cell (full-page rendering needs the whole branding bundle, so assert the template).
        $tpl = (string) file_get_contents(resource_path('views/reports/pdf/document.blade.php'));
        $block = substr($tpl, (int) strpos($tpl, 'ranges-unreviewed'));
        $this->assertStringContainsString('dir="rtl"', $block);
        $this->assertStringContainsString('class="ur"', $block);
        $this->assertStringContainsString('FOOTER_UR', $block);
        $this->assertSame(1, preg_match('/\p{Arabic}/u', ClinicalSignoffService::FOOTER_UR), 'the Urdu footer is Urdu text');
        $this->assertStringContainsString('Some reference ranges in this report have not been clinically reviewed by the laboratory', ClinicalSignoffService::FOOTER_EN);

        $this->as($this->pathologist())->postJson('/settings/clinical-signoff', ['scope' => 'all'])->assertCreated();
        $this->assertFalse($doc()['doc']['ranges_unreviewed']);
    }

    public function test_the_report_is_not_issued_while_blocked_and_an_unreviewed_range_is_used(): void
    {
        $x = $this->reportWithRange('needs_review');
        $this->inLab($this->lab, fn () => Setting::put('results', ClinicalSignoffService::BLOCK_SETTING, true));

        try {
            $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalize($x['order'], $this->lab['owner']));
            $this->fail('expected a LabRuleViolation');
        } catch (LabRuleViolation $e) {
            $this->assertSame('range_unreviewed', $e->reason);
            $this->assertStringContainsString('Hemoglobin', $e->getMessage());
        }
        $this->assertSame(0, $this->countRows('reports', $this->lab['company']->id));
    }

    // ------------------------------------------------------------------ pregnancy context (structure only)

    public function test_a_pregnancy_range_is_ignored_for_everyone_else_and_never_shipped_with_values(): void
    {
        $general = (object) ['id' => 'g', 'sex' => 'female', 'age_min_days' => 0, 'age_max_days' => null, 'low' => 12, 'high' => 15, 'effective_from' => '2000-01-01', 'effective_to' => null, 'deleted_at' => null, 'context' => 'general'];
        $preg = (object) ['id' => 'p', 'sex' => 'female', 'age_min_days' => 0, 'age_max_days' => null, 'low' => 1, 'high' => 2, 'effective_from' => '2000-01-01', 'effective_to' => null, 'deleted_at' => null, 'context' => 'pregnancy'];

        $this->assertSame('g', ReferenceRangeSelector::select([$general, $preg], 'female', 9000)->id);
        $this->assertSame('g', ReferenceRangeSelector::select([$general, $preg], 'female', 9000, null, false)->id);
        $this->assertSame('p', ReferenceRangeSelector::select([$general, $preg], 'female', 9000, null, true)->id);
        $this->assertSame('g', ReferenceRangeSelector::select([$general], 'female', 9000, null, true)->id, 'a pregnant patient with no pregnancy range keeps the general one');

        $this->assertSame(0, DB::table('reference_ranges')->where('context', 'pregnancy')->count(), 'no pregnancy values are seeded');
        $this->assertSame('general', DB::table('reference_ranges')->first()->context ?? 'general');
    }

    public function test_pregnancy_and_general_ranges_of_the_same_band_can_coexist(): void
    {
        $cid = $this->lab['company']->id;
        $this->asSystem(function () use ($cid) {
            $hb = $this->lab['params']['hb'];
            $this->ins('reference_ranges', ['company_id' => $cid, 'parameter_id' => $hb, 'sex' => 'female', 'age_min_days' => 4380, 'low' => 11, 'high' => 14, 'context' => 'pregnancy']);
        });
        $this->assertSame(1, $this->asSystem(fn () => DB::table('reference_ranges')->where('context', 'pregnancy')->count()));
        $this->expectException(QueryException::class);
        $this->asSystem(fn () => $this->ins('reference_ranges', ['company_id' => $cid, 'parameter_id' => $this->lab['params']['hb'], 'sex' => 'female', 'age_min_days' => 4380, 'low' => 10, 'high' => 13, 'context' => 'pregnancy']));
    }
}
