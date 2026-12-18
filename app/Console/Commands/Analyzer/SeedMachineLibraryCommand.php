<?php

namespace App\Console\Commands\Analyzer;

use App\Services\Analyzer\MachineSeeder;
use Illuminate\Console\Command;

class SeedMachineLibraryCommand extends Command
{
    protected $signature = 'analyzer:seed-library';

    protected $description = 'Load or refresh the curated machine library (analyzers common in Pakistani labs). Idempotent; never touches instruments or profiles.';

    public function handle(MachineSeeder $seeder): int
    {
        $r = $seeder->seed();
        $this->line("Machine library: {$r['created']} added, {$r['updated']} refreshed.");

        return self::SUCCESS;
    }
}
