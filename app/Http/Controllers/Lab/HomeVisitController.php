<?php

namespace App\Http\Controllers\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\Order\HomeCollectionVisit;
use App\Models\Order\Order;
use App\Models\Order\Sample;
use App\Services\Lab\SampleService;
use App\Support\Tenancy\CurrentTenant;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * The phlebotomist's home-visit list: today's visits with the tubes to draw, and the three outcomes (on the way / collected / failed).
 * Branch access is inherited from the order (an order of another branch is a 404). Permission: samples.collect (view: samples.view).
 */
class HomeVisitController extends LabController
{
    public function __construct(private SampleService $samples, private CurrentTenant $tenant) {}

    public function index(Request $request): JsonResponse
    {
        $this->allow('viewAny', Sample::class);
        $branches = $this->tenant->branchId() !== null ? [$this->tenant->branchId()] : $this->tenant->accessibleBranchIds($request->user());

        $base = HomeCollectionVisit::query()->join('orders', 'orders.id', '=', 'home_collection_visits.order_id')->join('patients', 'patients.id', '=', 'orders.patient_id')
            ->whereIn('orders.branch_id', $branches)
            ->select(['home_collection_visits.id', 'home_collection_visits.order_id', 'home_collection_visits.phlebotomist_id', 'home_collection_visits.address', 'home_collection_visits.city', 'home_collection_visits.contact_phone',
                'home_collection_visits.scheduled_date', 'home_collection_visits.slot_start', 'home_collection_visits.slot_end', 'home_collection_visits.status', 'home_collection_visits.notes', 'home_collection_visits.failure_reason',
                'home_collection_visits.arrived_at', 'home_collection_visits.completed_at', 'orders.order_no', 'orders.priority', 'patients.name as patient_name', 'patients.mrn as patient_mrn'])
            ->selectRaw('(SELECT count(*) FROM samples s WHERE s.order_id = orders.id AND s.status = \'pending\') AS tubes_pending');

        $list = QueryBuilder::for($base)
            ->allowedFilters(
                AllowedFilter::exact('status', 'home_collection_visits.status'), AllowedFilter::exact('phlebotomist_id', 'home_collection_visits.phlebotomist_id'),
                AllowedFilter::callback('mine', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('home_collection_visits.phlebotomist_id', $request->user()->getKey()) : $q),
                AllowedFilter::callback('open', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereIn('home_collection_visits.status', ['requested', 'scheduled', 'en_route']) : $q),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('home_collection_visits.scheduled_date', '>=', $v)),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('home_collection_visits.scheduled_date', '<=', Carbon::parse($v)->toDateString())),
            )
            ->allowedSorts('scheduled_date', 'slot_start', 'status')
            ->defaultSort('home_collection_visits.scheduled_date', 'home_collection_visits.slot_start')
            ->paginate($this->perPage($request, 50))->withQueryString();

        return response()->json(['data' => $list->items(), 'meta' => ['current_page' => $list->currentPage(), 'last_page' => $list->lastPage(), 'per_page' => $list->perPage(), 'total' => $list->total()]]);
    }

    /** On the way (stamps the arrival clock for the TAT of the visit). */
    public function start(Request $request, string $visit): JsonResponse|RedirectResponse
    {
        $this->allow('collect', Sample::class);
        $v = $this->find($visit);
        $this->openOnly($v);
        $v->forceFill(['status' => 'en_route', 'phlebotomist_id' => $v->phlebotomist_id ?? $request->user()->getKey()])->save();

        return $this->done($request, 'Visit started.', $v->only(['id', 'status']));
    }

    /** Collected: marks the visit done and collects every pending tube of the order in the same transaction. */
    public function complete(Request $request, string $visit): JsonResponse|RedirectResponse
    {
        $this->allow('collect', Sample::class);
        $v = $this->find($visit);

        return DB::transaction(function () use ($request, $v) {
            $v->refresh();
            $this->openOnly($v);
            $collected = 0;

            foreach (Sample::query()->where('order_id', $v->order_id)->where('status', 'pending')->lockForUpdate()->get() as $sample) {
                $this->samples->collect($sample, $request->user());
                $collected++;
            }

            $v->forceFill(['status' => 'collected', 'arrived_at' => $v->arrived_at ?? now(), 'completed_at' => now(), 'phlebotomist_id' => $v->phlebotomist_id ?? $request->user()->getKey()])->save();

            return $this->done($request, 'Visit completed.', ['id' => $v->id, 'status' => $v->status, 'collected' => $collected]);
        });
    }

    public function fail(Request $request, string $visit): JsonResponse|RedirectResponse
    {
        $this->allow('collect', Sample::class);
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $v = $this->find($visit);
        $this->openOnly($v);
        $v->forceFill(['status' => 'failed', 'failure_reason' => $d['reason'], 'completed_at' => now()])->save();

        return $this->done($request, 'Visit marked as failed.', $v->only(['id', 'status', 'failure_reason']));
    }

    private function find(string $id): HomeCollectionVisit
    {
        $v = HomeCollectionVisit::query()->findOrFail($id);
        Order::query()->findOrFail($v->order_id); // branch scope: a visit of an order you cannot see is a 404

        return $v;
    }

    private function openOnly(HomeCollectionVisit $v): void
    {
        if (! in_array($v->status, ['requested', 'scheduled', 'en_route'], true)) {
            throw new LabRuleViolation('This visit is already closed.', 'visit_closed', 409);
        }
    }
}
