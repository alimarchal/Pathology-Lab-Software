<?php

namespace App\Console\Commands;

use App\Jobs\RefreshDailyStats;
use Illuminate\Console\Command;

class RefreshStatsCommand extends Command
{
    protected $signature = 'lab:refresh-stats {--days=7 : How many days back (plus today) to rebuild} {--company= : Only this company id}';

    protected $description = 'Rebuild the dashboard summary tables (daily_branch_stats, daily_department_stats) now, in this process';

    public function handle(): int
    {
        RefreshDailyStats::dispatchSync(max(0, (int) $this->option('days')), $this->option('company') ?: null);
        $this->info('Dashboard summary tables refreshed.');

        return self::SUCCESS;
    }
}
