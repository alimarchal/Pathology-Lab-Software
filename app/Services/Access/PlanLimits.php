<?php

namespace App\Services\Access;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

/** `max_users` / `max_branches` on the company row. NULL = unlimited. Counts ACTIVE staff users and ACTIVE branches (patient logins are free). */
class PlanLimits
{
    /** Call inside the transaction that creates the row: the company row is locked so two admins cannot both take the last seat. */
    public function assertCanAddUser(Company|string $company): void
    {
        $this->assert($company, 'max_users', 'users', fn (string $id) => DB::table('users')->where('company_id', $id)->where('account_type', 'staff')->where('is_active', true)->whereNull('deleted_at')->count());
    }

    public function assertCanAddBranch(Company|string $company): void
    {
        $this->assert($company, 'max_branches', 'branches', fn (string $id) => DB::table('branches')->where('company_id', $id)->where('is_active', true)->whereNull('deleted_at')->count());
    }

    /** @return array{users: array{used: int, max: ?int}, branches: array{used: int, max: ?int}, enabled_modules: ?list<string>} */
    public function usage(Company|string $company): array
    {
        $id = $company instanceof Company ? $company->getKey() : $company;
        $row = DB::table('companies')->where('id', $id)->first(['max_users', 'max_branches', 'enabled_modules']);

        return [
            'users' => ['used' => DB::table('users')->where('company_id', $id)->where('account_type', 'staff')->where('is_active', true)->whereNull('deleted_at')->count(), 'max' => $row->max_users],
            'branches' => ['used' => DB::table('branches')->where('company_id', $id)->where('is_active', true)->whereNull('deleted_at')->count(), 'max' => $row->max_branches],
            'enabled_modules' => $row->enabled_modules === null ? null : json_decode($row->enabled_modules, true),
        ];
    }

    private function assert(Company|string $company, string $column, string $label, \Closure $count): void
    {
        $id = $company instanceof Company ? $company->getKey() : $company;
        $max = DB::table('companies')->where('id', $id)->lockForUpdate()->value($column);

        if ($max !== null && $count($id) >= (int) $max) {
            throw new PlanLimitExceeded($label, (int) $max);
        }
    }
}
