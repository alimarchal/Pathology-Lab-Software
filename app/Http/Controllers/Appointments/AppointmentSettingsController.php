<?php

namespace App\Http\Controllers\Appointments;

use App\Exceptions\LabRuleViolation;
use App\Http\Controllers\Lab\LabController;
use App\Http\Requests\Appointments\BlackoutRequest;
use App\Http\Requests\Appointments\ResourceRequest;
use App\Http\Requests\Appointments\ScheduleRequest;
use App\Http\Requests\Appointments\SettingsRequest;
use App\Models\Appointment\Appointment;
use App\Models\Appointment\AppointmentBlackout;
use App\Models\Appointment\AppointmentResource;
use App\Models\Appointment\AppointmentSchedule;
use App\Models\User;
use App\Services\Appointments\AppointmentLinks;
use App\Services\Appointments\SlotService;
use App\Services\Lab\LabAudit;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Response;

/** Schedules, resources, blackout days, public booking switch (Settings > Appointments). Everything here needs appointments.manage. */
class AppointmentSettingsController extends LabController
{
    public function __construct(private SlotService $slots, private AppointmentLinks $links, private LabAudit $audit, private CurrentTenant $tenant) {}

    private function branch(): string
    {
        return $this->tenant->branchId() ?? throw new LabRuleViolation('Pick one branch to change its appointment settings.', 'branch_required', 409);
    }

    public function index(Request $request): Response|JsonResponse
    {
        $this->allow('manage', Appointment::class);
        $branch = $this->branch();
        $this->slots->ensureDefaults($branch);
        $settings = $this->slots->settings($branch);

        return $this->page($request, 'Appointments/Settings', [
            'settings' => $settings->only(['public_booking_enabled', 'public_link_version', 'public_types', 'min_notice_minutes', 'max_advance_days', 'public_cancel_cutoff_minutes', 'send_confirmation', 'send_reminders', 'channels'])
                + ['public_url' => $settings->public_booking_enabled ? $this->links->booking($branch, (int) $settings->public_link_version) : null],
            'resources' => AppointmentResource::query()->orderBy('sort_order')->orderBy('name')->get(),
            'schedules' => AppointmentSchedule::query()->orderBy('channel')->orderBy('weekday')->orderBy('opens_at')->get(['id', 'channel', 'collection_centre_id', 'resource_id', 'weekday', 'opens_at', 'closes_at', 'slot_minutes', 'capacity', 'is_active'])
                ->map(fn ($s) => ['id' => $s->id, 'channel' => $s->channel, 'collection_centre_id' => $s->collection_centre_id, 'resource_id' => $s->resource_id, 'weekday' => $s->weekday, 'opens_at' => substr((string) $s->opens_at, 0, 5), 'closes_at' => substr((string) $s->closes_at, 0, 5), 'slot_minutes' => $s->slot_minutes, 'capacity' => $s->capacity, 'is_active' => $s->is_active])->all(),
            'blackouts' => AppointmentBlackout::query()->orderBy('date_from')->get(['id', 'date_from', 'date_to', 'reason', 'resource_id', 'collection_centre_id'])->map(fn ($b) => ['id' => $b->id, 'date_from' => $b->date_from->toDateString(), 'date_to' => $b->date_to->toDateString(), 'reason' => $b->reason, 'resource_id' => $b->resource_id, 'collection_centre_id' => $b->collection_centre_id])->all(),
            'phlebotomists' => $this->phlebotomists(),
        ]);
    }

    public function updateSettings(SettingsRequest $request): JsonResponse|RedirectResponse
    {
        $this->allow('manage', Appointment::class);
        $s = $this->slots->settings($this->branch());
        $d = $request->validated();
        if (! empty($d['rotate_link'])) {
            $d['public_link_version'] = $s->public_link_version + 1;
        }
        unset($d['rotate_link']);
        $s->update($d);
        $this->audit->custom((string) $s->company_id, $s->branch_id, 'appointment_settings_changed', $s->getMorphClass(), $s->id, null, ['keys' => array_keys($d)]);

        return $this->done($request, 'Appointment settings saved.', $s->refresh()->only(['public_booking_enabled', 'public_link_version', 'public_types', 'min_notice_minutes', 'max_advance_days', 'public_cancel_cutoff_minutes', 'send_confirmation', 'send_reminders', 'channels'])
            + ['public_url' => $s->public_booking_enabled ? $this->links->booking($s->branch_id, (int) $s->public_link_version) : null]);
    }

    public function storeResource(ResourceRequest $request): JsonResponse|RedirectResponse
    {
        $this->allow('manage', Appointment::class);
        $this->branch();
        $d = $this->resourceData($request->validated());
        try {
            $r = AppointmentResource::query()->create($d);
        } catch (UniqueConstraintViolationException) {
            throw new LabRuleViolation('That code is already used by another resource of this branch.', 'duplicate_code', 422);
        }

        return $this->done($request, 'Resource added.', $r->refresh()->toArray(), 201);
    }

    public function updateResource(ResourceRequest $request, string $resource): JsonResponse|RedirectResponse
    {
        $this->allow('manage', Appointment::class);
        $r = AppointmentResource::query()->findOrFail($resource);
        try {
            $r->update($this->resourceData($request->validated()));
        } catch (UniqueConstraintViolationException) {
            throw new LabRuleViolation('That code is already used by another resource of this branch.', 'duplicate_code', 422);
        }

        return $this->done($request, 'Resource saved.', $r->refresh()->toArray());
    }

    public function destroyResource(Request $request, string $resource): JsonResponse|RedirectResponse
    {
        $this->allow('manage', Appointment::class);
        $r = AppointmentResource::query()->findOrFail($resource);
        if (DB::table('appointments')->forCompany()->where('resource_id', $r->id)->whereIn('status', Appointment::LIVE)->where('appointment_date', '>=', now()->toDateString())->exists()) {
            throw new LabRuleViolation('This resource still has upcoming bookings. Move or cancel them first.', 'resource_in_use', 409);
        }
        $r->delete();

        return $this->done($request, 'Resource removed.', ['id' => $r->id]);
    }

    /** Replace the working-hours windows of one scope + channel. Overlapping windows of one weekday are refused. */
    public function saveSchedule(ScheduleRequest $request): JsonResponse|RedirectResponse
    {
        $this->allow('manage', Appointment::class);
        $branch = $this->branch();
        $d = $request->validated();
        $res = $d['resource_id'] ?? null;
        $centre = $d['collection_centre_id'] ?? null;

        foreach (collect($d['windows'])->where(fn ($w) => $w['is_active'] ?? true)->groupBy('weekday') as $day => $ws) {
            $sorted = $ws->sortBy('opens_at')->values();
            for ($i = 1; $i < $sorted->count(); $i++) {
                if ($sorted[$i]['opens_at'] < $sorted[$i - 1]['closes_at']) {
                    throw new LabRuleViolation('Two working-hour windows overlap on the same weekday.', 'schedule_overlap', 422, ['weekday' => (int) $day]);
                }
            }
        }

        DB::transaction(function () use ($d, $branch, $res, $centre) {
            if ($res !== null) {
                AppointmentResource::query()->findOrFail($res);
            }
            AppointmentSchedule::query()->where('branch_id', $branch)->where('channel', $d['channel'])
                ->when($res, fn ($q) => $q->where('resource_id', $res), fn ($q) => $q->whereNull('resource_id'))
                ->when(! $res, fn ($q) => $centre ? $q->where('collection_centre_id', $centre) : $q->whereNull('collection_centre_id'))->delete();
            foreach ($d['windows'] as $w) {
                AppointmentSchedule::query()->create(['channel' => $d['channel'], 'collection_centre_id' => $res ? null : $centre, 'resource_id' => $res, 'weekday' => $w['weekday'], 'opens_at' => $w['opens_at'], 'closes_at' => $w['closes_at'],
                    'slot_minutes' => $w['slot_minutes'], 'capacity' => $w['capacity'], 'is_active' => $w['is_active'] ?? true]);
            }
            $this->audit->custom((string) $this->tenant->companyId(), $branch, 'appointment_schedule_saved', 'appointment_schedule', $res ?? $centre ?? $branch, null, ['channel' => $d['channel'], 'windows' => count($d['windows'])]);
        });

        return $this->done($request, 'Working hours saved.', ['channel' => $d['channel'], 'windows' => count($d['windows'])]);
    }

    public function storeBlackout(BlackoutRequest $request): JsonResponse|RedirectResponse
    {
        $this->allow('manage', Appointment::class);
        $this->branch();
        $d = $request->validated();
        $b = AppointmentBlackout::query()->create($d + ['created_by' => $request->user()->getKey()]);
        $affected = Appointment::query()->whereBetween('appointment_date', [$d['date_from'], $d['date_to']])->whereIn('status', Appointment::OPEN)
            ->when($d['resource_id'] ?? null, fn ($q, $v) => $q->where('resource_id', $v))->count();

        return $this->done($request, 'Closed days saved.', ['id' => $b->id, 'affected_bookings' => $affected], 201);
    }

    public function destroyBlackout(Request $request, string $blackout): JsonResponse|RedirectResponse
    {
        $this->allow('manage', Appointment::class);
        AppointmentBlackout::query()->findOrFail($blackout)->delete();

        return $this->done($request, 'Closed days removed.', ['id' => $blackout]);
    }

    /** @param  array<string, mixed>  $d */
    private function resourceData(array $d): array
    {
        if (! empty($d['user_id'])) {
            // the phlebotomist must belong to this company (composite FK would also refuse it)
            DB::table('users')->where('company_id', $this->tenant->companyId())->where('id', $d['user_id'])->exists() || throw new LabRuleViolation('That user does not exist.', 'unknown_user', 422);
        }
        if (array_key_exists('zone_charge', $d) && $d['zone_charge'] === null) {
            $d['zone_charge'] = 0;
        }
        if (($d['kind'] ?? null) !== null && $d['kind'] !== 'route') {
            $d['zone_charge'] = 0;
            $d['zone_areas'] = null;
            $d['user_id'] = null;
        }

        return $d;
    }

    /** @return list<array{id: string, name: string}> */
    private function phlebotomists(): array
    {
        $company = (string) $this->tenant->companyId();

        return DB::table('users as u')->join('model_has_roles as mr', fn ($j) => $j->on('mr.model_id', '=', 'u.id')->where('mr.model_type', (new User)->getMorphClass()))
            ->join('roles as r', 'r.id', '=', 'mr.role_id')->where('u.company_id', $company)->where('u.is_active', true)->where('mr.company_id', $company)->whereIn('r.name', ['Phlebotomist'])
            ->orderBy('u.name')->distinct()->get(['u.id', 'u.name'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->all();
    }
}
