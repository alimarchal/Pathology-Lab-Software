<?php

namespace App\Http\Controllers\Feedback;

use App\Http\Controllers\Controller;
use App\Models\Order\Order;
use App\Services\Feedback\FeedbackService;
use App\Services\Lab\LabAudit;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Staff side: the feedback dashboard (feedback.view) and the per-order link (feedback.manage). Settings live on Settings > Report extras. */
class FeedbackController extends Controller
{
    public function index(Request $request, FeedbackService $svc, CurrentTenant $tenant): Response|JsonResponse
    {
        $cid = (string) $tenant->companyId();
        $days = in_array((int) $request->query('days'), [30, 90, 365], true) ? (int) $request->query('days') : 90;
        $branch = $request->query('branch');
        $branches = DB::table('branches')->where('company_id', $cid)->orderBy('name')->get(['id', 'name'])->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->all();
        $branchId = is_string($branch) && collect($branches)->contains('id', $branch) ? $branch : null;

        $props = ['enabled' => $svc->enabled($cid), 'summary' => $svc->summary($cid, $branchId, $days), 'branches' => $branches, 'filters' => ['days' => $days, 'branch' => $branchId]];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Feedback/Index', $props);
    }

    public function link(Order $order, FeedbackService $svc, Request $request, LabAudit $audit): JsonResponse
    {
        $link = $svc->linkFor($order, 'link', null, (string) $request->user()->getKey());

        if ($link === null) {
            return response()->json(['message' => 'Patient feedback is switched off for this laboratory.'], 409);
        }

        $audit->custom((string) $order->company_id, (string) $order->branch_id, 'feedback_link_shown', 'order', (string) $order->getKey());

        return response()->json(['data' => $link]);
    }
}
