<?php

namespace App\Providers;

use App\Jobs\Messaging\AutoSendReportJob;
use App\Models\Result\Report;
use App\Services\Messaging\WhatsApp\WhatsAppConfig;
use Illuminate\Support\ServiceProvider;
use Throwable;

/** WhatsApp (addendum 25): the "report released -> send automatically" hook. */
class WhatsAppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(WhatsAppConfig::class);
    }

    public function boot(): void
    {
        // released_at going from empty to set = the report may leave the lab (paid, or released with an override). A new version after an
        // amendment is released the same way, so it is sent again (the sender words it as "amended").
        Report::updated(function (Report $report): void {
            if (! $report->wasChanged('released_at') || $report->released_at === null || $report->status !== 'final') {
                return;
            }

            try {
                AutoSendReportJob::dispatch((string) $report->getKey())->forTenant((string) $report->company_id)->afterCommit();
            } catch (Throwable $e) {
                report($e); // never break releasing a report
            }
        });
    }
}
