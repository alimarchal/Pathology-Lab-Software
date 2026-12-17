<?php

namespace Tests\Feature\Accounting;

use App\Models\Lab\Department;
use App\Services\Accounting\AccountRoles;
use App\Support\Accounting\LabChartTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

class ChartSeederTest extends TestCase
{
    use BuildsAccountingWorld, BuildsLabFixtures, RefreshDatabase;

    private function counts(string $companyId): array
    {
        return array_map(fn ($t) => DB::table($t)->where('company_id', $companyId)->count(), ['accounting_chart_of_accounts' => 'accounting_chart_of_accounts', 'roles' => 'accounting_account_roles', 'banks' => 'accounting_bank_accounts']);
    }

    public function test_the_command_seeds_one_company_and_is_idempotent(): void
    {
        $a = $this->bootLab('Seed A');
        $b = $this->bootLab('Seed B');

        $this->assertSame(0, Artisan::call('lab:seed-chart', ['company' => $a['company']->slug]));
        $this->assertStringContainsString('accounts', Artisan::output());
        $first = $this->counts($a['company']->id);
        $this->assertGreaterThan(55, $first['accounting_chart_of_accounts']);
        $this->assertSame(0, DB::table('accounting_chart_of_accounts')->where('company_id', $b['company']->id)->count(), 'other company untouched');

        $this->assertSame(0, Artisan::call('lab:seed-chart', ['company' => $a['company']->slug]));
        $this->assertSame($first, $this->counts($a['company']->id));
        $this->assertStringContainsString('0 accounts, 0 roles', Artisan::output());

        $this->assertSame(0, Artisan::call('lab:seed-chart', ['company' => 'all']));
        $this->assertGreaterThan(0, DB::table('accounting_chart_of_accounts')->where('company_id', $b['company']->id)->count());
        $this->assertSame($first, $this->counts($a['company']->id));
        $this->assertSame(1, Artisan::call('lab:seed-chart', ['company' => 'nobody']));
    }

    public function test_every_role_the_posting_code_needs_is_mapped_and_nothing_is_hard_coded(): void
    {
        $lab = $this->bootAccounting();
        $roles = app(AccountRoles::class);

        foreach (array_diff(LabChartTemplate::roles(), ['revenue']) as $role) { // revenue is resolved per department
            $this->assertNotNull($roles->find($lab['company']->id, $role, $lab['branch']->id), "role {$role} is not mapped");
        }
        foreach (['ar', 'ar_corporate', 'cash', 'bank', 'card_clearing', 'wallet', 'customer_advances', 'inventory', 'ap', 'commission_payable', 'tax_payable', 'discount_allowed', 'commission_expense', 'reagent_expense', 'cash_over_short', 'bank_charges', 'revenue_package', 'retained_earnings', 'opening_balance_equity'] as $role) {
            $this->assertNotNull($roles->find($lab['company']->id, $role, $lab['branch']->id), "required role {$role} missing");
        }

        // account numbering follows the five classes of a Pakistani lab's books
        $codes = DB::table('accounting_chart_of_accounts')->where('company_id', $lab['company']->id)->pluck('code')->all();
        foreach (['1000', '2000', '3000', '4000', '5000'] as $root) {
            $this->assertContains($root, $codes);
        }
        $this->assertSame('PKR', config('accounting.currency'));
    }

    public function test_a_new_branch_and_a_new_department_get_their_accounts_on_first_use(): void
    {
        $lab = $this->bootAccounting();
        $lhr = $this->secondBranch($lab);
        $roles = app(AccountRoles::class);

        $cash = $roles->accountId($lab['company']->id, 'cash', $lhr->id);
        $this->assertNotSame($roles->accountId($lab['company']->id, 'cash', $lab['branch']->id), $cash);
        $this->assertSame('1110-LHR', DB::table('accounting_chart_of_accounts')->where('id', $cash)->value('code'));
        $this->assertSame($cash, $roles->accountId($lab['company']->id, 'cash', $lhr->id), 'second lookup reuses it');

        $dept = $this->asSystem(fn () => Department::factory()->create(['company_id' => $lab['company']->id, 'code' => 'XRAY', 'name' => 'Radiology']));
        $rev = $roles->accountId($lab['company']->id, 'revenue', null, $dept->id);
        $this->assertStringContainsString('Radiology', (string) DB::table('accounting_chart_of_accounts')->where('id', $rev)->value('name'));
        $this->assertSame($dept->id, DB::table('accounting_chart_of_accounts')->where('id', $rev)->value('department_id'));
    }

    public function test_seeding_grants_the_accountant_and_owner_the_accounting_permissions(): void
    {
        $lab = $this->bootAccounting();
        $can = fn ($user) => $this->as($user)->getJson('/accounting')->json('can') ?? [];

        $this->assertTrue($can($lab['accountant'])['journal_post']);
        $this->assertTrue($can($lab['owner'])['periods_manage']);
        $this->as($lab['reception'])->getJson('/accounting')->assertForbidden();
        $manager = $can($lab['manager']);
        $this->assertTrue($manager['reports']);
        $this->assertFalse($manager['journal_post']);
    }
}
