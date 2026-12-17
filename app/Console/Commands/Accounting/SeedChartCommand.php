<?php

namespace App\Console\Commands\Accounting;

use App\Models\Company;
use App\Services\Accounting\ChartSeeder;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class SeedChartCommand extends Command
{
    protected $signature = 'lab:seed-chart {company : company id, slug, or "all"}';

    protected $description = 'Seed the Pakistani lab chart of accounts (PKR), account roles, cash drawers per branch and revenue per department. Safe to re-run.';

    public function handle(ChartSeeder $seeder, CurrentTenant $tenant): int
    {
        $arg = (string) $this->argument('company');
        $companies = $tenant->withoutTenancy(fn () => $arg === 'all' ? Company::query()->orderBy('name')->get() : Company::query()->when(Str::isUuid($arg), fn ($q) => $q->where('id', $arg)->orWhere('slug', $arg), fn ($q) => $q->where('slug', $arg))->get());

        if ($companies->isEmpty()) {
            $this->error("No company matches [{$arg}].");

            return self::FAILURE;
        }

        foreach ($companies as $company) {
            $made = $seeder->seed($company->id);
            $seeder->grantDefaultPermissions($company->id);
            $this->line("{$company->name}: {$made['accounts']} accounts, {$made['roles']} roles, {$made['branches']} branch cash accounts, {$made['departments']} department revenue accounts created.");
        }

        return self::SUCCESS;
    }
}
