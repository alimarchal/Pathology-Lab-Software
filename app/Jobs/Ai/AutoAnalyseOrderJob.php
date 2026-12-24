<?php

namespace App\Jobs\Ai;

use App\Exceptions\LabRuleViolation;
use App\Jobs\Concerns\TenantAware;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Services\Ai\AiAnalysisService;
use App\Services\Ai\AiSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Automatic trigger (setting auto_on_entered, off by default: a person presses "Analyse with AI"): one analysis per test whose results are all entered, so each
 * test's own report carries its own text. The same values are never sent twice (AiAnalysisService::request); corrected values are, once.
 * Same gates, budget and rate limit as a manual request.
 */
class AutoAnalyseOrderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, TenantAware;

    public int $tries = 1;

    public function __construct(public readonly string $orderId) {}

    public function handle(AiAnalysisService $service, AiSettings $settings): void
    {
        Cache::forget(self::key($this->orderId)); // results saved from here on start a new round

        if (! $settings->autoOnEntered()) {
            return;
        }

        $order = Order::query()->find($this->orderId);

        if ($order === null) {
            return;
        }

        $items = OrderItem::query()->where('order_id', $order->getKey())->where('item_type', 'test')->whereIn('status', ['resulted', 'verified', 'approved'])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('results')->whereColumn('results.company_id', 'order_items.company_id')->whereColumn('results.order_item_id', 'order_items.id'))->orderBy('created_at')->get();

        foreach ($items as $item) {
            try {
                $service->request($order, null, $item, 'auto');
            } catch (LabRuleViolation $e) {
                logger()->info('AI auto-analysis skipped', ['reason' => $e->reason]); // reason code only, never PHI
            }
        }
    }

    /** Debounce key: one waiting job per order. */
    public static function key(string $orderId): string
    {
        return "ai:auto:{$orderId}";
    }
}
