<?php

namespace App\Console\Commands;

use App\Services\Catalog\RangeCoverage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Writes the fill-in CSV (one row per band that still needs a numeric range) or the current ranges for review. Same files as the download buttons. */
class RangesTemplateCommand extends Command
{
    protected $signature = 'lab:ranges-template {--company= : Company id or slug (required)} {--export : Current ranges for review instead of the fill-in template} {--out= : File to write (default: standard output)}';

    protected $description = 'Generate the reference-range fill-in template (or export current ranges) as CSV';

    public function handle(RangeCoverage $coverage): int
    {
        $ref = (string) $this->option('company');
        $isUuid = (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $ref);
        $company = $ref === '' ? null : DB::table('companies')->whereNull('deleted_at')->where(fn ($q) => $q->where('slug', $ref)->when($isUuid, fn ($w) => $w->orWhere('id', $ref)))->first();
        if ($company === null) {
            $this->error('Give an existing company with --company=<id or slug>.');

            return self::FAILURE;
        }

        $out = $this->option('out') ? fopen((string) $this->option('out'), 'w') : fopen('php://output', 'w');
        if ($out === false) {
            $this->error('Cannot write the output file.');

            return self::FAILURE;
        }

        $n = -1;
        foreach ($this->option('export') ? $coverage->export($company->id) : $coverage->template($company->id) as $row) {
            fputcsv($out, $row);
            $n++;
        }
        fclose($out);

        $this->option('out') && $this->info("{$n} row(s) written to ".$this->option('out'));

        return self::SUCCESS;
    }
}
