<?php

namespace App\Console\Commands;

use Database\Seeders\TestCatalogSeeder;
use Illuminate\Console\Command;

class SeedCatalogCommand extends Command
{
    protected $signature = 'lab:seed-catalog
        {company_id : Company id, or "all"}
        {--refresh : Update seeder-owned rows in place (tests, parameters, options, aliases, packages, reference ranges still marked needs_review) so catalog corrections reach an already-seeded company; never deletes lab-added rows or signed-off ranges}
        {--dry-run : With --refresh (or without): run everything inside a transaction and roll it back, printing the counts only}';

    protected $description = 'Seed the standard pathology test catalog (idempotent; create-if-missing by default, --refresh also corrects seeder-owned rows; reference prices only fill unpriced tests)';

    public function handle(): int
    {
        $arg = $this->argument('company_id');
        $refresh = (bool) $this->option('refresh');
        $dry = (bool) $this->option('dry-run');
        $seeder = new TestCatalogSeeder;
        $result = $arg === 'all' ? $seeder->run(null, $refresh, $dry) : [$arg => $seeder->seedCompany($arg, $refresh, $dry)];
        foreach ($result as $id => $stats) {
            $this->info("Company {$id}:");
            foreach ($stats as $k => $v) {
                $this->line('  '.$k.': '.(is_array($v) ? json_encode($v) : $v));
            }
        }

        return self::SUCCESS;
    }
}
