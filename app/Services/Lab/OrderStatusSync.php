<?php

namespace App\Services\Lab;

use App\Events\Lab\ResultsReleased;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/** Derives the order status from its test lines (package header lines carry no result, so they are ignored). One aggregate query. */
class OrderStatusSync
{
    public function __construct(private CurrentTenant $tenant) {}

    public function refresh(string $orderId): ?string
    {
        $company = $this->tenant->companyId();
        $order = DB::table('orders')->where('company_id', $company)->where('id', $orderId)->lockForUpdate()->first(['id', 'status']);
        if ($order === null || $order->status === 'cancelled') {
            return $order?->status;
        }

        $counts = DB::table('order_items')->where('company_id', $company)->where('order_id', $orderId)->where('item_type', 'test')->where('status', '<>', 'cancelled')
            ->groupBy('status')->selectRaw('status, COUNT(*) AS n')->pluck('n', 'status');
        $total = $counts->sum();

        $status = match (true) {
            $total === 0 => $order->status,
            ($counts['approved'] ?? 0) === $total => 'completed',
            $counts->keys()->intersect(['in_progress', 'resulted', 'verified', 'approved'])->isNotEmpty() => 'in_progress',
            ($counts['pending'] ?? 0) === 0 => 'sample_collected',
            default => 'registered',
        };

        if ($status !== $order->status) {
            DB::table('orders')->forCompany()->where('id', $orderId)->update(['status' => $status, 'updated_at' => now()]);
            if ($status === 'completed') {
                event(new ResultsReleased($orderId));
            }
        }

        return $status;
    }
}
