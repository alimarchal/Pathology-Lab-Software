<?php

namespace Tests\Feature\Results;

use App\Models\Lab\Department;
use App\Models\Lab\DepartmentWorkflowSetting;
use App\Models\Result\Report;
use App\Models\Result\UserSignature;
use App\Support\Storage\EncryptedStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\AssertsPostgresRejects;
use Tests\TestCase;

/** Per-department who-may-do-what, auto-verify rules, doctor signatures and report signers. */
class ApprovalConfigTest extends TestCase
{
    use AssertsPostgresRejects, RefreshDatabase;

    private array $lab;

    private Department $dept;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->createLab('Workflow Lab');
        $this->dept = $this->asSystem(fn () => Department::factory()->state(['company_id' => $this->lab['company']->id])->create());
    }

    private function setting(array $attrs = [], ?string $branchId = null): DepartmentWorkflowSetting
    {
        return $this->asSystem(fn () => DepartmentWorkflowSetting::factory()->state(['company_id' => $this->lab['company']->id, 'department_id' => $this->dept->id, 'branch_id' => $branchId])->create($attrs))->refresh();
    }

    public function test_defaults_mirror_the_stock_roles_and_auto_verify_is_off(): void
    {
        $s = $this->setting();

        $this->assertSame(['results.enter', 'results.verify', 'results.approve'], [$s->enter_permission, $s->verify_permission, $s->approve_permission]);
        $this->assertTrue($s->requires_verification);
        $this->assertFalse($s->allow_self_verification);
        $this->assertTrue($s->critical_call_required);
        $this->assertFalse($s->auto_verify_enabled);
    }

    public function test_one_row_per_department_and_scope_with_branch_override(): void
    {
        $this->setting();
        $this->assertPgRejects(fn () => $this->setting(), 'department_workflow_scope_uq');

        $branch = $this->asSystem(fn () => $this->lab['company']->branches()->create(['code' => 'N', 'name' => 'North']));
        $override = $this->setting(['approve_permission' => 'results.amend'], $branch->id);
        $this->assertSame($branch->id, $override->branch_id);
    }

    public function test_auto_verify_needs_explicit_rules_and_a_verification_step(): void
    {
        $this->assertPgRejects(fn () => $this->setting(['auto_verify_enabled' => true]), 'department_workflow_settings_check');
        $this->assertPgRejects(fn () => $this->setting(['auto_verify_enabled' => true, 'auto_verify_rules' => ['analyzer_only' => true], 'requires_verification' => false]), 'department_workflow_settings_check');
        $this->assertPgRejects(fn () => $this->setting(['approve_permission' => 'Approve Anything']), 'approve_permission_check');

        $ok = $this->setting(['auto_verify_enabled' => true, 'auto_verify_rules' => ['analyzer_only' => true, 'non_critical' => true, 'within_reference' => true]]);
        $this->assertTrue($ok->auto_verify_enabled);
        $this->assertTrue($ok->auto_verify_rules['within_reference']);
    }

    public function test_workflow_settings_are_tenant_scoped(): void
    {
        $this->setting();
        $other = $this->createLab('Other');
        $this->actingAs($other['owner']);
        $this->assertSame(0, DepartmentWorkflowSetting::query()->count());
    }

    public function test_one_signature_profile_per_user_and_the_image_lives_on_the_encrypted_private_disk(): void
    {
        Storage::fake('phi');
        $doctor = $this->staff($this->lab, 'Pathologist');

        $stored = app(EncryptedStorage::class)->put('signatures/'.$doctor->id.'.png', 'PNG-BYTES');
        $sig = $this->asSystem(fn () => UserSignature::factory()->state(['company_id' => $this->lab['company']->id, 'user_id' => $doctor->id])->create(['signature_disk' => $stored['disk'], 'signature_path' => $stored['path'], 'signature_sha256' => $stored['sha256']]));

        $this->assertNotSame('PNG-BYTES', Storage::disk('phi')->get($stored['path']));
        $this->assertSame('PNG-BYTES', app(EncryptedStorage::class)->get($sig->signature_path));
        $this->assertPgRejects(fn () => $this->asSystem(fn () => UserSignature::factory()->state(['company_id' => $this->lab['company']->id, 'user_id' => $doctor->id])->create()), 'user_signatures_user_uq');
        $this->assertPgRejects(fn () => $this->asSystem(fn () => UserSignature::factory()->state(['company_id' => $this->lab['company']->id, 'user_id' => $this->staff($this->lab, 'Pathologist')->id])->create(['signature_path' => 'x', 'signature_sha256' => null])), 'user_signatures_check');
    }

    public function test_report_signers_are_a_frozen_snapshot_and_cannot_be_edited(): void
    {
        $doctor = $this->staff($this->lab, 'Pathologist');
        $sig = $this->asSystem(fn () => UserSignature::factory()->state(['company_id' => $this->lab['company']->id, 'user_id' => $doctor->id])->create(['display_name' => 'Dr. Original', 'registration_no' => '11111-P']));
        $report = $this->asSystem(fn () => Report::factory()->state(['company_id' => $this->lab['company']->id, 'order_id' => $this->makeOrderItem($this->lab)->order_id])->create());

        $this->actingAs($this->lab['owner']);
        $signer = $report->signers()->create(['user_id' => $doctor->id, 'signature_id' => $sig->id, 'role' => 'approver', 'signer_name' => $sig->display_name, 'qualification' => $sig->qualification, 'registration_no' => $sig->registration_no]);

        $sig->update(['display_name' => 'Dr. Renamed', 'registration_no' => '99999-P']);
        $this->assertSame('Dr. Original', $signer->fresh()->signer_name);
        $this->assertSame('11111-P', $signer->fresh()->registration_no);

        $this->assertPgRejects(fn () => DB::table('report_signers')->where('id', $signer->id)->update(['signer_name' => 'Dr. Evil']), 'append-only');
        $this->assertPgRejects(fn () => $report->signers()->create(['user_id' => $doctor->id, 'role' => 'approver', 'signer_name' => 'dup']), 'report_signers_uq');

        $this->expectException(LogicException::class);
        $signer->update(['signer_name' => 'edited']);
    }

    public function test_cannot_sign_with_another_companys_signature_or_user(): void
    {
        $other = $this->createLab('Other');
        $foreignDoctor = $this->staff($other, 'Pathologist');
        $report = $this->asSystem(fn () => Report::factory()->state(['company_id' => $this->lab['company']->id, 'order_id' => $this->makeOrderItem($this->lab)->order_id])->create());

        $this->assertPgRejects(fn () => DB::table('report_signers')->insert(['id' => (string) Str::uuid7(), 'company_id' => $this->lab['company']->id, 'report_id' => $report->id, 'user_id' => $foreignDoctor->id, 'role' => 'approver', 'signer_name' => 'x']), 'violates foreign key');
    }
}
