<?php

namespace Tests\Feature\Results;

use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Services\Access\GrantGuard;
use App\Services\Lab\LabNotifier;
use App\Support\Lab\LabSettings;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/**
 * Settings > Approval & signatures: "whoever verifies may also approve" (results.verifier_can_approve, default off) and "may approve own entry".
 * The first gives results.approve to holders of results.verify, everywhere the permission is asked, and nothing more.
 */
class VerifierMayApproveTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    private User $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab();
        $this->openShift($this->lab);
        $this->verifier = $this->staff($this->lab, 'Technician');
        $this->give($this->verifier, 'results.verify');
    }

    private function give(User $user, string $permission): void
    {
        DB::table('model_has_permissions')->insert(['permission_id' => DB::table('permissions')->where('name', $permission)->value('id'), 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'company_id' => $user->company_id]);
        $this->fresh();
    }

    private function fresh(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(EffectivePermissions::class)->flush();
    }

    private function allow(bool $on, string $key = 'verifier_can_approve'): void
    {
        $this->as($this->lab['owner'])->putJson('/settings/approval', [$key => $on])->assertOk()->assertJsonPath("data.settings.{$key}", $on);
        $this->fresh();
    }

    private function may(User $user, string $permission): bool
    {
        $reg = app(PermissionRegistrar::class);
        $reg->setPermissionsTeamId($user->company_id);
        try {
            return User::query()->withoutGlobalScopes()->findOrFail($user->id)->can($permission);
        } finally {
            $reg->setPermissionsTeamId(null);
        }
    }

    /** An order whose haemoglobin was typed by $by. */
    private function entered(?User $by = null): string
    {
        $p = $this->patient($this->lab, []);
        $o = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $p->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]]])->assertCreated()->json('data.order.id');
        $item = $this->asSystem(fn () => (string) DB::table('order_items')->where('order_id', $o)->value('id'));
        $this->as($by ?? $this->lab['tech'])->postJson("/lab/orders/{$o}/results", ['mode' => 'enter', 'entries' => [['order_item_id' => $item, 'parameter_id' => $this->lab['params']['hb'], 'value' => '14']]])->assertOk();

        return $o;
    }

    public function test_off_by_default_and_a_verifier_cannot_approve(): void
    {
        $o = $this->entered();
        $this->as($this->verifier)->postJson("/lab/orders/{$o}/results/verify")->assertOk();
        $this->as($this->verifier)->postJson("/lab/orders/{$o}/results/approve")->assertForbidden();
        $this->assertFalse($this->may($this->verifier, 'results.approve'));
    }

    public function test_switched_on_the_verifier_approves_and_switched_off_the_right_is_gone_at_once(): void
    {
        $o = $this->entered();
        $this->allow(true);
        $this->as($this->verifier)->postJson("/lab/orders/{$o}/results/verify")->assertOk();
        $this->as($this->verifier)->postJson("/lab/orders/{$o}/results/approve")->assertOk()->assertJsonPath('data.approved', 1);
        $this->assertContains('results.approve', app(EffectivePermissions::class)->names($this->verifier));
        $this->assertSame(1, $this->asSystem(fn () => DB::table('audit_logs')->where('new_values->action', 'results_settings_changed')->count()));

        $second = $this->entered();
        $this->as($this->verifier)->postJson("/lab/orders/{$second}/results/verify")->assertOk();
        $this->allow(false);
        $this->as($this->verifier)->postJson("/lab/orders/{$second}/results/approve")->assertForbidden();
    }

    public function test_it_never_reaches_people_who_do_not_verify_nor_imaging_nor_another_lab(): void
    {
        $this->allow(true);
        $this->assertFalse($this->may($this->lab['tech'], 'results.approve'));
        $this->assertFalse($this->may($this->lab['reception'], 'results.approve'));
        $this->assertFalse($this->may($this->verifier, 'imaging.approve'), 'the laboratory right does not open imaging');

        $other = $this->createLab('Other Lab');
        $theirs = $this->staff($other, 'Technician');
        $this->give($theirs, 'results.verify');
        $this->assertFalse($this->may($theirs, 'results.approve'));
    }

    public function test_a_personal_deny_still_wins(): void
    {
        $this->allow(true);
        DB::table('user_permission_denies')->insert(['id' => (string) Str::uuid7(), 'company_id' => $this->lab['company']->id, 'user_id' => $this->verifier->id, 'permission_id' => DB::table('permissions')->where('name', 'results.approve')->value('id'), 'created_at' => now()]);
        $this->fresh();
        $this->assertFalse($this->may($this->verifier, 'results.approve'));
        $this->assertNotContains('results.approve', app(EffectivePermissions::class)->names($this->verifier));
    }

    public function test_own_entries_still_need_a_second_person_unless_that_is_allowed_too(): void
    {
        $this->allow(true);
        $o = $this->entered($this->verifier);
        $this->as($this->lab['path'])->postJson("/lab/orders/{$o}/results/verify")->assertOk();
        $this->as($this->verifier)->postJson("/lab/orders/{$o}/results/approve")->assertForbidden()->assertSee('someone else must approve');

        $this->allow(true, 'allow_self_approval');
        $this->as($this->verifier)->postJson("/lab/orders/{$o}/results/approve")->assertOk();
    }

    public function test_it_is_about_releasing_results_only_not_reference_ranges_and_cannot_be_handed_on(): void
    {
        $this->allow(true);
        $this->give($this->verifier, 'catalog.clinical_signoff');
        $this->as($this->verifier)->postJson('/settings/clinical-signoff', [])->assertForbidden();

        $this->expectException(ValidationException::class);
        app(GrantGuard::class)->assertCanGrant($this->verifier, ['results.approve']);
    }

    public function test_the_why_screen_explains_it_and_verifiers_are_told_about_waiting_approvals(): void
    {
        $this->allow(true);
        $why = app(EffectivePermissions::class)->explain($this->verifier, 'results.approve');
        $this->assertTrue($why['allowed']);
        $this->assertFalse($why['granted']);
        $this->assertStringContainsString('results.verify', $why['summary']);

        $told = fn () => app(CurrentTenant::class)->runAs($this->lab['company']->id, null, fn () => app(LabNotifier::class)->usersWithPermission('results.approve')->pluck('id')->all());
        $this->assertContains($this->verifier->id, $told());
        $this->allow(false);
        $this->assertNotContains($this->verifier->id, $told());
    }

    public function test_who_may_open_and_who_may_change(): void
    {
        $this->as($this->lab['reception'])->get('/settings/approval')->assertForbidden();
        $this->as($this->lab['path'])->get('/settings/approval')->assertOk();   // for their own signature
        $this->as($this->lab['path'])->putJson('/settings/approval', ['verifier_can_approve' => true])->assertForbidden();
        $this->as($this->verifier)->putJson('/settings/approval', ['verifier_can_approve' => true])->assertForbidden();
        $this->as($this->lab['owner'])->putJson('/settings/approval', ['verifier_can_approve' => 'perhaps'])->assertStatus(422);
        $this->assertFalse(app(CurrentTenant::class)->runAs($this->lab['company']->id, null, fn () => (bool) LabSettings::get('results.verifier_can_approve')));
    }

    /** The screen offers Approve only where the server would accept it, so the sheet says whether verification comes first. */
    public function test_the_sheet_says_that_verification_comes_first(): void
    {
        $order = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $this->patient($this->lab, [])->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]]])->assertCreated()->json('data.order.id');
        $section = $this->as($this->lab['path'])->getJson("/lab/orders/{$order}/results")->assertOk()->json('sheet.departments.0.sections.0');
        $this->assertTrue($section['verify_first']);
    }

    public function test_one_step_approval_verifies_and_approves_in_one_act_and_switches_back(): void
    {
        $o = $this->entered();
        $this->as($this->lab['owner'])->postJson("/lab/orders/{$o}/results/approve")->assertStatus(422);   // the stock rule: verify first

        $this->allow(true, 'one_step_approval');
        $this->as($this->lab['owner'])->postJson("/lab/orders/{$o}/results/approve")->assertOk()->assertJsonPath('data.approved', 1);
        $r = $this->asSystem(fn () => DB::table('results as r')->join('order_items as i', 'i.id', '=', 'r.order_item_id')->where('i.order_id', $o)->first(['r.status', 'r.verified_by', 'r.approved_by']));
        $this->assertSame(['approved', $this->lab['owner']->id, $this->lab['owner']->id], [$r->status, $r->verified_by, $r->approved_by]);

        // it does not loosen who may approve, nor the own-entry rule
        $mine = $this->entered($this->lab['owner']);
        $this->as($this->lab['owner'])->postJson("/lab/orders/{$mine}/results/approve")->assertForbidden();
        $this->as($this->lab['reception'])->postJson("/lab/orders/{$mine}/results/approve")->assertForbidden();

        $this->allow(false, 'one_step_approval');
        $last = $this->entered();
        $this->as($this->lab['owner'])->postJson("/lab/orders/{$last}/results/approve")->assertStatus(422);
    }

    public function test_a_one_person_lab_may_verify_and_approve_its_own_entry_only_when_both_switches_are_on(): void
    {
        $me = $this->lab['owner'];
        $o = $this->entered($me);
        $this->as($me)->postJson("/lab/orders/{$o}/results/verify")->assertForbidden();

        $this->allow(true, 'allow_self_verification');
        $this->as($me)->postJson("/lab/orders/{$o}/results/verify")->assertOk()->assertJsonPath('data.verified', 1);
        $this->as($me)->postJson("/lab/orders/{$o}/results/approve")->assertForbidden();   // the second switch is its own decision

        $this->allow(true, 'allow_self_approval');
        $this->as($me)->postJson("/lab/orders/{$o}/results/approve")->assertOk()->assertJsonPath('data.approved', 1);
    }
}
