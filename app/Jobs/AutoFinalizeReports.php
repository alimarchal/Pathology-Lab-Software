<?php

namespace App\Jobs;

use App\Models\Order\Order;
use App\Models\User;
use App\Services\Reports\AutoFinalizeService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/** After results of an order were approved: issue the report groups that are complete and switched on (see AutoFinalizeService). Runs after the approving transaction committed. */
class AutoFinalizeReports implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $companyId, public ?string $branchId, public string $orderId, public string $userId)
    {
        $this->afterCommit();
    }

    public function handle(CurrentTenant $tenant, AutoFinalizeService $auto): void
    {
        $tenant->runAs($this->companyId, $this->branchId, function () use ($auto) {
            $order = Order::query()->find($this->orderId);
            $user = User::query()->find($this->userId);
            if ($order !== null && $user !== null) {
                $auto->run($order, $user);
            }
        });
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('report.auto_finalize.failed', ['order' => $this->orderId, 'error' => $e::class]); // never the message: it can carry PHI
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }
}
