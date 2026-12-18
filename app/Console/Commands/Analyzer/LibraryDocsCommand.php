<?php

namespace App\Console\Commands\Analyzer;

use App\Services\Analyzer\MachineDocs;
use Illuminate\Console\Command;

class LibraryDocsCommand extends Command
{
    protected $signature = 'analyzer:library-docs';

    protected $description = 'Regenerate docs/analyzer-machines.md from the machine library.';

    public function handle(): int
    {
        file_put_contents(base_path('docs/analyzer-machines.md'), MachineDocs::render());
        $this->info('docs/analyzer-machines.md written.');

        return self::SUCCESS;
    }
}
