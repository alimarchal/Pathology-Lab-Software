<?php

namespace App\Jobs\Ai;

use App\Exceptions\LabRuleViolation;
use App\Jobs\Concerns\TenantAware;
use App\Models\Order\Order;
use App\Services\Ai\AiAnalysisService;
use App\Services\Ai\AiSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Optional automatic trigger (advanced setting auto_on_entered): requests one analysis shortly after results reach `entered`. Same gates as a manual request. */
class AutoAnalyseOrderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, TenantAware;

    public int $tries = 1;

    public function __construct(public readonly string $orderId) {}

    public function handle(AiAnalysisService $service, AiSettings $settings): void
    {
        if (! $settings->autoOnEntered()) {
            return;
        }

        $order = Order::query()->find($this->orderId);

        if ($order === null) {
            return;
        }

        try {
            $service->request($order, null, null, 'auto');
        } catch (LabRuleViolation $e) {
            logger()->info('AI auto-analysis skipped', ['reason' => $e->reason]); // reason code only, never PHI
        }
    }
}
