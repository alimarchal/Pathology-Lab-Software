<?php

namespace App\Jobs\Messaging;

use App\Jobs\Concerns\TenantAware;
use App\Models\Result\Report;
use App\Services\Messaging\WhatsApp\AutoReportSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** After a report is released: apply the company's automatic-WhatsApp rule (see AutoReportSender). Never part of the release transaction. */
class AutoSendReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, TenantAware;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly string $reportId) {}

    public function handle(AutoReportSender $sender): void
    {
        $report = Report::query()->find($this->reportId);

        if ($report !== null) {
            $sender->onReleased($report);
        }
    }
}
