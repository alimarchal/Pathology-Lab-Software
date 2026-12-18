<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use Illuminate\Support\Facades\DB;

/**
 * Posting asks for a ROLE (ar, cash, revenue per department, discount_allowed ...), never for an account id or code.
 * Lookup order: role+branch+department, role+branch, role+department, role alone. Branch cash drawers and department revenue accounts that
 * do not exist yet are provisioned on first use (a new branch or department never blocks billing).
 */
class AccountRoles
{
    /** Roles added to the chart template after companies were first seeded; mapped on first use. A role an admin removed on purpose is never re-created (posting fails loud instead). @var list<string> */
    public const ADDED_AFTER_FIRST_RELEASE = ['courier_expense', 'ar_insurer', 'contractual_adjustment'];

    /** @var array<string, array<int, object>> company id => role rows */
    private array $cache = [];

    public function __construct(private readonly ChartSeeder $seeder) {}

    public function forget(?string $companyId = null): void
    {
        if ($companyId === null) {
            $this->cache = [];

            return;
        }

        unset($this->cache[$companyId]);
    }

    /** True when the company has a seeded chart (accounting is switched on for it). */
    public function active(string $companyId): bool
    {
        return $this->rows($companyId) !== [];
    }

    public function accountId(string $companyId, string $role, ?string $branchId = null, ?string $departmentId = null): string
    {
        return $this->find($companyId, $role, $branchId, $departmentId)
            ?? $this->provision($companyId, $role, $branchId, $departmentId)
            ?? throw new AccountingException("No account is mapped to the role [{$role}]".($branchId ? ' for this branch' : '').($departmentId ? ' / department' : '').'. Run: php artisan lab:seed-chart', 'account_role_missing', 409, ['role' => $role]);
    }

    public function find(string $companyId, string $role, ?string $branchId = null, ?string $departmentId = null): ?string
    {
        $best = null;
        $bestScore = -1;

        foreach ($this->rows($companyId) as $row) {
            if ($row->role !== $role) {
                continue;
            }
            if (($row->branch_id !== null && $row->branch_id !== $branchId) || ($row->department_id !== null && $row->department_id !== $departmentId)) {
                continue;
            }
            $score = ($row->branch_id !== null ? 2 : 0) + ($row->department_id !== null ? 1 : 0);
            if ($score > $bestScore) {
                [$best, $bestScore] = [$row->account_id, $score];
            }
        }

        return $best;
    }

    /** @return array<int, object> */
    private function rows(string $companyId): array
    {
        return $this->cache[$companyId] ??= DB::table('accounting_account_roles')->where('company_id', $companyId)->get(['role', 'branch_id', 'department_id', 'account_id'])->all();
    }

    private function provision(string $companyId, string $role, ?string $branchId, ?string $departmentId): ?string
    {
        if (! $this->active($companyId)) {
            return null;
        }

        $made = match (true) {
            $role === 'cash' && $branchId !== null => $this->seeder->ensureBranch($companyId, $branchId),
            in_array($role, ['revenue'], true) && $departmentId !== null => $this->seeder->ensureDepartment($companyId, $departmentId),
            // a role added to the chart template after this company was seeded (e.g. courier expense): seeding is additive, so run it again
            $branchId === null && $departmentId === null && in_array($role, self::ADDED_AFTER_FIRST_RELEASE, true) => array_sum($this->seeder->seed($companyId)) > 0,
            default => false,
        };

        if (! $made) {
            return null;
        }

        $this->forget($companyId);

        return $this->find($companyId, $role, $branchId, $departmentId);
    }
}
