<?php

namespace App\Providers;

use App\Jobs\Ai\AutoAnalyseOrderJob;
use App\Models\Ai\AiAnalysis;
use App\Models\Result\Result;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

/**
 * Auto-trigger: when a result reaches `entered` (or an entered value is corrected), start ONE debounced round per order (only if the platform switch
 * AI_ENABLED is on). And a safety rule that always holds: a corrected value takes the old AI text off the next report.
 */
class AiServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $hook = function (Result $result): void {
            if (! config('ai.enabled') || $result->status !== 'entered') {
                return;
            }

            $order = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('order_items.company_id', $result->company_id)->where('order_items.id', $result->order_item_id)->first(['orders.id', 'orders.branch_id']);

            if ($order === null || ! Cache::add(AutoAnalyseOrderJob::key((string) $order->id), 1, 120)) {
                return;
            }

            $queue = (string) config('ai.queue', 'deferred');
            $job = AutoAnalyseOrderJob::dispatch((string) $order->id)->forTenant((string) $result->company_id, (string) $order->branch_id)->onConnection($queue)->afterCommit();
            $queue === 'deferred' || $job->delay(now()->addSeconds(90));
        };

        Result::created(fn (Result $r) => $hook($r));
        Result::updated(function (Result $r) use ($hook): void {
            $corrected = $r->wasChanged(['value_numeric', 'value_text']);

            if ($corrected) {
                AiAnalysis::query()->where('printed_on_report', true)
                    ->where(fn ($q) => $q->where('order_item_id', $r->order_item_id)->orWhere(fn ($w) => $w->whereNull('order_item_id')
                        ->whereIn('order_id', DB::table('order_items')->where('company_id', $r->company_id)->where('id', $r->order_item_id)->select('order_id'))))
                    ->update(['printed_on_report' => false]);
            }

            if ($corrected || $r->wasChanged('status')) {
                $hook($r);
            }
        });
    }
}
