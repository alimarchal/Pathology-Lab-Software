<?php

namespace App\Console\Commands\Analyzer;

use App\Models\Company;
use App\Services\Analyzer\ProfileService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

class SeedAnalyzerProfilesCommand extends Command
{
    protected $signature = 'analyzer:seed-profiles {company_id : Company id or "all"}';

    protected $description = 'Create the generic analyzer-family profiles (haematology, chemistry, immunoassay, ...) for a company. Create-if-missing: edited or deleted profiles are never touched.';

    public function handle(ProfileService $profiles, CurrentTenant $tenant): int
    {
        $ids = $this->argument('company_id') === 'all' ? $tenant->withoutTenancy(fn () => Company::query()->pluck('id')->all()) : [$this->argument('company_id')];
        foreach ($ids as $id) {
            $this->line("Company {$id}: ".$profiles->seedCompany((string) $id).' profile(s) created');
        }

        return self::SUCCESS;
    }
}
