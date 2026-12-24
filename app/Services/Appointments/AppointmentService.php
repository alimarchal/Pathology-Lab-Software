<?php

namespace App\Services\Appointments;

use App\Exceptions\LabRuleViolation;
use App\Models\Appointment\Appointment;
use App\Models\Appointment\AppointmentResource;
use App\Models\Party\Patient;
use App\Models\Platform\Setting;
use App\Models\User;
use App\Services\Accounting\LedgerChainService;
use App\Services\Lab\LabAudit;
use App\Services\Lab\PatientService;
use App\Services\Lab\PricingService;
use App\Services\NumberSequenceService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Booking rules. Every write is ONE transaction: capacity check under the (scope, day) row lock, the appointment, its tests, the
 * history row and the audit entry exist together or not at all. Capacity can be exceeded only with appointments.override + a reason.
 */
class AppointmentService
{
    /** from => allowed next statuses (reschedule and convert have their own methods) */
    public const FLOW = [
        'requested' => ['confirmed', 'arrived', 'dispatched', 'cancelled', 'no_show'],
        'confirmed' => ['reminded', 'arrived', 'dispatched', 'cancelled', 'no_show'],
        'reminded' => ['confirmed', 'arrived', 'dispatched', 'cancelled', 'no_show'],
        'rescheduled' => ['confirmed', 'reminded', 'arrived', 'dispatched', 'cancelled', 'no_show'],
        'arrived' => ['collected', 'completed'],
        'dispatched' => ['collected', 'no_show'],
        'collected' => ['completed'],
        'completed' => [],
        'cancelled' => [],
        'no_show' => [],
    ];

    private const STAMP = ['confirmed' => 'confirmed_at', 'arrived' => 'arrived_at', 'dispatched' => 'dispatched_at', 'collected' => 'collected_at', 'completed' => 'completed_at', 'no_show' => 'no_show_at'];

    public function __construct(
        private SlotService $slots, private PatientService $patients, private PricingService $pricing, private NumberSequenceService $numbers,
        private LabAudit $audit, private CurrentTenant $tenant, private AppointmentAdvanceService $advances,
    ) {}

    /**
     * @param  array<string, mixed>  $d  validated booking data (see StoreAppointmentRequest)
     */
    public function book(array $d, ?User $by, bool $canOverride = false): Appointment
    {
        $branchId = $this->tenant->branchId() ?? throw new LabRuleViolation('Pick a branch before booking.', 'branch_required');

        return DB::transaction(function () use ($d, $by, $canOverride, $branchId) {
            if (Money::cents($d['advance_amount'] ?? 0) > 0) {
                app(LedgerChainService::class)->queue();
            }
            $patient = $this->resolvePatient($d, $by, $branchId);
            $f = $this->normalise($d, $patient, $branchId);
            $override = $this->guardCapacity($branchId, $f, null, $canOverride, $d['override_reason'] ?? null, $by);

            $this->assertPatientFree($patient->id, $f['date'], $f['start'], null);
            $appointment = Appointment::query()->create($f['row'] + [
                'appointment_no' => $this->numbers->next('appointment', $branchId), 'patient_id' => $patient->id, 'status' => 'requested',
                'source' => $d['source'] ?? 'phone', 'created_by' => $by?->getKey(),
                'capacity_override_reason' => $override ? $d['override_reason'] : null, 'capacity_overridden_by' => $override ? $by?->getKey() : null,
            ]);
            $this->takeAdvance($appointment, $d, $by);
            $this->syncItems($appointment, $f['items']);
            $this->history($appointment, 'created', null, 'requested', null, $by, ['source' => $appointment->source, 'type' => $appointment->type]);

            if ($override) {
                $this->audit->custom((string) $appointment->company_id, $branchId, 'appointment_capacity_override', $appointment->getMorphClass(), $appointment->id, null, ['reason' => $d['override_reason']]);
                $this->history($appointment, 'override', null, null, $d['override_reason'], $by);
            }

            return $appointment->load('items');
        });
    }

    /** Edit non-schedule details (tests, address, notes, referrer, advance). Date / slot / resource changes go through reschedule(). */
    public function update(Appointment $a, array $d, ?User $by): Appointment
    {
        return DB::transaction(function () use ($a, $d, $by) {
            if (Money::cents($d['advance_amount'] ?? 0) > 0) {
                app(LedgerChainService::class)->queue();
            }
            $a = Appointment::query()->whereKey($a->id)->lockForUpdate()->firstOrFail();
            $this->requireOpen($a);

            $patch = [];
            foreach (['notes', 'address', 'city', 'zone', 'contact_phone', 'referrer_id', 'corporate_client_id', 'latitude', 'longitude'] as $k) {
                if (array_key_exists($k, $d)) {
                    $patch[$k] = $d[$k];
                }
            }
            if (array_key_exists('visit_charge', $d)) {
                $patch['visit_charge'] = Money::fmt(Money::cents($d['visit_charge']));
            }
            if (isset($d['items'])) {
                $items = $this->priceItems($d['items'], $a, $a->patient);
                $this->syncItems($a, $items['rows']);
                $patch['estimated_total'] = Money::fmt($items['total'] + Money::cents($patch['visit_charge'] ?? $a->visit_charge));
            } elseif (array_key_exists('visit_charge', $patch)) {
                $itemsTotal = Money::cents(DB::table('appointment_items')->forCompany()->where('appointment_id', $a->id)->sum('est_price'));
                $patch['estimated_total'] = Money::fmt($itemsTotal + Money::cents($patch['visit_charge']));
            }
            if ($patch !== []) {
                $a->forceFill($patch)->save();
            }
            $this->takeAdvance($a, $d, $by);
            $this->history($a, 'updated', $a->status, $a->status, null, $by, ['fields' => array_keys($patch + (isset($d['items']) ? ['items' => 1] : []))]);

            return $a->refresh()->load('items');
        });
    }

    /** Move to another date / slot / resource. Same capacity rules as booking; history keeps the old slot. */
    public function reschedule(Appointment $a, array $d, ?User $by, bool $canOverride = false, string $via = 'staff'): Appointment
    {
        return DB::transaction(function () use ($a, $d, $by, $canOverride, $via) {
            $a = Appointment::query()->whereKey($a->id)->lockForUpdate()->firstOrFail();
            $this->requireOpen($a);
            $old = ['date' => $a->appointment_date->toDateString(), 'start' => substr((string) $a->slot_start, 0, 5), 'resource_id' => $a->resource_id];

            $f = $this->normalise([
                'type' => $a->type, 'date' => $d['date'], 'slot_start' => $d['slot_start'], 'resource_id' => array_key_exists('resource_id', $d) ? $d['resource_id'] : $a->resource_id,
                'collection_centre_id' => $a->collection_centre_id, 'corporate_client_id' => $a->corporate_client_id, 'address' => $a->address,
            ], $a->patient, $a->branch_id, reschedule: true);
            $override = $this->guardCapacity($a->branch_id, $f, $a->id, $canOverride, $d['override_reason'] ?? null, $by);
            $this->assertPatientFree($a->patient_id, $f['date'], $f['start'], $a->id);

            $a->forceFill([
                'appointment_date' => $f['row']['appointment_date'], 'slot_start' => $f['row']['slot_start'], 'slot_end' => $f['row']['slot_end'], 'starts_at' => $f['row']['starts_at'],
                'resource_id' => $f['row']['resource_id'], 'status' => 'rescheduled', 'reschedule_count' => $a->reschedule_count + 1,
                'capacity_override_reason' => $override ? $d['override_reason'] : $a->capacity_override_reason,
            ])->save();

            $this->history($a, 'rescheduled', null, 'rescheduled', $d['reason'] ?? null, $by, ['from' => $old, 'to' => ['date' => $f['row']['appointment_date'], 'start' => substr((string) $f['row']['slot_start'], 0, 5), 'resource_id' => $f['row']['resource_id']], 'via' => $via]);
            if ($override) {
                $this->audit->custom((string) $a->company_id, $a->branch_id, 'appointment_capacity_override', $a->getMorphClass(), $a->id, null, ['reason' => $d['override_reason']]);
            }
            $this->syncHomeVisit($a);
            // the new time gets its own reminders
            DB::table('appointment_messages')->forCompany()->where('appointment_id', $a->id)->whereIn('kind', ['reminder_24h', 'reminder_2h'])->delete();

            return $a->refresh();
        });
    }

    /**
     * An advance already taken is never dropped silently: it stays "held" on account and the history says so. With $refundAdvance a staff
     * member opens the maker-checker refund in the same transaction (a public link cannot, it has no user).
     */
    public function cancel(Appointment $a, string $reason, ?User $by, string $via = 'staff', bool $refundAdvance = false): Appointment
    {
        return DB::transaction(function () use ($a, $reason, $by, $via, $refundAdvance) {
            $a = Appointment::query()->whereKey($a->id)->lockForUpdate()->firstOrFail();
            if (! in_array($a->status, Appointment::OPEN, true)) {
                throw new LabRuleViolation('Only an open booking can be cancelled.', 'not_cancellable', 409);
            }
            $from = $a->status;
            $a->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $by?->getKey(), 'cancel_reason' => $reason])->save();
            $this->history($a, 'status', $from, 'cancelled', $reason, $by, ['via' => $via]);
            $this->settleAdvanceOnLoss($a, $reason, $by, $refundAdvance);

            return $a;
        });
    }

    /** confirmed / reminded / arrived / dispatched / collected / completed / no_show */
    public function transition(Appointment $a, string $to, ?User $by, ?string $reason = null): Appointment
    {
        return DB::transaction(function () use ($a, $to, $by, $reason) {
            $a = Appointment::query()->whereKey($a->id)->lockForUpdate()->firstOrFail();
            $this->assertMove($a, $to);
            $from = $a->status;
            $a->forceFill(['status' => $to] + (isset(self::STAMP[$to]) ? [self::STAMP[$to] => now()] : []))->save();
            $this->history($a, 'status', $from, $to, $reason, $by);
            if ($to === 'dispatched') {
                $this->syncHomeVisit($a, 'en_route');
            }
            if ($to === 'no_show') {
                $this->settleAdvanceOnLoss($a, $reason ?? 'No show', $by, false);
            }

            return $a;
        });
    }

    public function assertMove(Appointment $a, string $to): void
    {
        if (! in_array($to, self::FLOW[$a->status] ?? [], true)) {
            throw new LabRuleViolation("A {$a->status} booking cannot become {$to}.", 'invalid_transition', 409, ['from' => $a->status, 'to' => $to]);
        }
        if ($to === 'dispatched' && $a->type !== 'home_collection') {
            throw new LabRuleViolation('Only home-collection bookings are dispatched.', 'invalid_transition', 409);
        }
        if ($to === 'arrived' && $a->type === 'home_collection') {
            throw new LabRuleViolation('A home-collection booking is dispatched, not arrived.', 'invalid_transition', 409);
        }
    }

    public function history(Appointment $a, string $event, ?string $from, ?string $to, ?string $reason, ?User $by, ?array $meta = null): void
    {
        DB::table('appointment_status_history')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $a->company_id, 'branch_id' => $a->branch_id, 'appointment_id' => $a->id, 'event' => $event,
            'from_status' => $from, 'to_status' => $to, 'reason' => $reason === null ? null : mb_substr($reason, 0, 255), 'actor_id' => $by?->getKey(), 'meta' => $meta === null ? null : json_encode($meta), 'created_at' => now(),
        ]);
        $this->audit->custom((string) $a->company_id, $a->branch_id, "appointment_{$event}", $a->getMorphClass(), $a->id, $from === null ? null : ['status' => $from], ['status' => $to] + ($reason === null ? [] : ['reason' => $reason]));
    }

    // -------------------------------------------------------------------------------------------------------------------------

    /** One patient, one place at a time (the partial unique index is the backstop; this gives the friendly answer). */
    private function assertPatientFree(string $patientId, string $date, string $start, ?string $exceptId): void
    {
        $clash = DB::table('appointments')->where('company_id', $this->tenant->companyId())->where('patient_id', $patientId)->where('appointment_date', $date)->where('slot_start', $start)
            ->whereIn('status', Appointment::LIVE)->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))->first(['id', 'appointment_no']);
        if ($clash !== null) {
            throw new LabRuleViolation('This patient already has a booking at that time.', 'patient_double_booked', 409, ['appointment_no' => $clash->appointment_no]);
        }
    }

    private function requireOpen(Appointment $a): void
    {
        if (! in_array($a->status, Appointment::OPEN, true)) {
            throw new LabRuleViolation('This booking can no longer be changed.', 'not_editable', 409, ['status' => $a->status]);
        }
    }

    private function resolvePatient(array $d, ?User $by, string $branchId): Patient
    {
        if (! empty($d['patient_id'])) {
            return Patient::query()->findOrFail($d['patient_id']);
        }
        $n = $d['new_patient'] ?? throw new LabRuleViolation('Choose a patient or give the caller\'s name, phone, age and sex.', 'patient_required');

        // A phone number is NOT unique (parents, children, spouse share one): matches are offered as a household to pick from.
        if (! empty($n['phone']) && empty($d['confirm_household'])) {
            $matches = $this->patients->findDuplicates($n['phone'], null);
            if ($matches->isNotEmpty()) {
                throw new LabRuleViolation('Patients with this phone number already exist. Pick one, or confirm this is another family member.', 'household_exists', 409, ['candidates' => $matches->values()->all()]);
            }
        }

        if ($by !== null) {
            return $this->patients->register($n, $by, (bool) ($d['confirm_duplicate'] ?? false));
        }

        // public booking (no staff user): NEVER attach an anonymous request to an existing patient record (that would leak whose phone/name is on file
        // and let a stranger book into someone's record). It always gets its own minimal record; the front desk matches or merges it (the booking
        // is flagged by PublicBookingService).
        $dob = now()->subYears((int) ($n['age_years'] ?? 30))->toDateString();

        return Patient::query()->create(['name' => trim($n['name']), 'sex' => $n['sex'] ?? 'other', 'dob' => $dob, 'dob_is_estimated' => true, 'phone' => $n['phone'] ?? null, 'mrn' => $this->numbers->next('patient_mrn'), 'registered_branch_id' => $branchId])->refresh();
    }

    /**
     * Validate the schedule part of a request and build the appointment columns.
     *
     * @return array{row: array<string, mixed>, items: array<string, mixed>, scope: array{0: string, 1: string}, channel: string, capacity: int, daily: ?int, end: string}
     */
    private function normalise(array $d, Patient $patient, string $branchId, bool $reschedule = false): array
    {
        $type = $d['type'];
        $channel = SlotService::CHANNEL[$type] ?? throw new LabRuleViolation('Unknown appointment type.', 'invalid_type');
        $resourceId = $d['resource_id'] ?? null;
        $centreId = $d['collection_centre_id'] ?? null;
        $resource = $resourceId === null ? null : AppointmentResource::query()->where('is_active', true)->where('branch_id', $branchId)->findOrFail($resourceId);

        if ($type === 'imaging' && $resource === null) {
            throw new LabRuleViolation('Choose the scanner / room for an imaging appointment.', 'resource_required');
        }
        if ($type === 'home_collection' && blank($d['address'] ?? null)) {
            throw new LabRuleViolation('A home collection needs the address.', 'address_required');
        }
        if ($type === 'centre_visit' && $centreId === null) {
            throw new LabRuleViolation('Choose the collection centre.', 'centre_required');
        }
        if ($type === 'corporate' && empty($d['corporate_client_id'])) {
            throw new LabRuleViolation('Choose the corporate client.', 'corporate_required');
        }
        if ($resource !== null && ($resource->kind === 'route') !== ($type === 'home_collection')) {
            throw new LabRuleViolation('That resource cannot take this kind of appointment.', 'resource_mismatch');
        }

        $date = (string) $d['date'];
        $slot = $this->slots->slotAt($branchId, $type, $date, (string) $d['slot_start'], $resourceId, $centreId);
        if ($closed = $this->slots->blackout($branchId, $date, $resourceId, $centreId)) {
            throw new LabRuleViolation("Closed on that day: {$closed}.", 'closed_day', 409, ['reason' => $closed]);
        }
        if ($slot === null) {
            throw new LabRuleViolation('That time is outside working hours or not on the slot grid.', 'invalid_slot', 422);
        }

        $priced = $reschedule ? ['rows' => [], 'total' => 0] : $this->priceItems($d['items'] ?? [], null, $patient);
        $visit = $type === 'home_collection'
            ? Money::cents($d['visit_charge'] ?? $resource?->zone_charge ?? Setting::lookup('home_collection.charge', 0))
            : 0;

        $row = [
            'type' => $type, 'appointment_date' => $date, 'slot_start' => $slot['start'], 'slot_end' => $slot['end'],
            'starts_at' => $this->slots->startsAt($date, $slot['start']), 'resource_id' => $resourceId, 'collection_centre_id' => $centreId,
        ];
        if (! $reschedule) {
            $row += [
                'corporate_client_id' => $d['corporate_client_id'] ?? null, 'referrer_id' => $d['referrer_id'] ?? null,
                'contact_phone' => $d['contact_phone'] ?? $patient->phone, 'address' => $d['address'] ?? null, 'city' => $d['city'] ?? null,
                'latitude' => $d['latitude'] ?? null, 'longitude' => $d['longitude'] ?? null, 'zone' => $d['zone'] ?? ($type === 'home_collection' ? $resource?->name : null),
                'visit_charge' => Money::fmt($visit), 'estimated_total' => Money::fmt($priced['total'] + $visit), 'notes' => $d['notes'] ?? null,
            ];
        }

        return ['row' => $row, 'items' => $priced['rows'], 'scope' => $this->slots->scope($branchId, $resourceId, $centreId), 'channel' => $channel,
            'capacity' => $slot['capacity'], 'daily' => $resource?->daily_capacity, 'end' => $slot['end']] + ['resource' => $resourceId, 'centre' => $centreId, 'date' => $date, 'start' => $slot['start'], 'ends_at' => $this->slots->startsAt($date, $slot['end'])];
    }

    /**
     * The capacity gate. Locks the (scope, day) row, counts live bookings of the slot (and of the day for routes with a daily cap).
     * Returns true when the booking goes through ONLY because an authorised user overrode a full slot.
     */
    private function guardCapacity(string $branchId, array $f, ?string $exceptId, bool $canOverride, ?string $reason, ?User $by): bool
    {
        [$kind, $scopeId] = $f['scope'];
        $company = (string) $this->tenant->companyId();

        DB::table('appointment_day_locks')->insertOrIgnore(['id' => (string) Str::uuid7(), 'company_id' => $company, 'branch_id' => $branchId, 'scope_kind' => $kind, 'scope_id' => $scopeId, 'lock_date' => $f['date']]);
        DB::selectOne('SELECT id FROM appointment_day_locks WHERE company_id = ? AND scope_kind = ? AND scope_id = ? AND lock_date = ? FOR UPDATE', [$company, $kind, $scopeId, $f['date']]);

        if ($f['ends_at'] <= now() && ! $canOverride) {
            throw new LabRuleViolation('That slot is already over.', 'slot_past', 422);
        }

        $booked = $this->slots->booked($branchId, $f['channel'], $f['date'], $f['resource'], $f['centre'], $exceptId);
        $full = ($booked[$f['start']] ?? 0) >= $f['capacity'];
        $dayFull = $f['daily'] !== null && array_sum($booked) >= $f['daily'];

        if (! $full && ! $dayFull) {
            return false;
        }
        if ($canOverride && filled($reason) && mb_strlen(trim((string) $reason)) >= 3) {
            return true;
        }

        throw new LabRuleViolation($dayFull ? 'This route is fully booked for the day.' : 'This slot is full.', $dayFull ? 'day_full' : 'slot_full', 409, [
            'capacity' => $dayFull ? $f['daily'] : $f['capacity'], 'can_override' => $canOverride, 'needs_reason' => $canOverride,
        ]);
    }

    /**
     * @param  list<array{type: string, id: string}>  $items
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    private function priceItems(array $items, ?Appointment $a, Patient $patient): array
    {
        if ($items === []) {
            return ['rows' => [], 'total' => 0];
        }
        $basket = $this->pricing->basket($items, $this->pricing->resolvePriceListId(null, null, null, null), $patient->sex ?? 'any');
        $rows = array_map(fn ($l) => ['item_type' => $l['type'], 'test_id' => $l['type'] === 'test' ? $l['id'] : null, 'package_id' => $l['type'] === 'package' ? $l['id'] : null, 'est_price' => Money::fmt($l['price_cents'])], $basket['lines']);

        return ['rows' => $rows, 'total' => array_sum(array_column($basket['lines'], 'price_cents'))];
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function syncItems(Appointment $a, array $rows): void
    {
        DB::table('appointment_items')->forCompany()->where('appointment_id', $a->id)->delete();
        if ($rows !== []) {
            DB::table('appointment_items')->insert(array_map(fn ($r) => $r + ['id' => (string) Str::uuid7(), 'company_id' => $a->company_id, 'appointment_id' => $a->id], $rows));
        }
    }

    /** A deposit given with the booking becomes a real receipt (shift, receipt number, accounting) in the same transaction. */
    private function takeAdvance(Appointment $a, array $d, ?User $by): void
    {
        $cents = Money::cents($d['advance_amount'] ?? 0);
        if ($cents <= 0) {
            return;
        }
        $now = $this->advances->state($a);
        if (in_array($now['status'], ['held', 'applied'], true) && Money::cents($now['amount']) === $cents) {
            return; // the form was saved again with the same advance: nothing new to receive
        }
        if ($by === null) {
            throw new LabRuleViolation('An advance can only be taken by a staff member.', 'advance_staff_only', 403);
        }
        $payment = $this->advances->receive($a, $cents, $d['advance_method'] ?? 'cash', $d['advance_reference'] ?? null, $by);
        $this->history($a, 'advance_received', $a->status, $a->status, null, $by, ['payment_id' => $payment->id, 'receipt_no' => $payment->receipt_no, 'amount' => $payment->amount, 'method' => $payment->method]);
    }

    /** Cancelled / no-show with money held: record it (so the counter sees it) and optionally open the refund. */
    private function settleAdvanceOnLoss(Appointment $a, string $reason, ?User $by, bool $refund): void
    {
        $state = $this->advances->state($a);
        if ($state['held'] === '0.00') {
            return;
        }
        $this->history($a, 'advance_held', $a->status, $a->status, null, $by, ['held' => $state['held'], 'receipt_no' => $state['receipt_no']]);
        if ($refund && $by !== null) {
            $this->advances->requestRefund($a, $reason, $by);
        }
    }

    /** Keep the home-collection visit of a converted appointment in step with the booking. */
    private function syncHomeVisit(Appointment $a, ?string $status = null): void
    {
        if ($a->order_id === null || $a->type !== 'home_collection') {
            return;
        }
        $q = DB::table('home_collection_visits')->where('company_id', $a->company_id)->where('order_id', $a->order_id)->whereIn('status', ['requested', 'scheduled', 'en_route']);
        $status === null
            ? $q->update(['scheduled_date' => $a->appointment_date->toDateString(), 'slot_start' => $a->slot_start, 'slot_end' => $a->slot_end, 'updated_at' => now()])
            : $q->whereIn('status', ['requested', 'scheduled'])->update(['status' => $status, 'updated_at' => now()]);
    }
}
