<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The processing branch of a sample referral must see the transferred tubes, their order and the lines on its bench (samples, worklist,
 * result sheet, narrative reports). Everywhere else (order list, billing, patients ...) an order stays visible to its own branch only.
 * Listing the paths here, in one place, keeps the exception auditable; a path not listed fails closed (404).
 */
class AllowTransferredWork
{
    public const PATHS = ['samples', 'samples/*', 'results', 'worklist', 'approvals/queue', 'lab/samples', 'lab/samples/*', 'lab/results', 'lab/results/*', 'lab/orders/*/results', 'lab/orders/*/results/*', 'lab/narrative/*', 'lab/transfers', 'lab/transfers/*'];

    public function __construct(private CurrentTenant $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->tenant->allowTransferred($request->is(self::PATHS));

        return $next($request);
    }
}
