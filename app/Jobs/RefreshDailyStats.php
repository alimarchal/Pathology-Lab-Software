<?php

namespace App\Jobs;

use App\Services\DailyStatsRefresher;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Rebuilds the dashboard summary tables for the last N days (today in each company's own timezone counts as day 0).
 * The aggregation SQL always carries an explicit company_id, so the job works without a tenant context; one company's failure
 * does not stop the others. Scheduled every few minutes (N=1) and nightly (N=7) from routes/console.php.
 */
class RefreshDailyStats implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $days = 1, public ?string $companyId = null) {}

    public function handle(DailyStatsRefresher $refresher): void
    {
        $companies = DB::table('companies')->whereNull('deleted_at')->where('is_active', true)
            ->when($this->companyId, fn ($q) => $q->where('id', $this->companyId))->get(['id', 'timezone']);

        foreach ($companies as $company) {
            try {
                $today = CarbonImmutable::now($company->timezone)->startOfDay();
                $refresher->refresh($company->id, $today->subDays($this->days), $today);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
