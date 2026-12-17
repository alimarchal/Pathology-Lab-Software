<?php

namespace App\Jobs\Ai;

use App\Jobs\Concerns\TenantAware;
use App\Models\Ai\AiAnalysis;
use App\Services\Ai\AiAnalysisRunner;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Runs one queued AI analysis for one tenant. Idempotent: only a row still `queued` is claimed (atomic UPDATE), so a duplicate or
 * redelivered job does nothing, and the same input is never sent twice. Only the analysis id is queued (no PHI in the payload).
 */
class RunAiAnalysisJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, TenantAware;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly string $analysisId) {}

    public function handle(AiAnalysisRunner $runner): void
    {
        $claimed = AiAnalysis::query()->whereKey($this->analysisId)->where('status', 'queued')->update(['status' => 'running', 'started_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        $runner->execute(AiAnalysis::query()->findOrFail($this->analysisId));
    }

    public function failed(Throwable $e): void
    {
        app(CurrentTenant::class)->runAs((string) $this->tenantCompanyId, $this->tenantBranchId, function () use ($e): void {
            $a = AiAnalysis::query()->find($this->analysisId);

            if ($a !== null && in_array($a->status, ['queued', 'running'], true)) {
                $a->forceFill(['status' => 'failed', 'finished_at' => now(), 'error' => 'The analysis stopped unexpectedly ('.class_basename($e).').'])->save();
            }
        });
    }
}
