<?php

namespace App\Services\Accounting;

use App\Models\Accounting\Account;
use App\Models\Accounting\AccountRole;
use App\Models\Accounting\AccountType;
use App\Models\Accounting\BankAccount;
use App\Models\Rbac\Role;
use App\Support\Accounting\LabChartTemplate;
use App\Support\Database\Engine;
use App\Support\Rbac\DefaultRoles;
use App\Support\Rbac\PermissionCatalog;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Seeds the lab chart of accounts (PKR) for a company and maps the account roles. Idempotent: running it again adds only what is missing
 * (new branches get a cash drawer account, new departments a revenue account) and never touches accounts a user renamed or remapped.
 */
class ChartSeeder
{
    public function __construct(private readonly CurrentTenant $tenant) {}

    /** @return array{accounts: int, roles: int, branches: int, departments: int} what was created in this run */
    public function seed(string $companyId): array
    {
        return $this->tenant->runAs($companyId, null, fn () => DB::transaction(function () use ($companyId) {
            $created = ['accounts' => 0, 'roles' => 0, 'branches' => 0, 'departments' => 0];
            $types = AccountType::query()->get()->keyBy('code');
            $byCode = Account::query()->get()->keyBy(fn (Account $a) => strtolower($a->code));

            foreach (LabChartTemplate::accounts() as $code => [$name, $type, $section, $parent, $isGroup, $role, $cashFlow, $contra, $ur]) {
                $account = $byCode->get(strtolower($code));
                if ($account === null) {
                    $t = $types[$type];
                    $account = Account::query()->create([
                        'code' => $code, 'name' => $name, 'name_ur' => $ur, 'account_type_id' => $t->id, 'parent_id' => $parent === null ? null : $byCode[strtolower($parent)]->id,
                        'normal_balance' => $contra ? ($t->normal_balance === 'debit' ? 'credit' : 'debit') : $t->normal_balance, 'is_group' => $isGroup, 'is_contra' => $contra,
                        'is_system' => true, 'section' => $section, 'cash_flow' => $cashFlow,
                    ]);
                    $byCode->put(strtolower($code), $account);
                    $created['accounts']++;
                }

                if ($role !== null && $this->mapRole($role, $account->id)) {
                    $created['roles']++;
                }
            }

            // bank / card / wallet registers (reconciliation targets)
            foreach ([['bank', '1121', 'Main current account', 'bank'], ['card_clearing', '1130', 'Card POS clearing', 'card_clearing'], ['wallet', '1135', 'Mobile wallet clearing', 'wallet']] as [, $code, $name, $kind]) {
                $this->bankRegister($byCode[$code]->id, $kind, $name, null, true);
            }

            foreach (DB::table('branches')->where('company_id', $companyId)->whereNull('deleted_at')->orderBy('code')->get(['id']) as $branch) {
                $created['branches'] += $this->ensureBranch($companyId, $branch->id) ? 1 : 0;
            }
            foreach (DB::table('departments')->where('company_id', $companyId)->whereNull('deleted_at')->orderBy('sort_order')->orderBy('code')->get(['id']) as $department) {
                $created['departments'] += $this->ensureDepartment($companyId, $department->id) ? 1 : 0;
            }

            app(AccountRoles::class)->forget($companyId);

            return $created;
        }));
    }

    /**
     * Existing companies were provisioned before the accounting permissions existed: add them (additively, nothing is removed or reset) to
     * the default Owner / Accountant roles (all) and Branch Manager (view + reports).
     */
    public function grantDefaultPermissions(string $companyId): void
    {
        DefaultRoles::ensurePermissions();
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($companyId);

        try {
            foreach (['Owner' => PermissionCatalog::accounting(), 'Accountant' => PermissionCatalog::accounting(['opening_balances']), 'Branch Manager' => ['accounting.view', 'accounting.reports']] as $name => $permissions) {
                Role::query()->where('name', $name)->where('company_id', $companyId)->get()->each(fn (Role $role) => $role->givePermissionTo($permissions));
            }
        } finally {
            $registrar->setPermissionsTeamId($previous);
            $registrar->forgetCachedPermissions();
        }
    }

    /** Cash-in-hand account of one branch (role cash + branch). True when it was created now. */
    public function ensureBranch(string $companyId, string $branchId): bool
    {
        return $this->tenant->runAs($companyId, null, function () use ($companyId, $branchId) {
            if (DB::table('accounting_account_roles')->where('company_id', $companyId)->where('role', 'cash')->where('branch_id', $branchId)->exists()) {
                return false;
            }

            $branch = DB::table('branches')->where('company_id', $companyId)->where('id', $branchId)->first(['code', 'name']);
            if ($branch === null) {
                return false;
            }

            $group = Account::query()->where('code', LabChartTemplate::GROUP_CASH)->first();
            if ($group === null) {
                return false;
            }

            $account = Account::query()->where('code', '1110-'.strtoupper($branch->code))->first() ?? Account::query()->create([
                'code' => '1110-'.strtoupper($branch->code), 'name' => 'Cash in Hand - '.$branch->name, 'account_type_id' => $group->account_type_id, 'parent_id' => $group->id,
                'normal_balance' => 'debit', 'is_system' => true, 'section' => 'current_asset', 'cash_flow' => 'cash', 'branch_id' => $branchId,
            ]);
            $this->mapRole('cash', $account->id, $branchId);
            $this->bankRegister($account->id, 'cash', 'Cash drawer - '.$branch->name, $branchId, false);

            return true;
        });
    }

    /** Revenue account of one lab department (role revenue + department). True when it was created now. */
    public function ensureDepartment(string $companyId, string $departmentId): bool
    {
        return $this->tenant->runAs($companyId, null, function () use ($companyId, $departmentId) {
            if (DB::table('accounting_account_roles')->where('company_id', $companyId)->where('role', 'revenue')->where('department_id', $departmentId)->exists()) {
                return false;
            }

            $department = DB::table('departments')->where('company_id', $companyId)->where('id', $departmentId)->first(['name']);
            $group = Account::query()->where('code', LabChartTemplate::GROUP_REVENUE)->first();
            if ($department === null || $group === null) {
                return false;
            }

            $next = 4101;
            $used = Account::query()->where('parent_id', $group->id)->pluck('code')->all();
            while (in_array((string) $next, $used, true)) {
                $next++;
            }

            $account = Account::query()->create([
                'code' => (string) $next, 'name' => 'Revenue - '.$department->name, 'account_type_id' => $group->account_type_id, 'parent_id' => $group->id,
                'normal_balance' => 'credit', 'is_system' => true, 'section' => 'revenue', 'department_id' => $departmentId,
            ]);
            $this->mapRole('revenue', $account->id, null, $departmentId);

            return true;
        });
    }

    private function mapRole(string $role, string $accountId, ?string $branchId = null, ?string $departmentId = null): bool
    {
        $nil = '00000000-0000-0000-0000-000000000000';
        $exists = AccountRole::query()->where('role', $role)
            ->whereRaw(Engine::optionalId('branch_id')." = COALESCE(?::uuid, '{$nil}'::uuid)", [$branchId])
            ->whereRaw(Engine::optionalId('department_id')." = COALESCE(?::uuid, '{$nil}'::uuid)", [$departmentId])->exists();
        if ($exists) {
            return false;
        }

        AccountRole::query()->create(['role' => $role, 'account_id' => $accountId, 'branch_id' => $branchId, 'department_id' => $departmentId]);

        return true;
    }

    private function bankRegister(string $accountId, string $kind, string $name, ?string $branchId, bool $default): void
    {
        if (BankAccount::query()->where('account_id', $accountId)->exists()) {
            return;
        }

        BankAccount::query()->create(['account_id' => $accountId, 'kind' => $kind, 'name' => $name, 'branch_id' => $branchId, 'is_default' => $default]);
    }
}
