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
        // a user tied to some branches sees the ratings of those branches only (the list, the filter and the totals)
        $allowed = $tenant->accessibleBranchIds($request->user());
        $branches = DB::table('branches')->where('company_id', $cid)->whereIn('id', $allowed)->orderBy('name')->get(['id', 'name'])->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->all();
        $branchId = is_string($branch) && collect($branches)->contains('id', $branch) ? $branch : null;
        $scope = $branchId !== null ? [$branchId] : ($request->user()->can('branches.view_all') ? null : $allowed);

        $props = ['enabled' => $svc->enabled($cid), 'summary' => $svc->summary($cid, $scope, $days), 'branches' => $branches, 'filters' => ['days' => $days, 'branch' => $branchId]];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Feedback/Index', $props);
    }

    public function link(string $order, FeedbackService $svc, Request $request, LabAudit $audit): JsonResponse
    {
        // looked up here, not by route binding: binding runs before the working branch is resolved, so it would not be branch-scoped
        $order = Order::query()->findOrFail($order);

        $link = $svc->linkFor($order, 'link', null, (string) $request->user()->getKey());

        if ($link === null) {
            return response()->json(['message' => 'Patient feedback is switched off for this laboratory.'], 409);
        }

        $audit->custom((string) $order->company_id, (string) $order->branch_id, 'feedback_link_shown', 'order', (string) $order->getKey());

        return response()->json(['data' => $link]);
    }
}
