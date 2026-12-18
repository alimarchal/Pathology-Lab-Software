<?php

namespace App\Http\Controllers\Appointments;

use App\Exceptions\LabRuleViolation;
use App\Http\Controllers\Lab\LabController;
use App\Http\Requests\Appointments\CancelAppointmentRequest;
use App\Http\Requests\Appointments\ConvertAppointmentRequest;
use App\Http\Requests\Appointments\RescheduleAppointmentRequest;
use App\Http\Requests\Appointments\StoreAppointmentRequest;
use App\Http\Requests\Appointments\UpdateAppointmentRequest;
use App\Http\Requests\Lab\ReasonRequest;
use App\Jobs\SendAppointmentMessage;
use App\Models\Appointment\Appointment;
use App\Models\Appointment\AppointmentResource;
use App\Services\Appointments\AppointmentAdvanceService;
use App\Services\Appointments\AppointmentConversion;
use App\Services\Appointments\AppointmentNotifier;
use App\Services\Appointments\AppointmentPrep;
use App\Services\Appointments\AppointmentService;
use App\Services\Appointments\SlotService;
use App\Services\Lab\LabAudit;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

/** Thin: validates, authorises (AppointmentPolicy), delegates to the services. Pages answer Inertia for browsers and JSON otherwise. */
class AppointmentController extends LabController
{
    public function __construct(
        private AppointmentService $service, private AppointmentConversion $conversion, private AppointmentNotifier $notifier, private SlotService $slots,
        private AppointmentPrep $prep, private LabAudit $audit, private CurrentTenant $tenant, private AppointmentAdvanceService $advances,
    ) {}

    public function index(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', Appointment::class);
        $tz = $this->slots->timezone();
        $today = fn () => Carbon::now($tz)->toDateString();

        $list = QueryBuilder::for(Appointment::query()
            ->join('patients', 'patients.id', '=', 'appointments.patient_id')->leftJoin('appointment_resources as r', 'r.id', '=', 'appointments.resource_id')
            ->select(['appointments.id', 'appointments.appointment_no', 'appointments.branch_id', 'appointments.patient_id', 'appointments.type', 'appointments.source', 'appointments.status', 'appointments.appointment_date',
                'appointments.slot_start', 'appointments.slot_end', 'appointments.resource_id', 'appointments.collection_centre_id', 'appointments.city', 'appointments.zone', 'appointments.order_id', 'appointments.estimated_total',
                'appointments.advance_amount', 'appointments.reschedule_count', 'appointments.created_at', 'patients.name as patient_name', 'patients.mrn as patient_mrn', 'r.name as resource_name'])
            ->selectRaw('(select count(*) from appointment_items ai where ai.appointment_id = appointments.id) as item_count'))
            ->allowedFilters(
                AllowedFilter::exact('status', 'appointments.status'), AllowedFilter::exact('type', 'appointments.type'), AllowedFilter::exact('source', 'appointments.source'),
                AllowedFilter::exact('patient_id', 'appointments.patient_id'), AllowedFilter::exact('resource_id', 'appointments.resource_id'), AllowedFilter::exact('collection_centre_id', 'appointments.collection_centre_id'),
                AllowedFilter::exact('referrer_id', 'appointments.referrer_id'), AllowedFilter::exact('corporate_client_id', 'appointments.corporate_client_id'), AllowedFilter::exact('branch_id', 'appointments.branch_id'),
                AllowedFilter::exact('created_by', 'appointments.created_by'),
                AllowedFilter::partial('appointment_no', 'appointments.appointment_no'), AllowedFilter::partial('patient_name', 'patients.name'), AllowedFilter::partial('mrn', 'patients.mrn'), AllowedFilter::partial('city', 'appointments.city'),
                AllowedFilter::callback('from', fn ($q, $v) => $q->where('appointments.appointment_date', '>=', Carbon::parse($v)->toDateString())),
                AllowedFilter::callback('to', fn ($q, $v) => $q->where('appointments.appointment_date', '<=', Carbon::parse($v)->toDateString())),
                AllowedFilter::callback('today', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('appointments.appointment_date', $today()) : $q),
                AllowedFilter::callback('open', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereIn('appointments.status', Appointment::OPEN) : $q),
                AllowedFilter::callback('has_order', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereNotNull('appointments.order_id') : $q->whereNull('appointments.order_id')),
                AllowedFilter::callback('has_advance', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->where('appointments.advance_amount', '>', 0) : $q),
                AllowedFilter::callback('test_id', fn ($q, $v) => $q->whereExists(fn ($e) => $e->select(DB::raw(1))->from('appointment_items as ai')->whereColumn('ai.appointment_id', 'appointments.id')->where('ai.test_id', $v))),
                AllowedFilter::callback('min_total', fn ($q, $v) => $q->where('appointments.estimated_total', '>=', (float) $v)),
                AllowedFilter::callback('max_total', fn ($q, $v) => $q->where('appointments.estimated_total', '<=', (float) $v)),
            )
            ->allowedSorts(AllowedSort::field('appointment_date', 'appointments.appointment_date'), AllowedSort::field('slot_start', 'appointments.slot_start'), AllowedSort::field('appointment_no', 'appointments.appointment_no'),
                AllowedSort::field('status', 'appointments.status'), AllowedSort::field('type', 'appointments.type'), AllowedSort::field('patient_name', 'patients.name'), AllowedSort::field('created_at', 'appointments.created_at'),
                AllowedSort::field('estimated_total', 'appointments.estimated_total'))
            ->allowedIncludes('items', 'resource')
            ->defaultSort('appointments.appointment_date', 'appointments.slot_start')
            ->paginate($this->perPage($request))->withQueryString();

        return $this->page($request, 'Appointments/Index', ['appointments' => $list, 'filters' => $request->query('filter', []), 'resources' => $this->resourceOptions()]);
    }

    /** Day calendar data: one column per resource (or the branch), each with its slots and that day's bookings. */
    public function calendar(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', Appointment::class);
        $d = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'channel' => ['nullable', 'in:lab,home,imaging'], 'collection_centre_id' => ['nullable', 'uuid']]);
        $branchId = $this->tenant->branchId();
        $date = $d['date'] ?? Carbon::now($this->slots->timezone())->toDateString();
        $channel = $d['channel'] ?? 'lab';

        if (! $request->expectsJson()) {
            return $this->page($request, 'Appointments/Calendar', ['date' => $date, 'channel' => $channel, 'resources' => $this->resourceOptions()]);
        }
        if ($branchId === null) {
            throw new LabRuleViolation('Pick one branch to see its calendar.', 'branch_required', 409);
        }

        $type = ['lab' => 'lab_visit', 'home' => 'home_collection', 'imaging' => 'imaging'][$channel];
        $centre = $d['collection_centre_id'] ?? null;
        $cols = $channel === 'lab' ? [null] : AppointmentResource::query()->where('is_active', true)->whereIn('kind', $channel === 'home' ? ['route'] : ['modality', 'room'])->orderBy('sort_order')->orderBy('name')->get()->all();
        if ($channel === 'home') {
            $cols[] = null;
        }

        $bookings = Appointment::query()->join('patients', 'patients.id', '=', 'appointments.patient_id')
            ->where('appointments.appointment_date', $date)->whereIn('appointments.type', SlotService::typesOf($channel))->whereIn('appointments.status', [...Appointment::LIVE, 'no_show'])
            ->orderBy('appointments.slot_start')->get(['appointments.id', 'appointments.appointment_no', 'appointments.status', 'appointments.type', 'appointments.slot_start', 'appointments.slot_end', 'appointments.resource_id', 'appointments.collection_centre_id', 'appointments.order_id', 'patients.name as patient_name', 'patients.mrn as patient_mrn']);

        $columns = [];
        foreach ($cols as $res) {
            $s = $this->slots->slots($branchId, $type, $date, $res?->id, $centre);
            $mine = $bookings->filter(fn ($b) => ($b->resource_id === $res?->id) && ($res !== null || $centre === null || $b->collection_centre_id === $centre))->values();
            $columns[] = ['resource' => $res === null ? null : $res->only(['id', 'name', 'kind', 'modality', 'capacity_per_slot', 'daily_capacity', 'zone_charge']), 'closed' => $s['closed'], 'daily' => $s['daily'],
                'slots' => $s['slots'], 'appointments' => $mine->map(fn ($b) => ['id' => $b->id, 'appointment_no' => $b->appointment_no, 'status' => $b->status, 'type' => $b->type, 'start' => substr((string) $b->slot_start, 0, 5), 'end' => substr((string) $b->slot_end, 0, 5), 'patient_name' => $b->patient_name, 'patient_mrn' => $b->patient_mrn, 'order_id' => $b->order_id])->all()];
        }

        return response()->json(['date' => $date, 'channel' => $channel, 'timezone' => $this->slots->timezone(), 'columns' => $columns]);
    }

    /** Bookable resources of the current branch (rooms, scanners, routes) for the booking drawer. */
    public function resources(): JsonResponse
    {
        $this->allow('viewAny', Appointment::class);

        return response()->json(['data' => $this->resourceOptions()]);
    }

    /** Free slots for the booking drawer. */
    public function availability(Request $request): JsonResponse
    {
        $this->allow('viewAny', Appointment::class);
        $d = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'type' => ['required', 'in:'.implode(',', Appointment::TYPES)], 'resource_id' => ['nullable', 'uuid'], 'collection_centre_id' => ['nullable', 'uuid'], 'ignore' => ['nullable', 'uuid']]);
        $branchId = $this->tenant->branchId() ?? throw new LabRuleViolation('Pick one branch to see free slots.', 'branch_required', 409);

        return response()->json(['data' => $this->slots->slots($branchId, $d['type'], $d['date'], $d['resource_id'] ?? null, $d['collection_centre_id'] ?? null)]);
    }

    /** Next dates with a free slot (the drawer's "first available" chips). */
    public function nextFree(Request $request): JsonResponse
    {
        $this->allow('viewAny', Appointment::class);
        $d = $request->validate(['type' => ['required', 'in:'.implode(',', Appointment::TYPES)], 'resource_id' => ['nullable', 'uuid'], 'collection_centre_id' => ['nullable', 'uuid'], 'from' => ['nullable', 'date_format:Y-m-d']]);
        $branchId = $this->tenant->branchId() ?? throw new LabRuleViolation('Pick one branch to see free slots.', 'branch_required', 409);
        $day = Carbon::parse($d['from'] ?? Carbon::now($this->slots->timezone())->toDateString());
        $found = [];

        for ($i = 0; $i < 14 && count($found) < 3; $i++, $day = $day->copy()->addDay()) {
            $s = $this->slots->slots($branchId, $d['type'], $day->toDateString(), $d['resource_id'] ?? null, $d['collection_centre_id'] ?? null);
            $free = collect($s['slots'])->first(fn ($x) => $x['open'] > 0 && ! $x['past']);
            if ($free !== null) {
                $found[] = ['date' => $day->toDateString(), 'start' => $free['start'], 'open' => $free['open']];
            }
        }

        return response()->json(['data' => $found]);
    }

    public function store(StoreAppointmentRequest $request): JsonResponse|RedirectResponse
    {
        $this->allow('create', Appointment::class);
        $user = $request->user();
        $a = $this->service->book($request->validated(), $user, Gate::forUser($user)->allows('override', Appointment::class));
        SendAppointmentMessage::dispatch($a->company_id, $a->branch_id, $a->id, 'confirmation');

        return $this->done($request, 'Appointment booked.', $this->summaryRow($a), 201);
    }

    public function show(Request $request, string $appointment): Response|JsonResponse
    {
        $a = Appointment::query()->with(['patient:id,mrn,name,sex,dob,phone,email', 'resource:id,name,kind,modality,user_id'])->findOrFail($appointment);
        $this->allow('view', $a);
        $this->audit->viewed($a);

        return $this->page($request, 'Appointments/Show', ['appointment' => $this->detail($a, $request)]);
    }

    public function update(UpdateAppointmentRequest $request, string $appointment): JsonResponse|RedirectResponse
    {
        $a = Appointment::query()->findOrFail($appointment);
        $this->allow('update', $a);

        return $this->done($request, 'Appointment updated.', $this->summaryRow($this->service->update($a, $request->validated(), $request->user())));
    }

    public function reschedule(RescheduleAppointmentRequest $request, string $appointment): JsonResponse|RedirectResponse
    {
        $a = Appointment::query()->findOrFail($appointment);
        $this->allow('update', $a);
        $user = $request->user();
        $a = $this->service->reschedule($a, $request->validated(), $user, Gate::forUser($user)->allows('override', Appointment::class));
        SendAppointmentMessage::dispatch($a->company_id, $a->branch_id, $a->id, 'rescheduled');

        return $this->done($request, 'Appointment moved.', $this->summaryRow($a));
    }

    public function cancel(CancelAppointmentRequest $request, string $appointment): JsonResponse|RedirectResponse
    {
        $a = Appointment::query()->findOrFail($appointment);
        $this->allow('update', $a);
        $user = $request->user();
        $refund = $request->boolean('refund_advance');
        if ($refund && ! $user->can('payments.create')) {
            throw new LabRuleViolation('You are not allowed to ask for a refund.', 'forbidden', 403);
        }
        $a = $this->service->cancel($a, $request->validated('reason'), $user, 'staff', $refund);
        SendAppointmentMessage::dispatch($a->company_id, $a->branch_id, $a->id, 'cancelled');

        return $this->done($request, 'Appointment cancelled.', $this->summaryRow($a) + ['advance' => $this->advances->state($a)]);
    }

    /** Ask for the unused advance to be paid back (maker-checker: a second user with payments.refund approves it from the approvals queue). */
    public function refundAdvance(ReasonRequest $request, string $appointment): JsonResponse|RedirectResponse
    {
        $a = Appointment::query()->findOrFail($appointment);
        $this->allow('update', $a);
        $approval = $this->advances->requestRefund($a, $request->validated('reason'), $request->user());

        return $this->done($request, 'Refund sent for approval.', ['approval_request_id' => $approval->id, 'advance' => $this->advances->state($a)]);
    }

    /** confirm | arrive | dispatch | collect | complete | no-show */
    public function progress(Request $request, string $appointment, string $action): JsonResponse|RedirectResponse
    {
        $a = Appointment::query()->findOrFail($appointment);
        $to = ['confirm' => 'confirmed', 'arrive' => 'arrived', 'dispatch' => 'dispatched', 'collect' => 'collected', 'complete' => 'completed', 'no-show' => 'no_show'][$action] ?? abort(404);
        // front desk (appointments.create) drives everything; a phlebotomist may dispatch / collect their own visits
        $field = $request->user()->can('home_collections.complete') && in_array($to, ['dispatched', 'collected'], true) ? 'view' : 'progress';
        $this->allow($field, $a);
        // ... and only on THEIR OWN home-collection visit, never on someone else's booking or a lab visit
        abort_if($field === 'view' && ! $request->user()->can('appointments.create') && ! $this->isOwnHomeVisit($a, (string) $request->user()->getKey()), 403);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:255']])['reason'] ?? null;
        $a = $this->service->transition($a, $to, $request->user(), $reason);
        if ($to === 'confirmed') {
            SendAppointmentMessage::dispatch($a->company_id, $a->branch_id, $a->id, 'confirmation');
        }

        return $this->done($request, 'Appointment '.str_replace('_', ' ', $to).'.', $this->summaryRow($a));
    }

    /** A home-collection booking whose visit (or route) is assigned to this user. */
    private function isOwnHomeVisit(Appointment $a, string $userId): bool
    {
        if ($a->type !== 'home_collection') {
            return false;
        }
        if ($a->resource_id !== null && DB::table('appointment_resources')->where('id', $a->resource_id)->where('company_id', $a->company_id)->where('user_id', $userId)->exists()) {
            return true;
        }

        return $a->order_id !== null && DB::table('home_collection_visits')->where('company_id', $a->company_id)->where('order_id', $a->order_id)->where('phlebotomist_id', $userId)->exists();
    }

    /** One click: the booking becomes a real order (OrderService), idempotent. */
    public function convert(ConvertAppointmentRequest $request, string $appointment): JsonResponse|RedirectResponse
    {
        $a = Appointment::query()->with('resource')->findOrFail($appointment);
        $this->allow('update', $a);
        abort_unless($request->user()->can('orders.create'), 403);
        $r = $this->conversion->convert($a, $request->user(), $request->validated());

        return $this->done($request, $r['created'] ? 'Order created from the appointment.' : 'This appointment already has an order.', [
            'appointment_id' => $a->id, 'created' => $r['created'], 'order' => ['id' => $r['order']->id, 'order_no' => $r['order']->order_no, 'status' => $r['order']->status],
            'invoice' => $r['result'] === null ? null : ['id' => $r['result']['invoice']->id, 'invoice_no' => $r['result']['invoice']->invoice_no, 'total' => $r['result']['invoice']->total, 'balance' => $r['result']['invoice']->balance],
        ], $r['created'] ? 201 : 200);
    }

    /** Message text and wa.me click-to-send URL for this booking. */
    public function message(Request $request, string $appointment): JsonResponse
    {
        $a = Appointment::query()->with('patient:id,name,phone,email')->findOrFail($appointment);
        $this->allow('view', $a);

        return response()->json(['data' => $this->notifier->preview($a, $request->query('kind') === 'reminder' ? 'reminder_2h' : 'confirmation')]);
    }

    /** Send the confirmation again right now on the branch's channels. */
    public function remind(Request $request, string $appointment): JsonResponse|RedirectResponse
    {
        $a = Appointment::query()->with('patient')->findOrFail($appointment);
        $this->allow('update', $a);
        if (! $a->isLive()) {
            throw new LabRuleViolation('This booking is closed.', 'not_editable', 409);
        }
        $sent = $this->notifier->send($a, 'manual', $request->user()->getKey());
        $this->service->history($a, 'reminder_sent', null, null, null, $request->user(), ['channels' => $sent]);

        return $this->done($request, 'Reminder sent.', ['channels' => $sent]);
    }

    /** Today's numbers for the dashboard / page header. */
    public function summary(Request $request): JsonResponse
    {
        $this->allow('viewAny', Appointment::class);
        $today = Carbon::now($this->slots->timezone())->toDateString();
        $r = Appointment::query()->where('appointment_date', $today)->selectRaw("
            count(*) filter (where status not in ('cancelled')) as today,
            count(*) filter (where status in ('requested','confirmed','reminded','rescheduled')) as upcoming,
            count(*) filter (where status in ('arrived','dispatched','collected','completed')) as attended,
            count(*) filter (where status = 'no_show') as no_shows,
            count(*) filter (where type = 'home_collection' and status in ('requested','confirmed','reminded','rescheduled','dispatched')) as home_pending,
            count(*) filter (where status = 'cancelled') as cancelled")->first();

        return response()->json(['data' => collect($r->getAttributes())->map(fn ($n) => (int) $n)->all() + ['date' => $today]]);
    }

    /** Phlebotomist route sheet: the day's home visits of one route (or all), in visiting order. */
    public function routeSheet(Request $request): Response|JsonResponse
    {
        $this->allow('viewAny', Appointment::class);
        $d = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'resource_id' => ['nullable', 'uuid'], 'mine' => ['nullable', 'boolean']]);
        $date = $d['date'] ?? Carbon::now($this->slots->timezone())->toDateString();

        $rows = Appointment::query()->join('patients', 'patients.id', '=', 'appointments.patient_id')->leftJoin('appointment_resources as r', 'r.id', '=', 'appointments.resource_id')
            ->where('appointments.appointment_date', $date)->where('appointments.type', 'home_collection')->whereIn('appointments.status', [...Appointment::LIVE])
            ->when($d['resource_id'] ?? null, fn ($q, $v) => $q->where('appointments.resource_id', $v))
            ->when($request->boolean('mine'), fn ($q) => $q->where('r.user_id', $request->user()->getKey()))
            ->orderBy('r.sort_order')->orderBy('r.name')->orderBy('appointments.slot_start')->orderBy('appointments.created_at')
            ->get(['appointments.id', 'appointments.appointment_no', 'appointments.status', 'appointments.slot_start', 'appointments.slot_end', 'appointments.address', 'appointments.city', 'appointments.zone', 'appointments.contact_phone', 'appointments.notes',
                'appointments.latitude', 'appointments.longitude', 'appointments.visit_charge', 'appointments.estimated_total', 'appointments.advance_amount', 'appointments.order_id', 'appointments.patient_id', 'appointments.resource_id',
                'patients.name as patient_name', 'patients.mrn as patient_mrn', 'patients.sex as patient_sex', 'patients.dob as patient_dob', 'patients.phone as patient_phone', 'r.name as route_name']);

        $ids = $rows->pluck('id')->all();
        $tests = $ids === [] ? collect() : DB::table('appointment_items as ai')->leftJoin('tests as t', 't.id', '=', 'ai.test_id')->leftJoin('packages as p', 'p.id', '=', 'ai.package_id')
            ->where('ai.company_id', $this->tenant->companyId())->whereIn('ai.appointment_id', $ids)->orderBy('ai.created_at')->get(['ai.appointment_id', DB::raw('COALESCE(t.name, p.name) as name'), 't.fasting_required'])->groupBy('appointment_id');

        $data = $rows->values()->map(fn ($r, $i) => [
            'seq' => $i + 1, 'id' => $r->id, 'appointment_no' => $r->appointment_no, 'status' => $r->status, 'start' => substr((string) $r->slot_start, 0, 5), 'end' => substr((string) $r->slot_end, 0, 5),
            'route' => $r->route_name, 'patient_name' => $r->patient_name, 'patient_mrn' => $r->patient_mrn, 'sex' => $r->patient_sex, 'age' => $r->patient_dob ? Carbon::parse($r->patient_dob)->age : null,
            'phone' => $r->contact_phone ?: $r->patient_phone, 'address' => $r->address, 'city' => $r->city, 'zone' => $r->zone, 'notes' => $r->notes,
            'maps_url' => $r->latitude !== null ? 'https://www.google.com/maps/search/?api=1&query='.$r->latitude.','.$r->longitude : ($r->address ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode(trim($r->address.' '.$r->city)) : null),
            'tests' => ($tests[$r->id] ?? collect())->pluck('name')->values()->all(), 'fasting' => ($tests[$r->id] ?? collect())->contains(fn ($t) => (bool) $t->fasting_required),
            'to_collect' => Money::fmt(max(0, Money::cents($r->estimated_total) - Money::cents($r->advance_amount))), 'has_order' => $r->order_id !== null,
        ])->all();

        $this->audit->custom((string) $this->tenant->companyId(), $this->tenant->branchId(), 'appointment_route_sheet_viewed', 'route_sheet', (string) ($this->tenant->branchId() ?? $this->tenant->companyId()), null, ['date' => $date, 'count' => count($data)]);
        $payload = ['date' => $date, 'rows' => $data, 'resources' => $this->resourceOptions(), 'resource_id' => $d['resource_id'] ?? null];

        return $this->page($request, 'Appointments/RouteSheet', $payload);
    }

    // ----------------------------------------------------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    private function resourceOptions(): array
    {
        return AppointmentResource::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'kind', 'modality', 'capacity_per_slot', 'daily_capacity', 'zone_charge', 'user_id'])->map->toArray()->all();
    }

    /** @return array<string, mixed> */
    private function summaryRow(Appointment $a): array
    {
        return ['id' => $a->id, 'appointment_no' => $a->appointment_no, 'status' => $a->status, 'type' => $a->type, 'patient_id' => $a->patient_id, 'date' => $a->appointment_date->toDateString(),
            'slot_start' => substr((string) $a->slot_start, 0, 5), 'slot_end' => substr((string) $a->slot_end, 0, 5), 'resource_id' => $a->resource_id, 'order_id' => $a->order_id, 'reschedule_count' => (int) $a->reschedule_count];
    }

    /** @return array<string, mixed> */
    private function detail(Appointment $a, Request $request): array
    {
        $user = $request->user();
        $locale = 'en';
        $items = DB::table('appointment_items as ai')->leftJoin('tests as t', 't.id', '=', 'ai.test_id')->leftJoin('packages as p', 'p.id', '=', 'ai.package_id')->where('ai.appointment_id', $a->id)
            ->orderBy('ai.created_at')->get(['ai.id', 'ai.item_type', 'ai.test_id', 'ai.package_id', 'ai.est_price', DB::raw('COALESCE(t.name, p.name) as name'), DB::raw('COALESCE(t.code, p.code) as code')]);
        $history = DB::table('appointment_status_history as h')->leftJoin('users as u', 'u.id', '=', 'h.actor_id')->where('h.appointment_id', $a->id)->where('h.company_id', $a->company_id)->orderBy('h.created_at')
            ->get(['h.id', 'h.event', 'h.from_status', 'h.to_status', 'h.reason', 'h.meta', 'h.created_at', 'u.name as actor']);
        $order = $a->order_id === null ? null : DB::table('orders')->forCompany()->where('id', $a->order_id)->first(['id', 'order_no', 'status']);
        $visit = $a->order_id === null || $a->type !== 'home_collection' ? null : DB::table('home_collection_visits')->forCompany()->where('order_id', $a->order_id)->first(['id', 'status', 'phlebotomist_id']);

        $actions = [];
        if ($user->can('appointments.create')) {
            $actions = collect(AppointmentService::FLOW[$a->status] ?? [])->reject(fn ($to) => ($to === 'dispatched' && $a->type !== 'home_collection') || ($to === 'arrived' && $a->type === 'home_collection') || $to === 'reminded')->values()->all();
        } elseif ($user->can('home_collections.complete')) {
            $actions = collect(AppointmentService::FLOW[$a->status] ?? [])->intersect(['dispatched', 'collected'])->values()->all();
        }
        $open = in_array($a->status, Appointment::OPEN, true);
        $createOk = $user->can('appointments.create');

        return [
            'id' => $a->id, 'appointment_no' => $a->appointment_no, 'status' => $a->status, 'type' => $a->type, 'source' => $a->source, 'branch_id' => $a->branch_id,
            'date' => $a->appointment_date->toDateString(), 'slot_start' => substr((string) $a->slot_start, 0, 5), 'slot_end' => substr((string) $a->slot_end, 0, 5), 'starts_at' => $a->starts_at->toIso8601String(),
            'patient' => ['id' => $a->patient->id, 'mrn' => $a->patient->mrn, 'name' => $a->patient->name, 'sex' => $a->patient->sex, 'dob' => $a->patient->dob?->toDateString(), 'phone' => $a->contact_phone ?: $a->patient->phone],
            'resource' => $a->resource?->only(['id', 'name', 'kind', 'modality']), 'collection_centre_id' => $a->collection_centre_id, 'corporate_client_id' => $a->corporate_client_id, 'referrer_id' => $a->referrer_id,
            'address' => $a->address, 'city' => $a->city, 'zone' => $a->zone, 'latitude' => $a->latitude, 'longitude' => $a->longitude, 'notes' => $a->notes,
            'visit_charge' => $a->visit_charge, 'estimated_total' => $a->estimated_total, 'advance' => ['amount' => $a->advance_amount, 'method' => $a->advance_method, 'reference' => $a->advance_reference, 'received_at' => $a->advance_received_at?->toIso8601String()] + $this->advances->state($a),
            'items' => $items, 'prep' => $this->prep->lines($a->id, $a->type, $locale), 'capacity_override_reason' => $a->capacity_override_reason, 'reschedule_count' => (int) $a->reschedule_count,
            'order' => $order, 'home_visit' => $visit,
            'history' => $history->map(fn ($h) => ['id' => $h->id, 'event' => $h->event, 'from' => $h->from_status, 'to' => $h->to_status, 'reason' => $h->reason, 'meta' => $h->meta === null ? null : json_decode($h->meta, true), 'at' => Carbon::parse($h->created_at)->toIso8601String(), 'actor' => $h->actor])->all(),
            'messages' => $a->messages()->get(['id', 'kind', 'channel', 'status', 'error', 'sent_at', 'created_at'])->map->toArray()->all(),
            'actions' => $actions,
            'can' => ['edit' => $createOk && $open, 'reschedule' => $createOk && $open, 'cancel' => $createOk && $open, 'convert' => $createOk && $user->can('orders.create') && $a->order_id === null && ! in_array($a->status, ['cancelled', 'no_show', 'completed'], true), 'remind' => $createOk && $a->isLive(), 'override' => $user->can('appointments.override'), 'refund_advance' => $createOk && $user->can('payments.create')],
        ];
    }
}
