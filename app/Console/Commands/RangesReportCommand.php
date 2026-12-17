<?php

namespace App\Console\Commands;

use App\Support\Lab\RangeProvenance;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Pathologist sign-off aid: how many live reference ranges per provenance type, and how many are verified / still need review. */
class RangesReportCommand extends Command
{
    protected $signature = 'lab:ranges:report {company_id? : Company id (default: every company)} {--json : Machine-readable output}';

    protected $description = 'Count live reference ranges per source_type (verified, needs review) for the pathologist sign-off';

    public function handle(): int
    {
        $rows = DB::table('reference_ranges as rr')->join('companies as c', 'c.id', '=', 'rr.company_id')
            ->whereNull('rr.deleted_at')
            ->when($this->argument('company_id'), fn ($q, $id) => $q->where('rr.company_id', $id))
            ->groupBy('rr.company_id', 'c.name', 'rr.source_type')
            ->orderBy('c.name')->orderBy('rr.source_type')
            ->selectRaw("rr.company_id, c.name AS company, rr.source_type, count(*) AS ranges,
                count(*) FILTER (WHERE rr.verified_from_primary_source) AS verified,
                count(*) FILTER (WHERE rr.condition = 'needs_review') AS needs_review")
            ->get();

        if ($this->option('json')) {
            $this->line($rows->toJson());

            return self::SUCCESS;
        }

        foreach ($rows->groupBy('company_id') as $company) {
            $this->info($company->first()->company.' ('.$company->first()->company_id.')');
            $this->table(['source_type', 'meaning', 'ranges', 'verified from primary source', 'needs review'],
                $company->map(fn ($r) => [$r->source_type, RangeProvenance::label($r->source_type), $r->ranges, $r->verified, $r->needs_review])->all());
            $this->line(sprintf('  total %d, verified %d, needs review %d', $company->sum('ranges'), $company->sum('verified'), $company->sum('needs_review')));
        }

        if ($rows->isEmpty()) {
            $this->warn('No reference ranges found. Run lab:seed-catalog first.');
        }

        return self::SUCCESS;
    }
}
