<?php

namespace Tests\Feature\Results;

use App\Models\Catalog\NarrativeTemplate;
use App\Models\Catalog\NarrativeTemplateSection;
use App\Models\Catalog\Test as CatalogTest;
use App\Models\Lab\Department;
use App\Models\Platform\Attachment;
use App\Models\Result\NarrativeResult;
use App\Models\Result\NarrativeResultAmendment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AssertsPostgresRejects;
use Tests\TestCase;

/** Structured narrative/imaging reports: template -> snapshot -> enter -> verify -> approve -> amend. */
class NarrativeReportTest extends TestCase
{
    use AssertsPostgresRejects, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->createLab('Imaging Lab');
    }

    private function template(): NarrativeTemplate
    {
        return $this->asSystem(function () {
            $dept = Department::factory()->state(['company_id' => $this->lab['company']->id])->create(['code' => 'RAD', 'name' => 'Radiology & Imaging']);
            $t = NarrativeTemplate::factory()->state(['company_id' => $this->lab['company']->id, 'department_id' => $dept->id])->create(['name' => 'Abdomen & Pelvis', 'impression_default' => 'No significant abnormality detected.']);
            foreach ([['liver', 'Liver', 'text', 'Normal in size and echotexture.', null, 10], ['cbd', 'CBD', 'measurement', '4', 'mm', 20], ['kidney', 'Kidneys', 'select', 'Normal', null, 30]] as [$key, $title, $type, $text, $unit, $order]) {
                NarrativeTemplateSection::factory()->state(['company_id' => $this->lab['company']->id, 'template_id' => $t->id])
                    ->create(['key' => $key, 'title' => $title, 'field_type' => $type, 'default_text' => $text, 'unit' => $unit, 'sort_order' => $order, 'options' => $type === 'select' ? ['Normal', 'Hydronephrosis'] : null]);
            }

            return $t;
        });
    }

    public function test_new_report_copies_the_template_as_a_snapshot_and_follows_the_approval_flow(): void
    {
        $template = $this->template();
        $radiologist = $this->staff($this->lab, 'Radiologist');
        $verifier = $this->staff($this->lab, 'Radiologist');
        $this->actingAs($radiologist);

        $test = $this->asSystem(fn () => CatalogTest::factory()->state(['company_id' => $this->lab['company']->id])->create(['kind' => 'imaging', 'narrative_template_id' => $template->id]));
        $this->assertTrue($test->fresh()->usesNarrativeReport());

        $item = $this->makeOrderItem($this->lab, null, $test);
        $report = NarrativeResult::startFromTemplate($item->id, $template->fresh());

        $this->assertSame('draft', $report->status);
        $this->assertSame(['liver', 'cbd', 'kidney'], array_column($report->sections, 'key'));
        $this->assertSame('Normal in size and echotexture.', $report->sections[0]['value']);
        $this->assertSame('No significant abnormality detected.', $report->impression);

        // later template edits never change the snapshot
        $this->asSystem(fn () => NarrativeTemplateSection::query()->where('template_id', $template->id)->where('key', 'liver')->update(['title' => 'Hepatic parenchyma']));
        $this->assertSame('Liver', $report->fresh()->sections[0]['title']);

        $sections = $report->sections;
        $sections[1]['value'] = '9';
        $report->update(['sections' => $sections, 'impression' => 'Mildly dilated CBD (9 mm).']);

        $report->markEntered($radiologist)->markVerified($verifier)->markApproved($radiologist);
        $this->assertSame('approved', $report->refresh()->status);
    }

    public function test_cannot_skip_states_and_an_impression_is_required_to_leave_draft(): void
    {
        $radiologist = $this->staff($this->lab, 'Radiologist');
        $this->actingAs($radiologist);
        $report = $this->asSystem(fn () => NarrativeResult::factory()->state(['company_id' => $this->lab['company']->id, 'order_item_id' => $this->makeOrderItem($this->lab)->id])->create())->refresh();

        try {
            $report->markApproved($radiologist);
            $this->fail('draft cannot be approved');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->assertPgRejects(fn () => DB::table('narrative_results')->where('id', $report->id)->update(['status' => 'entered', 'entered_by' => $radiologist->id, 'entered_at' => now(), 'impression' => '  ']), 'narrative_results_check');
    }

    public function test_released_report_is_frozen_and_only_changes_through_an_amendment(): void
    {
        $radiologist = $this->staff($this->lab, 'Radiologist');
        $this->actingAs($radiologist);
        $report = $this->asSystem(fn () => NarrativeResult::factory()->state(['company_id' => $this->lab['company']->id, 'order_item_id' => $this->makeOrderItem($this->lab)->id])->create())->refresh();
        $report->markEntered($radiologist)->markVerified($radiologist)->markApproved($radiologist);

        // raw edit of released text is refused by the database trigger
        $this->assertPgRejects(fn () => DB::table('narrative_results')->where('id', $report->id)->update(['impression' => 'Quietly rewritten']), 'can only be changed through an amendment');

        $oldSections = $report->sections;
        $new = $oldSections;
        $new[0]['value'] = 'Fatty liver grade I.';
        $report->amend($new, 'Fatty liver, grade I.', 'Radiologist re-review', $radiologist);

        $report->refresh();
        $this->assertSame('amended', $report->status);
        $this->assertSame('Fatty liver, grade I.', $report->impression);

        $amendment = NarrativeResultAmendment::query()->where('narrative_result_id', $report->id)->sole();
        $this->assertSame('Normal study.', $amendment->old_impression);
        $this->assertSame($oldSections, $amendment->old_sections);
        $this->assertSame('Radiologist re-review', $amendment->reason);

        // history is append-only in the database
        $this->assertPgRejects(fn () => DB::table('narrative_result_amendments')->where('id', $amendment->id)->update(['reason' => 'edited']), 'append-only');
    }

    public function test_critical_finding_needs_a_call_before_release(): void
    {
        $radiologist = $this->staff($this->lab, 'Radiologist');
        $this->actingAs($radiologist);
        $report = $this->asSystem(fn () => NarrativeResult::factory()->state(['company_id' => $this->lab['company']->id, 'order_item_id' => $this->makeOrderItem($this->lab)->id])->create(['is_critical' => true]))->refresh();
        $report->markEntered($radiologist)->markVerified($radiologist);

        $this->expectException(InvalidArgumentException::class);
        $report->markApproved($radiologist);
    }

    public function test_images_are_attachments_and_one_report_per_order_line(): void
    {
        $radiologist = $this->staff($this->lab, 'Radiologist');
        $this->actingAs($radiologist);
        $item = $this->makeOrderItem($this->lab);
        $report = $this->asSystem(fn () => NarrativeResult::factory()->state(['company_id' => $this->lab['company']->id, 'order_item_id' => $item->id])->create())->refresh();

        $report->attachments()->create(['collection' => 'images', 'disk' => 'phi', 'path' => 'imaging/a.jpg', 'original_name' => 'a.jpg', 'mime_type' => 'image/jpeg', 'size_bytes' => 10, 'caption' => 'Right kidney', 'sort_order' => 1, 'is_encrypted' => true]);

        $this->assertSame(1, Attachment::query()->where('attachable_id', $report->id)->where('collection', 'images')->count());
        $this->assertTrue($report->attachments()->first()->is_encrypted);

        $this->assertPgRejects(fn () => $this->asSystem(fn () => NarrativeResult::factory()->state(['company_id' => $this->lab['company']->id, 'order_item_id' => $item->id])->create()), 'narrative_results_order_item_id_key');
    }

    public function test_template_section_rules_and_tenant_pinning(): void
    {
        $t = $this->template();
        $other = $this->createLab('Other');

        $this->assertPgRejects(fn () => $this->asSystem(fn () => NarrativeTemplateSection::factory()->state(['company_id' => $this->lab['company']->id, 'template_id' => $t->id])->create(['field_type' => 'select', 'options' => null])), 'narrative_template_sections_check');
        $this->assertPgRejects(fn () => $this->asSystem(fn () => NarrativeTemplateSection::factory()->state(['company_id' => $this->lab['company']->id, 'template_id' => $t->id])->create(['key' => 'liver'])), 'narrative_template_sections_key_uq');
        $this->assertPgRejects(fn () => $this->asSystem(fn () => NarrativeTemplateSection::factory()->state(['company_id' => $other['company']->id, 'template_id' => $t->id])->create()), 'violates foreign key');
        // a lab test cannot carry a narrative template
        $this->assertPgRejects(fn () => $this->asSystem(fn () => CatalogTest::factory()->state(['company_id' => $this->lab['company']->id])->create(['kind' => 'lab', 'narrative_template_id' => $t->id])), 'tests_narrative_kind_chk');
    }

    public function test_templates_are_tenant_scoped(): void
    {
        $this->template();
        $other = $this->createLab('Other');

        $this->actingAs($other['owner']);
        $this->assertSame(0, NarrativeTemplate::query()->count());
        $this->actingAs($this->lab['owner']);
        $this->assertSame(1, NarrativeTemplate::query()->count());
    }
}
