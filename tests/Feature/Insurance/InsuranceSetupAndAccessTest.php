<?php

namespace Tests\Feature\Insurance;

use App\Models\Company;
use App\Services\Access\EffectivePermissions;
use App\Services\Insurance\InsuranceSettings;
use App\Support\Access\NavBuilder;
use App\Support\Rbac\PermissionCatalog;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsInsuranceWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Who may do what, isolation between labs and branches, setting up insurers and coverage, and upgrading a lab that existed before the module. */
class InsuranceSetupAndAccessTest extends TestCase
{
    use BuildsAccountingWorld, BuildsInsuranceWorld, BuildsLabFixtures, RefreshDatabase;

    // ------------------------------------------------------------------ permission matrix

    public function test_the_permission_matrix_of_the_stock_roles(): void
    {
        $lab = $this->bootInsurance();
        $all = PermissionCatalog::INTRODUCED_INSURANCE;
        $owner = $lab['owner'];
        $matrix = [
            'Owner' => $all,
            'Branch Manager' => $all,
            'Accountant' => ['insurance.view', 'insurance.reports', 'claims.create', 'claims.submit', 'claims.post_remittance'],
            'Receptionist' => ['insurance.view', 'insurance.verify', 'insurance.preauth'],
            'Technician' => [],
            'Pathologist' => [],
        ];
        $users = ['Owner' => $owner, 'Branch Manager' => $lab['manager'], 'Accountant' => $lab['accountant'], 'Receptionist' => $lab['reception'], 'Technician' => $lab['tech'], 'Pathologist' => $lab['path']];

        foreach ($matrix as $role => $allowed) {
            foreach ($all as $p) {
                $this->assertSame(in_array($p, $allowed, true), $this->may($users[$role], $p), "{$role} / {$p}");
            }
        }
    }

    public function test_write_off_belongs_to_owner_and_manager_only(): void
    {
        $lab = $this->bootInsurance();
        foreach (PermissionCatalog::defaultRoles() as $role => $perms) {
            $this->assertSame(in_array($role, ['Owner', 'Branch Manager'], true), in_array('claims.write_off', $perms, true), $role);
        }
        $this->assertNotNull($lab);
    }

    public function test_a_per_user_deny_beats_the_role_and_a_per_user_allow_adds_to_it(): void
    {
        $lab = $this->bootInsurance();
        $accountant = $lab['accountant'];
        $this->assertTrue($this->may($accountant, 'claims.post_remittance'));

        $this->asSystem(fn () => DB::table('user_permission_denies')->insert(['id' => $this->uuid(), 'company_id' => $lab['company']->id, 'user_id' => $accountant->id, 'permission_id' => DB::table('permissions')->where('name', 'claims.post_remittance')->value('id'), 'reason' => 'on leave', 'created_at' => now(), 'updated_at' => now()]));
        app(EffectivePermissions::class)->flush();
        $this->assertFalse($this->may($accountant, 'claims.post_remittance'), 'denied for this user only');
        $this->assertTrue($this->may($lab['manager'], 'claims.post_remittance'));
    }

    public function test_a_technician_and_a_pathologist_see_no_insurance_screen(): void
    {
        $lab = $this->bootInsurance();
        foreach (['tech', 'path'] as $who) {
            foreach (['/insurance', '/insurance/insurers', '/insurance/claims', '/insurance/preauths', '/insurance/remittances', '/insurance/reports', '/insurance/submissions'] as $url) {
                $this->as($lab[$who])->getJson($url)->assertForbidden();
            }
        }
        $nav = app(NavBuilder::class)->forUser($lab['tech']);
        $this->assertSame([], array_values(array_filter($nav['items'], fn ($i) => $i['group'] === 'insurance')));
    }

    public function test_the_receptionist_sees_insurers_and_preauths_but_not_claims_or_money(): void
    {
        $lab = $this->bootInsurance();
        $keys = array_column(array_filter(app(NavBuilder::class)->forUser($lab['reception'])['items'], fn ($i) => $i['group'] === 'insurance'), 'key');
        $this->assertEqualsCanonicalizing(['insurers', 'preauths'], $keys);

        $this->as($lab['reception'])->getJson('/insurance/insurers')->assertOk();
        $this->as($lab['reception'])->getJson('/insurance/claims')->assertForbidden();
        $this->as($lab['reception'])->getJson('/insurance/remittances')->assertForbidden();
        $this->as($lab['reception'])->getJson('/insurance/reports')->assertForbidden();
        $this->as($lab['reception'])->postJson('/insurance/insurers', ['code' => 'X', 'name' => 'X', 'kind' => 'tpa'])->assertForbidden();
    }

    public function test_the_accountant_sees_claims_money_and_reports_but_cannot_change_agreements(): void
    {
        $lab = $this->bootInsurance();
        $keys = array_column(array_filter(app(NavBuilder::class)->forUser($lab['accountant'])['items'], fn ($i) => $i['group'] === 'insurance'), 'key');
        $this->assertEqualsCanonicalizing(['insurance', 'insurers', 'claims', 'submissions', 'remittances', 'insurance_reports'], $keys);
        $this->as($lab['accountant'])->postJson('/insurance/insurers', ['code' => 'X', 'name' => 'X', 'kind' => 'tpa'])->assertForbidden();
        $this->as($lab['accountant'])->getJson('/insurance')->assertOk();
    }

    // ------------------------------------------------------------------ isolation

    public function test_another_lab_cannot_see_or_touch_a_labs_insurance_data(): void
    {
        $a = $this->bootInsurance(true, 'Lab A');
        $this->openShift($a);
        $patient = $this->patient($a);
        $panel = $this->panel($a);
        $r = $this->insuredOrder($a, $patient, $this->coverage($a, $patient, $panel), [$this->testItem($a, 'hb')]);
        $claim = $this->claimOf($r['order']['id'])->id;

        $this->forgetLogin();
        $b = $this->bootInsurance(true, 'Lab B');

        $this->as($b['accountant'])->getJson('/insurance/claims')->assertOk()->assertJsonCount(0, 'claims.data');
        $this->as($b['accountant'])->getJson("/insurance/claims/{$claim}")->assertNotFound();
        $this->as($b['accountant'])->postJson("/insurance/claims/{$claim}/ready")->assertNotFound();
        $this->as($b['manager'])->postJson("/insurance/claims/{$claim}/write-off", ['kind' => 'bad_debt', 'amount' => 10, 'reason' => 'probe'])->assertStatus(404);
        $this->as($b['manager'])->getJson("/insurance/insurers/{$panel['insurer']}")->assertNotFound();
        $this->as($b['manager'])->getJson("/insurance/patients/{$patient->id}/coverages")->assertNotFound();
        $this->as($b['accountant'])->postJson('/insurance/remittances', ['insurer_id' => $panel['insurer'], 'received_on' => now()->toDateString(), 'reference' => 'X-1', 'amount' => 10])->assertNotFound();

        // and an order in lab B cannot be billed to lab A's coverage
        $pb = $this->patient($b);
        $cov = DB::table('patient_coverages')->where('company_id', $a['company']->id)->value('id');
        $this->as($b['reception'])->postJson('/lab/orders', ['patient_id' => $pb->id, 'items' => [$this->testItem($b, 'hb')], 'insurance' => ['patient_coverage_id' => $cov]])->assertStatus(404);
        $this->assertSame(0, DB::table('order_coverages')->where('company_id', $b['company']->id)->count());
    }

    public function test_a_branch_user_sees_only_their_branchs_claims_remittances_and_batches(): void
    {
        $lab = $this->bootInsurance();
        $this->openShift($lab);
        $other = $this->secondBranch($lab);
        $lahore = $this->branchStaff($lab, 'Accountant', $other);
        $patient = $this->patient($lab);
        $panel = $this->panel($lab);
        $r = $this->insuredOrder($lab, $patient, $this->coverage($lab, $patient, $panel), [$this->testItem($lab, 'hb')]);
        $claim = $this->claimOf($r['order']['id'])->id;

        $this->as($lahore)->getJson('/insurance/claims')->assertOk()->assertJsonCount(0, 'claims.data');
        $this->as($lahore)->getJson("/insurance/claims/{$claim}")->assertNotFound();
        $this->as($lahore)->postJson("/insurance/claims/{$claim}/ready")->assertNotFound();
        $this->as($lab['accountant'])->getJson('/insurance/claims')->assertOk()->assertJsonCount(1, 'claims.data');

        $this->as($lab['accountant'])->postJson("/insurance/claims/{$claim}/ready")->assertOk();
        $this->as($lab['accountant'])->postJson('/insurance/submissions', ['insurer_id' => $panel['insurer']])->assertCreated();
        $this->as($lahore)->getJson('/insurance/submissions')->assertOk()->assertJsonCount(0, 'submissions.data');
        $this->as($lahore)->postJson('/insurance/submissions', ['insurer_id' => $panel['insurer']])->assertStatus(422)->assertJsonPath('reason', 'no_ready_claims');
    }

    // ------------------------------------------------------------------ insurers, panels, plans

    public function test_manager_sets_up_an_insurer_with_a_panel_a_plan_and_coverage_rules(): void
    {
        $lab = $this->bootInsurance();
        $m = $lab['manager'];

        $ins = $this->as($m)->postJson('/insurance/insurers', ['code' => 'TKF1', 'name' => 'Example Takaful', 'kind' => 'takaful', 'contact_person' => 'Claims desk'])->assertCreated()->json('data.id');
        $this->as($m)->postJson('/insurance/insurers', ['code' => 'tkf1', 'name' => 'Dup', 'kind' => 'takaful'])->assertStatus(201 === 0 ? 201 : 422);
        $this->as($m)->postJson('/insurance/insurers', ['code' => 'BAD', 'name' => 'Bad', 'kind' => 'bank'])->assertStatus(422);

        $panel = $this->as($m)->postJson("/insurance/insurers/{$ins}/panels", ['code' => 'P1', 'name' => 'Corporate panel 2027', 'effective_from' => now()->startOfYear()->toDateString(), 'discount_percent' => 12.5,
            'copay_type' => 'percent', 'copay_value' => 10, 'preauth_policy' => 'threshold', 'preauth_threshold' => 5000, 'credit_period_days' => 45, 'submission_window_days' => 60])->assertCreated()->json('data.id');
        $this->as($m)->postJson("/insurance/insurers/{$ins}/panels", ['code' => 'P2', 'name' => 'x', 'effective_from' => '2027-02-01', 'effective_to' => '2027-01-01', 'copay_type' => 'none', 'preauth_policy' => 'never'])->assertStatus(422);
        $this->as($m)->postJson("/insurance/insurers/{$ins}/panels", ['code' => 'P3', 'name' => 'x', 'effective_from' => '2027-02-01', 'copay_type' => 'percent', 'copay_value' => 150, 'preauth_policy' => 'never'])->assertStatus(422);
        $this->as($m)->postJson("/insurance/insurers/{$ins}/panels", ['code' => 'P4', 'name' => 'x', 'effective_from' => '2027-02-01', 'copay_type' => 'none', 'preauth_policy' => 'threshold'])->assertStatus(422);   // threshold needs an amount

        $plan = $this->as($m)->postJson("/insurance/panels/{$panel}/plans", ['code' => 'GOLD', 'name' => 'Gold', 'annual_limit' => 250000, 'per_visit_limit' => 20000])->assertCreated()->json('data.id');
        $this->as($m)->putJson("/insurance/panels/{$panel}/rules", ['rules' => [
            ['type' => 'test', 'id' => $lab['glu']->id, 'coverage' => 'excluded'], ['type' => 'department', 'id' => $lab['hem']->id, 'coverage' => 'preauth'], ['type' => 'test', 'id' => $lab['lip']->id, 'coverage' => 'covered', 'contract_price' => 700],
        ]])->assertOk()->assertJsonPath('data.count', 3);

        $show = $this->as($m)->getJson("/insurance/insurers/{$ins}")->assertOk()->json();
        $this->assertSame('Corporate panel 2027', $show['panels'][0]['name']);
        $this->assertSame('Gold', $show['panels'][0]['plans'][0]['name']);
        $this->assertCount(3, $show['rules']);
        $this->assertNotNull($plan);
        $this->assertSame(1, DB::table('audit_logs')->where('company_id', $lab['company']->id)->where('auditable_type', 'like', '%Insurer')->count() > 0 ? 1 : 0, 'creating an insurer is audited');
    }

    public function test_the_denial_reason_list_is_managed_by_the_lab(): void
    {
        $lab = $this->bootInsurance();
        $n = count($this->as($lab['manager'])->getJson('/insurance/denial-reasons')->assertOk()->json('data'));

        $id = $this->as($lab['manager'])->postJson('/insurance/denial-reasons', ['code' => 'LAB-01', 'name' => 'Sample hemolysed, test repeated', 'category' => 'clinical'])->assertCreated()->json('data.id');
        $this->as($lab['manager'])->postJson('/insurance/denial-reasons', ['code' => 'LAB-01', 'name' => 'dup', 'category' => 'other'])->assertStatus(422);
        $this->as($lab['manager'])->putJson("/insurance/denial-reasons/{$id}", ['name' => 'Sample problem', 'is_active' => false])->assertOk();

        $this->assertCount($n + 1, $this->as($lab['manager'])->getJson('/insurance/denial-reasons')->json('data'));
    }

    // ------------------------------------------------------------------ patient coverage and eligibility

    public function test_a_receptionist_adds_a_coverage_inline_and_a_policy_is_created_from_it(): void
    {
        $lab = $this->bootInsurance();
        $patient = $this->patient($lab);
        $panel = $this->panel($lab);

        $res = $this->as($lab['reception'])->postJson("/insurance/patients/{$patient->id}/coverages", [
            'plan_id' => $panel['plan'], 'policy_no' => 'NEW-POL-1', 'holder_name' => 'Ali Raza', 'member_no' => 'EMP-0042', 'relationship' => 'self', 'employee_id' => 'E42',
            'valid_from' => now()->subMonth()->toDateString(), 'valid_to' => now()->addYear()->toDateString(), 'copay_type' => 'percent', 'copay_value' => 10, 'annual_limit' => 150000,
        ])->assertCreated();
        $this->assertSame(1, DB::table('insurance_policies')->where('policy_no', 'NEW-POL-1')->count());

        // a second family member on the same policy number reuses the policy
        $child = $this->patient($lab);
        $this->as($lab['reception'])->postJson("/insurance/patients/{$child->id}/coverages", ['plan_id' => $panel['plan'], 'policy_no' => 'new-pol-1', 'member_no' => 'EMP-0042-C1', 'relationship' => 'child',
            'valid_from' => now()->subMonth()->toDateString(), 'valid_to' => now()->addYear()->toDateString()])->assertCreated();
        $this->assertSame(1, DB::table('insurance_policies')->where('policy_no', 'NEW-POL-1')->count());

        // the same member number twice on a policy is refused
        $this->as($lab['reception'])->postJson("/insurance/patients/{$child->id}/coverages", ['plan_id' => $panel['plan'], 'policy_no' => 'NEW-POL-1', 'member_no' => 'emp-0042-c1', 'relationship' => 'child',
            'valid_from' => now()->subMonth()->toDateString(), 'valid_to' => now()->addYear()->toDateString()])->assertStatus(422);
        $this->as($lab['reception'])->postJson("/insurance/patients/{$child->id}/coverages", ['plan_id' => $panel['plan'], 'policy_no' => 'P', 'member_no' => 'M', 'relationship' => 'cousin',
            'valid_from' => now()->toDateString(), 'valid_to' => now()->subDay()->toDateString()])->assertStatus(422);

        $list = $this->as($lab['reception'])->getJson("/insurance/patients/{$patient->id}/coverages")->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertTrue($list[0]['usable']);
        $this->assertSame('150000.00', $list[0]['member_limit']);
        $this->assertSame('150000.00', $list[0]['remaining_limit']);
        $this->assertNull($list[0]['last_check']);
        $this->assertNotNull($res->json('data.id'));
    }

    public function test_the_coverage_list_json_shape_for_the_order_screen(): void
    {
        $lab = $this->bootInsurance();
        $patient = $this->patient($lab);
        $this->coverage($lab, $patient, $this->panel($lab, ['plan' => ['annual_limit' => 5000]]));

        $row = $this->as($lab['reception'])->getJson("/insurance/patients/{$patient->id}/coverages")->json('data.0');
        foreach (['id', 'insurer', 'plan', 'panel', 'policy_no', 'member_no', 'relationship', 'valid_from', 'valid_to', 'status', 'usable', 'unusable_reason', 'remaining_limit', 'member_limit', 'last_check'] as $k) {
            $this->assertArrayHasKey($k, $row, $k);
        }
    }

    public function test_manual_verification_records_who_when_and_reference_and_an_inactive_answer_suspends_the_member(): void
    {
        $lab = $this->bootInsurance();
        $patient = $this->patient($lab);
        $cov = $this->coverage($lab, $patient, $this->panel($lab));

        $this->as($lab['reception'])->postJson("/insurance/coverages/{$cov}/verify", ['result' => 'active', 'method' => 'phone', 'reference' => 'CALL-8841', 'reported_limit_remaining' => 90000])->assertCreated();
        $last = $this->as($lab['reception'])->getJson("/insurance/patients/{$patient->id}/coverages")->json('data.0.last_check');
        $this->assertSame('CALL-8841', $last['reference']);
        $this->assertSame($lab['reception']->name, $last['by']);

        // the check shows on the quote: no "not verified" warning any more
        $q = $this->as($lab['reception'])->postJson('/lab/orders/quote', ['patient_id' => $patient->id, 'items' => [$this->testItem($lab, 'hb')], 'insurance' => ['patient_coverage_id' => $cov]])->json('data.insurance.warnings');
        $this->assertNotContains('not_verified', array_column($q, 'code'));

        $this->as($lab['reception'])->postJson("/insurance/coverages/{$cov}/verify", ['result' => 'inactive', 'reference' => 'CALL-8842'])->assertCreated()->assertJsonPath('data.coverage_status', 'suspended');
        $this->as($lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'items' => [$this->testItem($lab, 'hb')], 'insurance' => ['patient_coverage_id' => $cov]])->assertStatus(422)->assertJsonPath('reason', 'coverage_inactive');

        $this->as($lab['reception'])->postJson("/insurance/coverages/{$cov}/verify", ['result' => 'active'])->assertCreated()->assertJsonPath('data.coverage_status', 'active');
        $this->as($lab['reception'])->postJson("/insurance/coverages/{$cov}/verify", ['result' => 'maybe'])->assertStatus(422);
        $this->as($lab['accountant'])->postJson("/insurance/coverages/{$cov}/verify", ['result' => 'active'])->assertForbidden();
        $this->assertSame(3, DB::table('coverage_verifications')->count());
    }

    public function test_online_eligibility_is_only_a_hook_and_never_calls_out(): void
    {
        $lab = $this->bootInsurance();
        $patient = $this->patient($lab);
        $cov = $this->coverage($lab, $patient, $this->panel($lab));
        Http::fake(fn () => throw new \RuntimeException('no network in tests'));

        $res = $this->as($lab['reception'])->postJson("/insurance/coverages/{$cov}/check-online")->assertOk()->json('data');
        $this->assertFalse($res['available'] ?? false);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ a lab that existed before the module

    public function test_the_upgrade_migration_adds_permissions_and_accounts_to_an_existing_lab_without_switching_anything_on(): void
    {
        $lab = $this->bootAccounting('Old Lab');
        $cid = $lab['company']->id;

        // make the lab look like it was before: no insurance permissions on stock roles, no insurer accounts
        foreach (['Receptionist', 'Accountant', 'Owner', 'Branch Manager'] as $role) {
            $roleId = DB::table('roles')->where('company_id', $cid)->where('name', $role)->value('id');
            DB::table('role_has_permissions')->where('role_id', $roleId)->whereIn('permission_id', DB::table('permissions')->whereIn('name', PermissionCatalog::INTRODUCED_INSURANCE)->pluck('id'))->delete();
        }
        DB::table('accounting_account_roles')->where('company_id', $cid)->whereIn('role', ['ar_insurer', 'contractual_adjustment'])->delete();
        $this->dropSystemAccounts($cid, ['1143', '4202']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertFalse(DB::table('accounting_account_roles')->where('company_id', $cid)->where('role', 'ar_insurer')->exists());

        (require base_path('database/migrations/2027_01_20_000002_insurance_permissions_and_chart.php'))->up();

        $this->assertTrue(DB::table('accounting_account_roles')->where('company_id', $cid)->where('role', 'ar_insurer')->exists());
        $this->assertTrue(DB::table('accounting_account_roles')->where('company_id', $cid)->where('role', 'contractual_adjustment')->exists());
        $this->assertSame('debit', DB::table('accounting_chart_of_accounts')->where('company_id', $cid)->where('code', '1143')->value('normal_balance'));
        $this->assertSame('debit', DB::table('accounting_chart_of_accounts')->where('company_id', $cid)->where('code', '4202')->value('normal_balance'));

        $roleHas = fn (string $role) => DB::table('role_has_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->join('roles as r', 'r.id', '=', 'rp.role_id')->where('r.company_id', $cid)->where('r.name', $role)->pluck('p.name')->all();
        $this->assertContains('insurance.verify', $roleHas('Receptionist'));
        $this->assertNotContains('claims.create', $roleHas('Receptionist'));
        $this->assertContains('claims.post_remittance', $roleHas('Accountant'));
        $this->assertNotContains('claims.write_off', $roleHas('Accountant'));
        $this->assertContains('claims.write_off', $roleHas('Branch Manager'));

        $this->assertFalse(InsuranceSettings::enabled($cid), 'the module stays off until the owner switches it on');
        // running it twice changes nothing
        $before = DB::table('accounting_chart_of_accounts')->where('company_id', $cid)->count();
        (require base_path('database/migrations/2027_01_20_000002_insurance_permissions_and_chart.php'))->up();
        $this->assertSame($before, DB::table('accounting_chart_of_accounts')->where('company_id', $cid)->count());
    }

    public function test_a_lab_that_existed_before_posts_insurer_receivables_even_when_the_account_is_created_lazily(): void
    {
        $lab = $this->bootInsurance();
        $cid = $lab['company']->id;
        DB::table('accounting_account_roles')->where('company_id', $cid)->where('role', 'ar_insurer')->delete();
        $this->dropSystemAccounts($cid, ['1143']);
        $this->openShift($lab);
        $patient = $this->patient($lab);

        $r = $this->insuredOrder($lab, $patient, $this->coverage($lab, $patient, $this->panel($lab)), [$this->testItem($lab, 'lip')]);

        $this->assertSame('900.00', $this->balance($lab, 'ar_insurer'));
        $this->assertLedgerBalanced($lab);
        $this->assertNotNull($r);
    }

    public function test_demo_data_is_added_only_for_the_demo_company_and_invents_no_prices(): void
    {
        $lab = $this->bootInsurance(false);
        $other = $this->createLab('Real Lab');

        $this->artisan('db:seed', ['--class' => DemoSeeder::class])->assertSuccessful();

        $demo = Company::query()->withoutGlobalScopes()->where('slug', 'demo-lab')->first();
        $this->assertTrue(InsuranceSettings::enabled($demo->id));
        $insurers = DB::table('insurers')->where('company_id', $demo->id)->get();
        $this->assertGreaterThanOrEqual(3, $insurers->count());
        $this->assertTrue($insurers->every(fn ($i) => str_starts_with($i->name, 'Sample ')), 'clearly marked as samples, no real insurer names');
        $this->assertSame(0, DB::table('panel_test_rules')->where('company_id', $demo->id)->whereNotNull('contract_price')->count(), 'no invented contract prices');
        $this->assertSame(0, DB::table('insurers')->where('company_id', $other['company']->id)->count());
        $this->assertFalse(InsuranceSettings::switchedOn($other['company']->id));
        $this->assertFalse(InsuranceSettings::switchedOn($lab['company']->id));
    }

    /** Remove system accounts the way they did not exist in an older lab (the delete guard trigger is paused for the fixture only). */
    private function dropSystemAccounts(string $companyId, array $codes): void
    {
        $this->needsPostgres();
        DB::unprepared('ALTER TABLE accounting_chart_of_accounts DISABLE TRIGGER USER');
        DB::table('accounting_chart_of_accounts')->where('company_id', $companyId)->whereIn('code', $codes)->delete();
        DB::unprepared('ALTER TABLE accounting_chart_of_accounts ENABLE TRIGGER USER');
    }
}
