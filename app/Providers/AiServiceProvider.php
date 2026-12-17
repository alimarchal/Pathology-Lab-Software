<?php

namespace App\Providers;

use App\Jobs\Ai\AutoAnalyseOrderJob;
use App\Models\Result\Result;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

/** Optional auto-trigger: when a result reaches `entered`, queue ONE debounced analysis per order (only if the platform switch AI_ENABLED is on). */
class AiServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $hook = function (Result $result): void {
            if (! config('ai.enabled') || $result->status !== 'entered') {
                return;
            }

            $order = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('order_items.id', $result->order_item_id)->first(['orders.id', 'orders.branch_id']);

            if ($order === null || ! Cache::add("ai:auto:{$order->id}", 1, 120)) {
                return;
            }

            AutoAnalyseOrderJob::dispatch((string) $order->id)->forTenant((string) $result->company_id, (string) $order->branch_id)->delay(now()->addSeconds(90))->afterCommit();
        };

        Result::created(fn (Result $r) => $hook($r));
        Result::updated(fn (Result $r) => $r->wasChanged('status') && $hook($r));
    }
}
