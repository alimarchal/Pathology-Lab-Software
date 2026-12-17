<?php

namespace App\Console\Commands;

use Database\Seeders\TestCatalogSeeder;
use Illuminate\Console\Command;

class SeedCatalogCommand extends Command
{
    protected $signature = 'lab:seed-catalog {company_id : Company id, or "all"}';

    protected $description = 'Seed the standard pathology test catalog (idempotent, create-if-missing, no prices) for a company';

    public function handle(): int
    {
        $arg = $this->argument('company_id');
        $seeder = new TestCatalogSeeder;
        $result = $arg === 'all' ? $seeder->run() : [$arg => $seeder->seedCompany((int) $arg)];
        foreach ($result as $id => $stats) {
            $this->info("Company {$id}:");
            foreach ($stats as $k => $v) {
                $this->line('  '.$k.': '.(is_array($v) ? json_encode($v) : $v));
            }
        }

        return self::SUCCESS;
    }
}
