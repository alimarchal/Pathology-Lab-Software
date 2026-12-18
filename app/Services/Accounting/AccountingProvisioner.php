<?php

namespace App\Services\Accounting;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One call that makes a company "ready for the books": chart of accounts, role -> account mapping, cash drawers / department revenue
 * accounts and the accounting period of the lab's current business day. Idempotent (re-running adds only what is missing), so it is
 * safe from company onboarding, the seeders, the lab:seed-chart command and the upgrade migration alike.
 */
class AccountingProvisioner
{
    public function __construct(private readonly ChartSeeder $chart, private readonly PeriodService $periods, private readonly CurrentTenant $tenant) {}

    /** @return array{accounts: int, roles: int, branches: int, departments: int} what the chart seeder created in this run */
    public function provision(string $companyId): array
    {
        // callers (seeders) may be inside a system bypass: the chart is written as the company, with the tenant guards on
        return $this->tenant->withTenancy(fn () => $this->run($companyId));
    }

    /** @return array{accounts: int, roles: int, branches: int, departments: int} */
    private function run(string $companyId): array
    {
        $made = $this->chart->seed($companyId);
        $this->chart->grantDefaultPermissions($companyId);

        $this->tenant->runAs($companyId, null, fn () => DB::transaction(function () use ($companyId): void {
            $this->periods->ensure($companyId, Carbon::parse($this->periods->today($companyId)));
        }));

        return $made;
    }
}
