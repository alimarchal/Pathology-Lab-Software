<?php

namespace Tests\Feature\Results;

use App\Exceptions\LabRuleViolation;
use App\Models\Catalog\Test as CatalogTest;
use App\Models\Lab\Department;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Models\Platform\BrandingProfile;
use App\Models\User;
use App\Services\Reports\ReportDataBuilder;
use App\Services\Reports\ReportRenderer;
use App\Services\Reports\SampleReports;
use App\Services\Results\ResultEntryService;
use App\Services\Results\ResultSheetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/**
 * Result entry "not performed" (switch a parameter off for one order line with a reason) and the print rules: only parameters with a value print,
 * a heading or a section without a printed child never prints, unconfirmed narrative defaults never print. Same builder for split and combined
 * reports, all layout presets and pre-printed paper.
 */
class NotPerformedAndPrintRulesTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->createLab('Skip Lab');
    }

    private function actAs(User $u): void
    {
        $this->actingAs($u);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->lab['company']->id);
        $u->unsetRelation('roles')->unsetRelation('permissions');
    }

    /** @return array{order: Order, item: string, test: CatalogTest, p: array<string, string>} a lab line: Hb (numeric), Colour (text with default), Reaction (text with default) */
    private function openLine(): array
    {
        $cid = $this->lab['company']->id;

        return $this->asSystem(function () use ($cid) {
            $patient = Patient::factory()->forBranch($this->lab['branch'])->create(['name' => 'Sana Malik', 'sex' => 'female', 'dob' => '1992-03-04']);
            $order = Order::factory()->forBranch($this->lab['branch'])->create(['patient_id' => $patient->id]);
            $dept = Department::factory()->state(['company_id' => $cid])->create(['code' => 'CP'.random_int(100, 999), 'name' => 'Clinical Pathology']);
            $test = CatalogTest::factory()->state(['company_id' => $cid, 'department_id' => $dept->id])->create(['name' => 'Urine R/E', 'code' => 'URE'.random_int(100, 999)]);
            $item = $this->ins('order_items', ['company_id' => $cid, 'order_id' => $order->id, 'item_type' => 'test', 'test_id' => $test->id, 'list_price' => 300, 'status' => 'pending']);
            $p = [];
            foreach ([['HB', 'Hemoglobin', 'numeric', null, 1], ['COL', 'Colour', 'text', 'Pale yellow', 2], ['REA', 'Reaction', 'text', 'Acidic', 3]] as [$code, $name, $type, $def, $sort]) {
                $p[$code] = $this->ins('test_parameters', ['company_id' => $cid, 'test_id' => $test->id, 'kind' => 'parameter', 'code' => $code, 'name' => $name, 'result_type' => $type,
                    'decimals' => $type === 'numeric' ? 1 : null, 'sort_order' => $sort, 'allow_default' => $def !== null, 'default_value' => $def]);
            }

            return ['order' => $order, 'item' => $item, 'test' => $test, 'p' => $p];
        });
    }

    private function rowOf(array $sheet, string $code): array
    {
        foreach ($sheet['departments'] as $d) {
            foreach ($d['sections'] as $s) {
                foreach ($s['rows'] as $r) {
                    if (($r['code'] ?? null) === $code) {
                        return $r;
                    }
                }
            }
        }
        $this->fail("row $code not on the sheet");
    }

    private function sheet(Order $order, User $u): array
    {
        return $this->inLab($this->lab, fn () => app(ResultSheetService::class)->load($order, $u));
    }

    public function test_sheet_prefills_defaults_and_not_performed_parameter_is_switched_off_without_reselecting_tests(): void
    {
        $tech = $this->staff($this->lab, 'Technician');
        $x = $this->openLine();
        $this->actAs($tech);

        $this->inLab($this->lab, fn () => app(ResultSheetService::class)->prefillDefaults($x['order'], $tech));
        $this->assertSame(2, DB::table('results')->where('order_item_id', $x['item'])->where('status', 'draft')->count(), 'both qualitative defaults are prefilled as drafts');

        $r = $this->inLab($this->lab, fn () => app(ResultEntryService::class)->setNotPerformed($x['order'], $x['item'], $x['p']['REA'], true, 'Sample volume too small', $tech));
        $this->assertSame(['not_performed' => true, 'discarded' => true], $r);
        $this->assertSame(0, DB::table('results')->where('order_item_id', $x['item'])->where('parameter_id', $x['p']['REA'])->count(), 'the prefilled draft is discarded');

        $row = $this->rowOf($this->sheet($x['order'], $tech), 'REA');
        $this->assertSame('Sample volume too small', $row['not_performed']['reason']);
        $this->assertNull($row['default_value'], 'a switched-off parameter is never offered a default');
        $this->assertNull($this->rowOf($this->sheet($x['order'], $tech), 'COL')['not_performed']);

        // the default is not re-created by prefill or "all normal"
        $this->inLab($this->lab, fn () => app(ResultSheetService::class)->prefillDefaults($x['order'], $tech));
        $this->inLab($this->lab, fn () => app(ResultEntryService::class)->allNormal($x['order'], $x['item'], $tech));
        $this->assertSame(0, DB::table('results')->where('order_item_id', $x['item'])->where('parameter_id', $x['p']['REA'])->count());

        // switching it back on needs no reason and restores the default offer
        $this->inLab($this->lab, fn () => app(ResultEntryService::class)->setNotPerformed($x['order'], $x['item'], $x['p']['REA'], false, null, $tech));
        $this->assertNull($this->rowOf($this->sheet($x['order'], $tech), 'REA')['not_performed']);
        $this->assertSame('Acidic', $this->rowOf($this->sheet($x['order'], $tech), 'REA')['default_value']);
    }

    public function test_a_reason_is_required_and_a_typed_value_always_wins(): void
    {
        $tech = $this->staff($this->lab, 'Technician');
        $x = $this->openLine();
        $this->actAs($tech);
        $svc = fn () => app(ResultEntryService::class);

        try {
            $this->inLab($this->lab, fn () => $svc()->setNotPerformed($x['order'], $x['item'], $x['p']['HB'], true, '  ', $tech));
            $this->fail('a reason is required');
        } catch (LabRuleViolation $e) {
            $this->assertSame('reason_required', $e->reason);
        }

        $this->inLab($this->lab, fn () => $svc()->setNotPerformed($x['order'], $x['item'], $x['p']['HB'], true, 'Analyzer down', $tech));
        $this->inLab($this->lab, fn () => $svc()->save($x['order'], $tech, [['order_item_id' => $x['item'], 'parameter_id' => $x['p']['HB'], 'value' => '12.4']]));

        $this->assertSame(0, DB::table('result_skips')->where('order_item_id', $x['item'])->count(), 'typing a value removes the switch');
        $this->assertSame('12.4', DB::table('results')->where('order_item_id', $x['item'])->where('parameter_id', $x['p']['HB'])->value('value_text'));
    }

    public function test_not_performed_values_never_block_approval_and_the_line_completes(): void
    {
        $tech = $this->staff($this->lab, 'Technician');
        $path = $this->staff($this->lab, 'Pathologist');
        $x = $this->openLine();
        $this->actAs($tech);
        $svc = fn () => app(ResultEntryService::class);

        $this->inLab($this->lab, fn () => app(ResultSheetService::class)->prefillDefaults($x['order'], $tech));
        $this->inLab($this->lab, fn () => $svc()->save($x['order'], $tech, [['order_item_id' => $x['item'], 'parameter_id' => $x['p']['HB'], 'value' => '13.1']]));
        $this->inLab($this->lab, fn () => $svc()->confirmSection($x['order'], $x['item'], $tech));
        $this->inLab($this->lab, fn () => $svc()->setNotPerformed($x['order'], $x['item'], $x['p']['REA'], true, 'Not requested by doctor', $tech));
        // a parameter that was never touched and is not entered must not block either
        $this->assertSame(2, DB::table('results')->where('order_item_id', $x['item'])->count());

        $this->actAs($path);
        $this->assertSame(2, $this->inLab($this->lab, fn () => $svc()->verify($x['order'], $path))['verified']);
        $out = $this->inLab($this->lab, fn () => $svc()->approve($x['order'], $path));
        $this->assertSame(2, $out['approved']);
        $this->assertSame('approved', DB::table('order_items')->where('id', $x['item'])->value('status'));
    }

    public function test_a_released_value_cannot_be_switched_off_except_by_amendment(): void
    {
        $tech = $this->staff($this->lab, 'Technician');
        $x = $this->orderWithApprovedCbc($this->lab);
        $pid = DB::table('test_parameters')->where('test_id', $x['test']->id)->where('code', 'PLT')->value('id');
        $this->actAs($tech);

        try {
            $this->inLab($this->lab, fn () => app(ResultEntryService::class)->setNotPerformed($x['order'], $x['item'], $pid, true, 'oops', $tech));
            $this->fail('released value is frozen');
        } catch (LabRuleViolation $e) {
            $this->assertSame('use_amend', $e->reason);
        }
    }

    // ---------------------------------------------------------------- printed report

    /** An approved lab report with: Hb 10.9, WBC 17.9 (critical), PLT 250, a blank row, an explicit 'Not detected', an orphan heading and a fully blank second test. */
    private function messyVisit(): array
    {
        $x = $this->orderWithApprovedCbc($this->lab);
        $cid = $this->lab['company']->id;
        $by = $this->lab['owner'];

        $this->asSystem(function () use ($x, $cid, $by) {
            $mk = fn (string $item, string $pid, ?string $text) => $this->ins('results', [
                'company_id' => $cid, 'order_item_id' => $item, 'parameter_id' => $pid, 'value_text' => $text, 'status' => 'approved', 'entered_by' => $by->id, 'entered_at' => now()->subHour(),
                'verified_by' => $by->id, 'verified_at' => now()->subMinutes(30), 'approved_by' => $by->id, 'approved_at' => now()->subMinutes(10),
            ]);
            $h2 = $this->ins('test_parameters', ['company_id' => $cid, 'test_id' => $x['test']->id, 'kind' => 'heading', 'code' => 'H2', 'name' => 'Orphan Heading', 'sort_order' => 5]);
            $blank = $this->ins('test_parameters', ['company_id' => $cid, 'test_id' => $x['test']->id, 'parent_id' => $h2, 'kind' => 'parameter', 'code' => 'BLK', 'name' => 'Blank Param', 'result_type' => 'text', 'sort_order' => 6]);
            $nd = $this->ins('test_parameters', ['company_id' => $cid, 'test_id' => $x['test']->id, 'kind' => 'parameter', 'code' => 'MP', 'name' => 'Malaria Parasite', 'result_type' => 'text', 'sort_order' => 7]);
            $mk($x['item'], $blank, '');
            $mk($x['item'], $nd, 'Not detected');

            // second test (own category): approved but every value blank
            $dept = Department::factory()->state(['company_id' => $cid])->create(['code' => 'CHM'.random_int(100, 999), 'name' => 'Chemistry Ward']);
            $t2 = CatalogTest::factory()->state(['company_id' => $cid, 'department_id' => $dept->id])->create(['name' => 'Empty Panel', 'code' => 'EMP'.random_int(100, 999)]);
            $i2 = $this->ins('order_items', ['company_id' => $cid, 'order_id' => $x['order']->id, 'item_type' => 'test', 'test_id' => $t2->id, 'list_price' => 100, 'status' => 'approved']);
            $p2 = $this->ins('test_parameters', ['company_id' => $cid, 'test_id' => $t2->id, 'kind' => 'parameter', 'code' => 'E1', 'name' => 'Empty One', 'result_type' => 'text', 'sort_order' => 1]);
            $mk($i2, $p2, '  ');
        });

        return $x;
    }

    private function names(array $doc): array
    {
        $out = [];
        foreach ($doc['sections'] as $s) {
            foreach ($s['rows'] ?? [] as $r) {
                $out[] = $r['type'] === 'heading' ? '#'.$r['text'] : $r['name'];
            }
        }

        return $out;
    }

    public function test_only_parameters_with_a_value_print_and_empty_headings_and_sections_vanish(): void
    {
        $x = $this->messyVisit();
        $doc = $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order']));

        $this->assertCount(1, $doc['sections'], 'the all-blank second test and its category never print');
        $this->assertSame(['#Hemoglobin', 'Hemoglobin (Hb)', 'Total WBC count', 'Platelet count', 'Malaria Parasite'], $this->names($doc));
        $this->assertNotContains('#Orphan Heading', $this->names($doc));
        $this->assertNotContains('Blank Param', $this->names($doc));
        $mp = collect($doc['sections'][0]['rows'])->firstWhere('name', 'Malaria Parasite');
        $this->assertSame('Not detected', $mp['value'], 'an explicit "not detected" is a result and prints');
    }

    public function test_split_reports_follow_the_same_rule(): void
    {
        $x = $this->messyVisit();
        $blankItem = DB::table('order_items')->where('order_id', $x['order']->id)->where('id', '<>', $x['item'])->value('id');
        $doc = $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order'], ['item_ids' => [$blankItem]]));
        $this->assertSame([], $doc['sections'], 'a split report made only of blank lines has nothing to print');

        $doc = $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order'], ['item_ids' => [$x['item']]]));
        $this->assertNotContains('Blank Param', $this->names($doc));
    }

    public function test_rendered_pdf_on_every_preset_and_preprinted_paper_omits_blank_rows(): void
    {
        $x = $this->messyVisit();
        $doc = $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($x['order']));

        foreach ([...BrandingProfile::PRESETS, 'preprinted'] as $preset) {
            $style = $preset === 'preprinted'
                ? SampleReports::style(['letterhead_mode' => 'blank_preprinted', 'reserved_top_mm' => 40, 'reserved_bottom_mm' => 25])
                : SampleReports::style(['preset' => $preset]);
            $text = preg_replace('/\s+/', ' ', $this->pdfText(app(ReportRenderer::class)->render($doc, $style)['pdf'])) ?? '';

            $this->assertStringContainsString('Malaria Parasite', $text, $preset);
            $this->assertStringContainsString('Not detected', $text, $preset);
            $this->assertStringContainsString('Platelet count', $text, $preset);
            $this->assertStringNotContainsString('Blank Param', $text, $preset);
            $this->assertStringNotContainsString('Orphan Heading', $text, $preset);
            $this->assertStringNotContainsString('Empty Panel', $text, $preset);
            $this->assertStringNotContainsString('Empty One', $text, $preset);
        }
    }

    // ---------------------------------------------------------------- narrative reports

    private function narrativeVisit(array $sections, ?string $impression, string $modality = 'imaging'): Order
    {
        $cid = $this->lab['company']->id;
        $by = $this->lab['owner'];

        return $this->asSystem(function () use ($cid, $by, $sections, $impression) {
            $patient = Patient::factory()->forBranch($this->lab['branch'])->create(['name' => 'Omar Siddiqui', 'sex' => 'male', 'dob' => '1980-01-01']);
            $order = Order::factory()->forBranch($this->lab['branch'])->create(['patient_id' => $patient->id]);
            $dept = Department::factory()->state(['company_id' => $cid])->create(['code' => 'RAD'.random_int(100, 999), 'name' => 'Radiology']);
            $test = CatalogTest::factory()->state(['company_id' => $cid, 'department_id' => $dept->id])->create(['name' => 'Ultrasound Abdomen', 'code' => 'USG'.random_int(100, 999), 'kind' => 'imaging']);
            $item = $this->ins('order_items', ['company_id' => $cid, 'order_id' => $order->id, 'item_type' => 'test', 'test_id' => $test->id, 'list_price' => 1500, 'status' => 'approved']);
            $this->ins('narrative_results', [
                'company_id' => $cid, 'order_item_id' => $item, 'sections' => json_encode($sections), 'impression' => $impression, 'status' => 'approved',
                'entered_by' => $by->id, 'entered_at' => now()->subHour(), 'verified_by' => $by->id, 'verified_at' => now()->subMinutes(30), 'approved_by' => $by->id, 'approved_at' => now()->subMinutes(10),
            ]);

            return $order;
        });
    }

    public function test_narrative_prints_only_confirmed_non_empty_sections(): void
    {
        $order = $this->narrativeVisit([
            ['key' => 'liver', 'title' => 'Liver', 'field_type' => 'text', 'value' => 'Normal size.', 'is_default' => true],        // unconfirmed default
            ['key' => 'spleen', 'title' => 'Spleen', 'field_type' => 'text', 'value' => ''],                                        // empty optional
            ['key' => 'gb', 'title' => 'Gall bladder', 'field_type' => 'text', 'value' => null, 'default_text' => 'Normal.'],       // template proposal only
            ['key' => 'kidney', 'title' => 'Right kidney', 'field_type' => 'text', 'value' => 'Cortical cyst 2 cm.', 'is_default' => false],
            ['key' => 'cbd', 'title' => 'CBD', 'field_type' => 'measurement', 'value' => '4', 'unit' => 'mm'],
        ], 'Right renal cyst.');

        $doc = $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($order));
        $titles = array_column($doc['sections'][0]['blocks'], 'title');
        $this->assertSame(['Right kidney', 'CBD'], $titles);
        $this->assertSame('Right renal cyst.', $doc['sections'][0]['impression']);

        $text = $this->pdfText(app(ReportRenderer::class)->render($doc, SampleReports::style(['preset' => 'modern']))['pdf']);
        $this->assertStringContainsString('Cortical cyst', $text);
        $this->assertStringNotContainsString('Spleen', $text);
        $this->assertStringNotContainsString('Gall bladder', $text);
        $this->assertStringNotContainsString('Normal size', $text);
    }

    public function test_culture_report_never_prints_an_unconfirmed_default_or_an_empty_report(): void
    {
        $order = $this->narrativeVisit([
            ['key' => 'specimen', 'title' => 'Specimen', 'field_type' => 'text', 'value' => 'Urine', 'is_default' => false],
            ['key' => 'growth', 'title' => 'Growth note', 'field_type' => 'text', 'value' => 'No growth after 48 hours', 'is_default' => true],
            ['key' => 'organisms', 'title' => 'Organisms', 'field_type' => 'table', 'value' => []],
            ['key' => 'sensitivity', 'title' => 'Sensitivity', 'field_type' => 'table', 'value' => null],
        ], 'Culture pending review.');

        $doc = $this->inLab($this->lab, fn () => app(ReportDataBuilder::class)->build($order));
        $this->assertSame('culture', $doc['sections'][0]['layout']);
        $this->assertSame(['Specimen'], array_column($doc['sections'][0]['facts'], 'label'));
        $this->assertSame([], $doc['sections'][0]['organisms']);
    }
}
