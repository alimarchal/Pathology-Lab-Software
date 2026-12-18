<?php

namespace App\Console\Commands\Ops;

use App\Services\Ops\Import\CsvTable;
use App\Services\Ops\Import\ImportContext;
use App\Services\Ops\Import\ImportService;
use Illuminate\Console\Command;

class ImportCommand extends Command
{
    protected $signature = 'lab:import
        {kind : patients | referrers | opening-balances | legacy-reports}
        {file : The CSV file}
        {--company= : Company id or slug (required)}
        {--branch= : Branch id or code (default: the main branch)}
        {--dry-run : Validate and preview only; nothing is written}
        {--skip-invalid : Import the valid rows and skip the ones with errors (default: any error stops the whole import)}
        {--map= : Column mapping when the headers are not recognised: "csv header=field,csv header=field"}
        {--date= : opening-balances: the go-live date, YYYY-MM-DD}
        {--files-dir= : legacy-reports: folder that holds the files named in the CSV (default: the CSV\'s folder)}
        {--zip= : legacy-reports: a zip that holds the files instead of a folder}';

    protected $description = 'Import patients, referring doctors, opening balances or legacy report PDFs from an old system (CSV). Transactional, idempotent, with a dry-run preview';

    public function handle(ImportService $import): int
    {
        try {
            if (! $this->option('company')) {
                throw new \InvalidArgumentException('--company=<id or slug> is required: every import belongs to one company.');
            }
            $kind = $import->kind((string) $this->argument('kind'));
            $company = $import->resolveCompany((string) $this->option('company'));
            $branchId = $import->companyBranchId($company->id, $this->option('branch') ?: null);
            $file = (string) $this->argument('file');
            if (! is_file($file)) {
                throw new \InvalidArgumentException("File not found: {$file}");
            }
            $table = CsvTable::fromFile($file);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $mapping = $import->autoMap($kind, $table->headers);
        if ($this->option('map')) {
            $mapping = $import->parseMapOption((string) $this->option('map')) + $mapping;
        }

        $dry = (bool) $this->option('dry-run');
        $ctx = new ImportContext($company->id, $branchId, null, $dry, [
            'go_live_date' => $this->option('date'), 'files_dir' => $this->option('files-dir') ?: dirname($file), 'zip' => $this->option('zip'),
        ]);

        $this->line(($dry ? 'DRY RUN (nothing is written) - ' : '').$kind->label().' into '.$company->name.' from '.basename($file));
        $this->line('Columns: '.implode(', ', array_map(fn ($f, $h) => "{$h} -> {$f}", array_keys($mapping), $mapping)));

        $r = $import->run($kind, $table, $mapping, $ctx, (bool) $this->option('skip-invalid'), basename($file));

        $this->table(['Rows', 'New', 'Duplicates (skipped)', 'Already imported (skipped)', 'With errors', 'Warnings'], [[$r['total'], $r['new'], $r['duplicates'], $r['already_imported'], $r['invalid'], $r['warnings']]]);
        foreach ($r['errors'] as $e) {
            $this->line("  line {$e['line']}: ".implode(' ', $e['messages']));
        }
        foreach ($r['blocking'] as $b) {
            $this->error($b);
        }
        foreach ($r['extra'] as $k => $v) {
            $this->line("  {$k}: ".(is_bool($v) ? ($v ? 'yes' : 'no') : (is_array($v) ? json_encode($v) : $v)));
        }

        if ($dry) {
            $this->info($r['blocking'] === [] && $r['invalid'] === 0 ? 'Looks good. Run again without --dry-run to import.' : 'Fix the points above, then run again.');

            return $r['blocking'] === [] && $r['invalid'] === 0 ? self::SUCCESS : self::FAILURE;
        }
        if (! $r['committed']) {
            $this->error('Nothing was imported.');

            return self::FAILURE;
        }
        $this->info("Imported {$r['created']} new row(s). Import run {$r['run_id']}.");

        return self::SUCCESS;
    }
}
