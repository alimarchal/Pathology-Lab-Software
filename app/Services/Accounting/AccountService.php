<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use App\Models\Accounting\Account;
use App\Models\Accounting\AccountRole;
use App\Support\Accounting\LabChartTemplate;
use App\Support\Database\Engine;
use Illuminate\Support\Facades\DB;

/** Chart of accounts maintenance: add an account under a group, rename / deactivate, map account roles. */
class AccountService
{
    public function __construct(private readonly AccountRoles $roles) {}

    /** @param  array<string, mixed>  $d */
    public function create(array $d): Account
    {
        return DB::transaction(function () use ($d) {
            $parent = Account::query()->with('type')->lockForUpdate()->findOrFail($d['parent_id']);
            if (! $parent->is_group) {
                throw new AccountingException('New accounts go under a group account.', 'parent_not_group', 422);
            }

            $contra = (bool) ($d['is_contra'] ?? false);
            $normal = $parent->type->normal_balance;

            return Account::query()->create([
                'code' => $d['code'], 'name' => $d['name'], 'name_ur' => $d['name_ur'] ?? null, 'parent_id' => $parent->id, 'account_type_id' => $parent->account_type_id,
                'normal_balance' => $contra ? ($normal === 'debit' ? 'credit' : 'debit') : $normal, 'is_group' => (bool) ($d['is_group'] ?? false), 'is_contra' => $contra,
                'section' => $d['section'] ?? $parent->section, 'cash_flow' => $d['cash_flow'] ?? $parent->cash_flow,
                'branch_id' => $d['branch_id'] ?? null, 'department_id' => $d['department_id'] ?? null, 'description' => $d['description'] ?? null,
            ])->load('type');
        });
    }

    /** @param  array<string, mixed>  $d */
    public function update(Account $account, array $d): Account
    {
        return DB::transaction(function () use ($account, $d) {
            $account = Account::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();

            if (array_key_exists('is_active', $d) && ! $d['is_active'] && $account->is_active) {
                $role = AccountRole::query()->where('account_id', $account->id)->value('role');
                if ($role !== null) {
                    throw new AccountingException("Account {$account->code} plays the role [{$role}] and cannot be deactivated: map the role to another account first.", 'account_in_use', 409);
                }
                if (Account::query()->where('parent_id', $account->id)->where('is_active', true)->exists()) {
                    throw new AccountingException('Deactivate the sub-accounts first.', 'has_children', 409);
                }
            }

            $account->fill(array_intersect_key($d, array_flip(['name', 'name_ur', 'is_active', 'description'])))->save();

            return $account->refresh();
        });
    }

    /** Point a role (optionally for one branch / department) at an account of a suitable type. */
    public function mapRole(string $role, string $accountId, ?string $branchId = null, ?string $departmentId = null): AccountRole
    {
        if (! in_array($role, LabChartTemplate::roles(), true)) {
            throw new AccountingException("Unknown account role [{$role}].", 'unknown_role', 422);
        }

        return DB::transaction(function () use ($role, $accountId, $branchId, $departmentId) {
            $account = Account::query()->with('type')->findOrFail($accountId);
            if ($account->is_group || ! $account->is_active) {
                throw new AccountingException('A role must point at an active posting account.', 'role_account', 422);
            }
            $expected = $this->expectedType($role);
            if ($expected !== null && $account->type->code !== $expected) {
                throw new AccountingException("The role [{$role}] needs a ".strtolower($expected).' account.', 'role_account_type', 422);
            }

            $nil = '00000000-0000-0000-0000-000000000000';
            $row = AccountRole::query()->where('role', $role)
                ->whereRaw(Engine::optionalId('branch_id')." = COALESCE(?::uuid, '{$nil}'::uuid)", [$branchId])
                ->whereRaw(Engine::optionalId('department_id')." = COALESCE(?::uuid, '{$nil}'::uuid)", [$departmentId])->lockForUpdate()->first();

            $row === null
                ? $row = AccountRole::query()->create(['role' => $role, 'account_id' => $accountId, 'branch_id' => $branchId, 'department_id' => $departmentId])
                : $row->forceFill(['account_id' => $accountId])->save();

            $this->roles->forget($account->company_id);

            return $row;
        });
    }

    private function expectedType(string $role): ?string
    {
        return match (true) {
            in_array($role, ['cash', 'bank', 'card_clearing', 'wallet', 'ar', 'ar_corporate', 'ar_insurer', 'inventory', 'inventory_transit', 'prepaid', 'supplier_advances'], true) => 'ASSET',
            in_array($role, ['ap', 'commission_payable', 'customer_advances', 'tax_payable', 'withholding_payable', 'accrued_expenses'], true) => 'LIABILITY',
            in_array($role, ['capital', 'retained_earnings', 'drawings', 'opening_balance_equity'], true) => 'EQUITY',
            in_array($role, ['revenue', 'revenue_package', 'revenue_other', 'discount_allowed', 'contractual_adjustment', 'other_income'], true) => 'INCOME',
            in_array($role, ['reagent_expense', 'inventory_adjustment', 'commission_expense', 'cash_over_short', 'bad_debt'], true) => 'EXPENSE',
            default => null,
        };
    }
}
