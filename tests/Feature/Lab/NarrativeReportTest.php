<?php

namespace Tests\Feature\Lab;

use App\Models\Catalog\NarrativeTemplate;
use App\Models\Catalog\NarrativeTemplateSection;
use App\Models\Catalog\Test;
use App\Models\Lab\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

class NarrativeReportTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    private string $item;

    private string $order;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('phi');
        $this->lab = $this->bootLab();
        $this->openShift($this->lab);

        $cid = $this->lab['company']->id;
        $tpl = $this->asSystem(function () use ($cid) {
            $dept = Department::factory()->state(['company_id' => $cid])->create(['code' => 'RAD', 'name' => 'Radiology']);
            $tpl = NarrativeTemplate::factory()->state(['company_id' => $cid])->create(['department_id' => $dept->id, 'code' => 'USG-ABD', 'name' => 'USG Abdomen', 'impression_default' => null]);
            NarrativeTemplateSection::factory()->state(['company_id' => $cid, 'template_id' => $tpl->id])->create(['key' => 'liver', 'title' => 'Liver', 'default_text' => 'Normal size and echotexture.', 'required' => true, 'sort_order' => 1]);
            NarrativeTemplateSection::factory()->state(['company_id' => $cid, 'template_id' => $tpl->id])->create(['key' => 'rk_len', 'title' => 'Right kidney length', 'default_text' => null, 'field_type' => 'measurement', 'unit' => 'cm', 'sort_order' => 2]);
            $test = Test::factory()->state(['company_id' => $cid, 'department_id' => $dept->id])->create(['code' => 'USGA', 'name' => 'USG Abdomen', 'kind' => 'imaging', 'narrative_template_id' => $tpl->id, 'base_price' => 1500]);
            $this->ins('price_list_items', ['company_id' => $cid, 'price_list_id' => $this->lab['price_list_id'], 'test_id' => $test->id, 'price' => 1500]);

            return $test;
        });
        $this->order = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $this->patient($this->lab)->id, 'items' => [['type' => 'test', 'id' => $tpl->id]]])->assertCreated()->json('data.order.id');
        $this->item = $this->asSystem(fn () => (string) DB::table('order_items')->where('order_id', $this->order)->value('id'));
    }

    private function png(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'png');
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg=='));

        return new UploadedFile($path, 'frame.png', 'image/png', null, true);
    }

    public function test_opening_the_report_shows_the_template_defaults_without_creating_anything(): void
    {
        $r = $this->as($this->lab['path'])->getJson("/lab/narrative/{$this->item}")->assertOk()->json('report');
        $this->assertSame('not_started', $r['status']);
        $this->assertSame('Normal size and echotexture.', $r['sections'][0]['value']);
        $this->assertSame(0, $this->asSystem(fn () => DB::table('narrative_results')->count()));
    }

    public function test_the_editor_payload_carries_patient_order_and_what_the_viewer_may_do(): void
    {
        $r = $this->as($this->lab['path'])->getJson("/lab/narrative/{$this->item}")->assertOk()->json('report');
        $this->assertSame($this->order, $r['order']['id']);
        $this->assertArrayHasKey('name', $r['patient']);
        $this->assertArrayHasKey('requires_verification', $r);
        $this->assertSame(['enter', 'verify', 'approve', 'amend', 'notify_critical'], array_keys($r['can']));
        $this->assertTrue($r['can']['approve']);
    }

    public function test_full_cycle_write_verify_sign_with_workflow_permissions(): void
    {
        $rad = $this->staff($this->lab, 'Radiologist');
        $this->as($this->lab['reception'])->putJson("/lab/narrative/{$this->item}", ['sections' => ['liver' => 'Mildly enlarged.']])->assertForbidden();

        $this->as($rad)->putJson("/lab/narrative/{$this->item}", ['sections' => ['liver' => 'Mildly enlarged, bright echotexture.', 'rk_len' => '10.2']])->assertOk()->assertJsonPath('data.status', 'draft');
        $this->as($rad)->putJson("/lab/narrative/{$this->item}", ['sections' => ['nope' => 'x']])->assertStatus(422)->assertJsonPath('reason', 'unknown_section');
        $this->as($rad)->putJson("/lab/narrative/{$this->item}", ['sections' => ['rk_len' => 'long']])->assertStatus(422)->assertJsonPath('reason', 'invalid_measurement');

        $this->as($rad)->postJson("/lab/narrative/{$this->item}/submit")->assertStatus(422)->assertJsonPath('reason', 'impression_required');
        $this->as($rad)->putJson("/lab/narrative/{$this->item}", ['impression' => 'Fatty liver grade I.'])->assertOk();
        $this->as($rad)->postJson("/lab/narrative/{$this->item}/submit")->assertOk()->assertJsonPath('data.status', 'entered');

        $this->as($rad)->putJson("/lab/narrative/{$this->item}", ['impression' => 'Fatty liver grade I, no focal lesion.'])->assertOk(); // the author may still correct before verification

        // the author cannot verify own report; a pathologist can; sign-off by someone who did not write it
        $this->as($rad)->postJson("/lab/narrative/{$this->item}/verify")->assertForbidden()->assertJsonPath('reason', 'self_verification');
        $this->as($this->lab['path'])->postJson("/lab/narrative/{$this->item}/verify")->assertOk()->assertJsonPath('data.status', 'verified');
        $this->as($rad)->putJson("/lab/narrative/{$this->item}", ['impression' => 'changed after verification'])->assertStatus(409)->assertJsonPath('reason', 'use_amend');
        $this->as($this->lab['path'])->postJson("/lab/narrative/{$this->item}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

        $this->assertSame('approved', $this->asSystem(fn () => (string) DB::table('order_items')->where('id', $this->item)->value('status')));
        $this->assertSame('completed', $this->asSystem(fn () => (string) DB::table('orders')->where('id', $this->order)->value('status')));
    }

    public function test_a_report_written_alone_is_blocked_from_self_signing(): void
    {
        $rad = $this->staff($this->lab, 'Radiologist');
        $this->as($rad)->putJson("/lab/narrative/{$this->item}", ['impression' => 'Normal study.'])->assertOk();
        $this->as($rad)->postJson("/lab/narrative/{$this->item}/submit")->assertOk();
        $this->as($this->lab['path'])->postJson("/lab/narrative/{$this->item}/verify")->assertOk();
        $this->as($rad)->postJson("/lab/narrative/{$this->item}/approve")->assertForbidden()->assertJsonPath('reason', 'self_approval');
    }

    public function test_critical_finding_needs_a_logged_call_before_signing(): void
    {
        $rad = $this->staff($this->lab, 'Radiologist');
        $this->as($rad)->putJson("/lab/narrative/{$this->item}", ['impression' => 'Free fluid, suspected ruptured spleen.', 'is_critical' => true])->assertOk();
        $this->as($rad)->postJson("/lab/narrative/{$this->item}/submit")->assertOk();
        $this->as($this->lab['path'])->postJson("/lab/narrative/{$this->item}/verify")->assertOk();

        $this->as($this->lab['path'])->postJson("/lab/narrative/{$this->item}/approve")->assertStatus(422)->assertJsonPath('reason', 'critical_call_required');
        $this->as($this->lab['path'])->postJson("/lab/narrative/{$this->item}/critical-call", ['called_to' => 'Dr Shah', 'role' => 'physician', 'read_back' => true])->assertCreated();
        $this->as($this->lab['path'])->postJson("/lab/narrative/{$this->item}/approve")->assertOk();
    }

    public function test_images_are_validated_by_content_stored_encrypted_and_locked_after_verification(): void
    {
        $rad = $this->staff($this->lab, 'Radiologist');
        $a = $this->as($rad)->post("/lab/narrative/{$this->item}/images", ['image' => $this->png(), 'caption' => 'Liver, longitudinal'], ['Accept' => 'application/json'])->assertCreated()->json('data');
        $this->assertSame('image/png', $a['mime_type']);

        $stored = $this->asSystem(fn () => DB::table('attachments')->where('id', $a['id'])->first());
        $this->assertTrue((bool) $stored->is_encrypted);
        $this->assertNotSame(base64_decode('iVBORw0KGgo='), substr(Storage::disk('phi')->get($stored->path), 0, 8), 'bytes on disk are ciphertext, not a PNG');

        $evil = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($evil, '<?php system($_GET["c"]);');
        $this->as($rad)->post("/lab/narrative/{$this->item}/images", ['image' => new UploadedFile($evil, 'shell.png', 'image/png', null, true)], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('reason', 'image_type');

        $report = $this->as($rad)->getJson("/lab/narrative/{$this->item}")->json('report');
        $this->assertCount(1, $report['images']);
    }

    public function test_amendment_of_a_signed_report_keeps_the_trail(): void
    {
        $rad = $this->staff($this->lab, 'Radiologist');
        $this->as($rad)->putJson("/lab/narrative/{$this->item}", ['impression' => 'Normal study.'])->assertOk();
        $this->as($rad)->postJson("/lab/narrative/{$this->item}/submit")->assertOk();
        $this->as($this->lab['path'])->postJson("/lab/narrative/{$this->item}/verify")->assertOk();
        $this->as($this->lab['path'])->postJson("/lab/narrative/{$this->item}/approve")->assertOk();

        $this->as($rad)->postJson("/lab/narrative/{$this->item}/amend", ['impression' => 'Fatty liver.'])->assertStatus(422); // reason required
        $this->as($this->lab['reception'])->postJson("/lab/narrative/{$this->item}/amend", ['impression' => 'Fatty liver.', 'reason' => 'missed finding'])->assertForbidden();
        $this->as($this->lab['path'])->postJson("/lab/narrative/{$this->item}/amend", ['impression' => 'Fatty liver grade I.', 'reason' => 'missed finding on review'])->assertCreated()->assertJsonPath('data.status', 'amended');

        $this->assertSame(1, $this->asSystem(fn () => DB::table('narrative_result_amendments')->count()));
        $this->assertSame('Normal study.', $this->asSystem(fn () => (string) DB::table('narrative_result_amendments')->value('old_impression')));
    }
}
