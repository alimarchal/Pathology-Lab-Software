<?php

namespace App\Services\Appointments;

use App\Exceptions\LabRuleViolation;
use App\Models\Appointment\Appointment;
use App\Models\Appointment\AppointmentResource;
use App\Models\Appointment\AppointmentSetting;
use App\Models\Branch;
use App\Services\Insurance\InsuranceSettings;
use App\Support\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * The no-login side: a patient manages one booking through its signed link, or books through the branch's public page (off by default).
 * Every method runs INSIDE CurrentTenant::runAs of the booking's company/branch (the controller resolves it from the signed id), and
 * never returns more than first name, branch, time and status.
 */
class PublicBookingService
{
    public function __construct(private AppointmentService $service, private SlotService $slots, private AppointmentLinks $links, private CurrentTenant $tenant) {}

    /** Public booking page of a branch, or null when switched off / the link was rotated. @return array{branch: Branch, settings: AppointmentSetting}|null */
    public function enabledBranch(string $branchId, int $version): ?array
    {
        return $this->tenant->withoutTenancy(function () use ($branchId, $version) {
            $branch = Branch::query()->where('is_active', true)->find($branchId);
            if ($branch === null || ! InsuranceSettings::moduleOn($branch->company_id, 'appointments')) {
                return null;   // a company without the appointments module has no public booking page
            }
            $settings = AppointmentSetting::query()->where('branch_id', $branch->id)->first();

            return $settings !== null && $settings->public_booking_enabled && (int) $settings->public_link_version === $version ? ['branch' => $branch, 'settings' => $settings] : null;
        });
    }

    /** @return array<string, mixed> what the manage page may show */
    public function view(Appointment $a): array
    {
        $settings = $this->slots->settings($a->branch_id);
        $open = in_array($a->status, Appointment::OPEN, true);
        $tooLate = $a->starts_at->subMinutes((int) $settings->public_cancel_cutoff_minutes)->isPast();
        $exp = $a->starts_at->copy()->addHours((int) config('appointments.public.link_grace_hours', 6));

        return [
            'lab' => (string) DB::table('companies')->where('id', $a->company_id)->value('name'), 'branch' => (string) DB::table('branches')->forCompany()->where('id', $a->branch_id)->value('name'),
            'name' => explode(' ', trim((string) $a->patient?->name))[0] ?? '', 'appointment_no' => $a->appointment_no, 'status' => $a->status, 'type' => $a->type,
            'date' => $a->appointment_date->toDateString(), 'time' => substr((string) $a->slot_start, 0, 5), 'when' => $a->starts_at->setTimezone($this->slots->timezone())->format('D j M Y, H:i'),
            'can_change' => $open && ! $tooLate, 'too_late' => $open && $tooLate, 'cutoff_minutes' => (int) $settings->public_cancel_cutoff_minutes,
            'urls' => $open ? [
                'slots' => URL::temporarySignedRoute('public.appointments.slots', $exp, ['appointment' => $a->id]),
                'reschedule' => URL::temporarySignedRoute('public.appointments.reschedule', $exp, ['appointment' => $a->id]),
                'cancel' => URL::temporarySignedRoute('public.appointments.cancel', $exp, ['appointment' => $a->id]),
            ] : null,
        ];
    }

    public function assertChangeable(Appointment $a): void
    {
        $settings = $this->slots->settings($a->branch_id);
        if (! in_array($a->status, Appointment::OPEN, true)) {
            throw new LabRuleViolation('This appointment can no longer be changed online.', 'not_editable', 409);
        }
        if ($a->starts_at->subMinutes((int) $settings->public_cancel_cutoff_minutes)->isPast()) {
            throw new LabRuleViolation('It is too close to the appointment to change it online. Please call the lab.', 'too_late', 409);
        }
    }

    /** @return array<string, mixed> */
    public function bookingPage(Branch $branch, AppointmentSetting $s): array
    {
        $exp = now()->addHours(6);
        $params = ['branch' => $branch->id, 'v' => (int) $s->public_link_version];

        return [
            'lab' => (string) DB::table('companies')->where('id', $branch->company_id)->value('name'), 'branch' => ['name' => $branch->name, 'phone' => $branch->phone, 'address' => $branch->address, 'city' => $branch->city],
            'types' => array_values(array_intersect($s->public_types ?? [], ['lab_visit', 'home_collection'])), 'max_advance_days' => (int) $s->max_advance_days, 'min_notice_minutes' => (int) $s->min_notice_minutes,
            'today' => $this->slots->now()->toDateString(),
            'urls' => ['slots' => URL::temporarySignedRoute('public.booking.slots', $exp, $params), 'submit' => URL::temporarySignedRoute('public.booking.store', $exp, $params)],
        ];
    }

    /**
     * Free slots for the public: respects minimum notice and the booking horizon; home collection merges the open routes.
     *
     * @return array{closed: ?string, slots: list<array{start: string, end: string, open: int}>}
     */
    public function publicSlots(string $branchId, AppointmentSetting $s, string $type, string $date): array
    {
        $this->assertWindow($s, $date);
        $routes = $type === 'home_collection' ? AppointmentResource::query()->where('is_active', true)->where('kind', 'route')->orderBy('sort_order')->get() : collect([null]);
        $routes = $routes->isEmpty() ? collect([null]) : $routes;
        $earliest = $this->slots->now()->addMinutes((int) $s->min_notice_minutes);
        $merged = [];
        $closed = null;

        foreach ($routes as $route) {
            $day = $this->slots->slots($branchId, $type, $date, $route?->id, null);
            $closed ??= $day['closed'];
            foreach ($day['slots'] as $slot) {
                $startsAt = CarbonImmutable::parse($date.' '.$slot['start'], $this->slots->timezone());
                if ($slot['open'] > 0 && $startsAt >= $earliest) {
                    $merged[$slot['start']] = ['start' => $slot['start'], 'end' => $slot['end'], 'open' => ($merged[$slot['start']]['open'] ?? 0) + $slot['open']];
                }
            }
        }
        ksort($merged);

        return ['closed' => $closed, 'slots' => array_values($merged)];
    }

    /** Create the booking for an anonymous visitor. @param array<string, mixed> $d validated PublicBookRequest */
    public function book(string $branchId, AppointmentSetting $s, array $d): Appointment
    {
        if (! in_array($d['type'], $s->public_types ?? [], true)) {
            throw new LabRuleViolation('That kind of booking is not available online.', 'type_not_available', 422);
        }
        $this->assertWindow($s, $d['date']);
        if (CarbonImmutable::parse($d['date'].' '.$d['slot_start'], $this->slots->timezone()) < $this->slots->now()->addMinutes((int) $s->min_notice_minutes)) {
            throw new LabRuleViolation('Please choose a later time.', 'too_soon', 422);
        }

        $resourceId = null;
        if ($d['type'] === 'home_collection') {
            $routes = AppointmentResource::query()->where('is_active', true)->where('kind', 'route')->orderBy('sort_order')->get();
            foreach ($routes as $route) {
                $free = collect($this->slots->slots($branchId, 'home_collection', $d['date'], $route->id, null)['slots'])->firstWhere('start', $d['slot_start']);
                if ($free !== null && $free['open'] > 0) {
                    $resourceId = $route->id;
                    break;
                }
            }
            if ($routes->isNotEmpty() && $resourceId === null) {
                throw new LabRuleViolation('That time has just been taken. Please pick another.', 'slot_full', 409);
            }
        }

        $appointment = $this->service->book([
            'new_patient' => ['name' => $d['name'], 'sex' => $d['sex'], 'age_years' => $d['age_years'], 'phone' => $d['phone']], 'confirm_household' => true,
            'type' => $d['type'], 'source' => 'web_link', 'date' => $d['date'], 'slot_start' => $d['slot_start'], 'resource_id' => $resourceId,
            'address' => $d['address'] ?? null, 'items' => $d['items'] ?? [],
        ], null, false);

        // flag for the front desk: the identity is unverified and not matched to an existing patient record
        DB::table('appointments')->forCompany()->where('id', $appointment->id)->update(['notes' => mb_substr('ONLINE BOOKING - not matched to an existing patient. Confirm identity by phone, then match or merge the patient record. '.($appointment->notes ?? ''), 0, 1000)]);

        return $appointment->refresh()->load('items');
    }

    /** A public reschedule obeys the same booking horizon and minimum notice as a new public booking. */
    public function assertRescheduleAllowed(Appointment $a, string $date, string $start): void
    {
        $s = $this->slots->settings($a->branch_id);
        $this->assertWindow($s, $date);
        if (CarbonImmutable::parse($date.' '.$start, $this->slots->timezone()) < $this->slots->now()->addMinutes((int) $s->min_notice_minutes)) {
            throw new LabRuleViolation('Please choose a later time.', 'too_soon', 422);
        }
    }

    private function assertWindow(AppointmentSetting $s, string $date): void
    {
        $day = CarbonImmutable::parse($date, $this->slots->timezone())->startOfDay();
        $today = $this->slots->now()->startOfDay();
        if ($day < $today || $day > $today->addDays((int) $s->max_advance_days)) {
            throw new LabRuleViolation('That date is outside the days open for online booking.', 'out_of_window', 422);
        }
    }
}
