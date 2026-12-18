<?php

namespace Tests\Feature\Results;

use App\Exceptions\LabRuleViolation;
use App\Models\Catalog\NarrativeTemplate;
use App\Models\Catalog\Test as CatalogTest;
use App\Models\Lab\Department;
use App\Models\Order\OrderItem;
use App\Models\Rbac\Role;
use App\Models\Result\NarrativeResult;
use App\Models\User;
use App\Services\Results\NarrativeResultService;
use App\Services\Results\WorkflowResolver;
use App\Support\Rbac\DefaultRoles;
use App\Support\Rbac\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/**
 * Result permissions follow the department. Rule: imaging departments (is_imaging, or code RAD*) use imaging.enter/verify/approve/amend;
 * every other department (haematology, chemistry, histopathology ...) uses results.*. So a Radiologist signs imaging only, a Pathologist signs
 * the laboratory and histopathology but NOT imaging narrative reports, and a Technician enters but never approves. Owner / Branch Manager hold both sets.
 */
class DepartmentScopedResultPermissionsTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab();
        $this->openShift($this->lab);
    }

    private function cbcOrder(): array
    {
        $p = $this->patient($this->lab, []);
        $o = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $p->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]]])->assertCreated()->json('data.order.id');
        $item = $this->asSystem(fn () => (string) DB::table('order_items')->where('order_id', $o)->value('id'));
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$o}/results", ['mode' => 'enter', 'entries' => [['order_item_id' => $item, 'parameter_id' => $this->lab['params']['hb'], 'value' => '14']]])->assertOk();

        return [$o, $item];
    }

    private function resultStatus(string $item): string
    {
        return (string) $this->asSystem(fn () => DB::table('results')->where('order_item_id', $item)->value('status'));
    }

    public function test_radiologist_cannot_verify_or_approve_a_cbc_but_the_pathologist_can(): void
    {
        [$order, $item] = $this->cbcOrder();
        $radiologist = $this->staff($this->lab, 'Radiologist');

        $this->as($radiologist)->postJson("/lab/orders/{$order}/results/verify")->assertStatus(403);
        $this->as($radiologist)->postJson("/lab/orders/{$order}/results/approve")->assertStatus(403);
        $this->assertSame('entered', $this->resultStatus($item));

        $this->as($this->lab['path'])->postJson("/lab/orders/{$order}/results/verify")->assertOk()->assertJsonPath('data.verified', 1);
        $second = $this->staff($this->lab, 'Pathologist');
        $this->as($second)->postJson("/lab/orders/{$order}/results/approve")->assertOk()->assertJsonPath('data.approved', 1);
    }

    public function test_technician_enters_but_cannot_verify_or_approve(): void
    {
        [$order, $item] = $this->cbcOrder();
        $this->as($this->lab['tech'])->postJson("/lab/orders/{$order}/results/approve")->assertStatus(403);
        $this->assertSame('entered', $this->resultStatus($item));
        $tech = $this->lab['tech'];
        $this->assertFalse($this->asTeam($tech, fn () => $tech->can('results.approve') || $tech->can('results.verify')));
    }

    private function asTeam($user, \Closure $fn)
    {
        $reg = app(PermissionRegistrar::class);
        $reg->setPermissionsTeamId($user->company_id);
        try {
            return $fn(app(User::class)->newQuery()->find($user->id));
        } finally {
            $reg->setPermissionsTeamId(null);
        }
    }

    public function test_imaging_narrative_follows_the_department_rule_in_both_directions(): void
    {
        $cid = $this->lab['company']->id;
        $radItem = $this->narrativeItem('RAD', 'Radiology & Imaging');
        $histoItem = $this->narrativeItem('HISTO', 'Histopathology');
        $svc = app(NarrativeResultService::class);
        $radiologist = $this->staff($this->lab, 'Radiologist');
        $pathologist = $this->staff($this->lab, 'Pathologist');
        $reporter = $this->staff($this->lab, 'Radiologist');

        foreach ([$radItem, $histoItem] as $item) {
            $this->asSystem(fn () => NarrativeResult::query()->where('order_item_id', $item->id)->update(['status' => 'verified', 'impression' => 'Normal study.', 'entered_by' => $reporter->id, 'entered_at' => now(), 'verified_by' => $reporter->id, 'verified_at' => now()]));
        }

        // imaging: the pathologist is refused, the radiologist signs
        $this->inLab($this->lab, function () use ($svc, $radItem, $pathologist, $radiologist) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($this->lab['company']->id);
            $this->assertForbidden(fn () => $svc->approve($radItem, $pathologist));
            $this->assertSame('approved', $svc->approve($radItem, $radiologist)->status);
        });
        // histopathology (not imaging): the radiologist is refused, the pathologist signs
        $this->inLab($this->lab, function () use ($svc, $histoItem, $pathologist, $radiologist) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($this->lab['company']->id);
            $this->assertForbidden(fn () => $svc->approve($histoItem, $radiologist));
            $this->assertSame('approved', $svc->approve($histoItem, $pathologist)->status);
        });
        $this->assertSame(['imaging.enter', 'imaging.verify', 'imaging.approve'], array_slice(array_values(WorkflowResolver::IMAGING), 0, 3));
        $this->assertNotNull($cid);
    }

    private function assertForbidden(\Closure $fn): void
    {
        try {
            $fn();
            $this->fail('expected a refusal');
        } catch (LabRuleViolation $e) {
            $this->assertSame(403, $e->getCode() ?: 403);
        }
    }

    private function narrativeItem(string $code, string $name): OrderItem
    {
        [$item, $tpl] = $this->asSystem(function () use ($code, $name) {
            $cid = $this->lab['company']->id;
            $dept = Department::factory()->state(['company_id' => $cid])->create(['code' => $code, 'name' => $name]);
            $tpl = NarrativeTemplate::factory()->state(['company_id' => $cid, 'department_id' => $dept->id])->create();
            $test = CatalogTest::factory()->state(['company_id' => $cid, 'department_id' => $dept->id])->create(['kind' => 'imaging', 'narrative_template_id' => $tpl->id]);
            $item = $this->makeOrderItem($this->lab, null, $test);

            return [$item, $tpl];
        });
        $this->inLab($this->lab, fn () => NarrativeResult::startFromTemplate($item->id, $tpl->fresh()));

        return $item;
    }

    public function test_upgrade_moves_an_untouched_radiologist_and_leaves_a_customised_one_alone(): void
    {
        $cid = $this->lab['company']->id;
        $reg = app(PermissionRegistrar::class);
        $reg->setPermissionsTeamId($cid);
        $old = ['dashboard.view', 'patients.view', 'orders.view', 'tests.view', 'samples.view', 'results.view', 'results.enter', 'results.verify', 'results.approve', 'results.amend', 'results.notify_critical',
            'reports.view', 'reports.print', 'reports.deliver', 'reports.sign', 'signatures.manage', 'narrative_templates.view', 'narrative_templates.manage', 'ai.view', 'ai.request', 'ai.review'];
        Role::query()->where('company_id', $cid)->where('name', 'Radiologist')->first()->syncPermissions($old);
        Role::findOrCreate('Radiologist', PermissionCatalog::GUARD);
        $reg->setPermissionsTeamId(null);

        DefaultRoles::upgradeExisting($cid);
        $names = fn () => $this->asSystem(function () use ($cid, $reg) {
            $reg->setPermissionsTeamId($cid);

            return Role::query()->where('company_id', $cid)->where('name', 'Radiologist')->first()->permissions()->pluck('name')->all();
        });
        $have = $names();
        $this->assertContains('imaging.approve', $have);
        $this->assertNotContains('results.approve', $have);
        $this->assertNotContains('results.enter', $have);

        // a customised role (extra permission) keeps what it has
        $reg->setPermissionsTeamId($cid);
        $role = Role::query()->where('company_id', $cid)->where('name', 'Radiologist')->first();
        $role->syncPermissions([...$old, 'invoices.view']);
        $reg->setPermissionsTeamId(null);
        DefaultRoles::upgradeExisting($cid);
        $have = $names();
        $this->assertContains('results.approve', $have, 'customised roles are never rewritten');
        $this->assertNotContains('imaging.approve', $have);
    }

    public function test_company_b_departments_never_leak_into_company_a_workflow(): void
    {
        $other = $this->createLab('Other Scope Lab');
        $dept = $this->asSystem(fn () => Department::factory()->state(['company_id' => $other['company']->id])->create(['code' => 'RADX', 'name' => 'Radiology']));
        $wf = app(WorkflowResolver::class)->forDepartments($this->lab['company']->id, null, [$dept->id]);
        $this->assertFalse($wf[$dept->id]['imaging'], 'a foreign department is not looked up (company filter): it never inherits the other company\'s imaging flag');
        $own = app(WorkflowResolver::class)->forDepartments($other['company']->id, null, [$dept->id]);
        $this->assertTrue($own[$dept->id]['imaging']);
        $this->assertSame('imaging.approve', $own[$dept->id]['approve_permission']);
    }
}
