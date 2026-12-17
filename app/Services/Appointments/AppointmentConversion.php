<?php

namespace App\Services\Appointments;

use App\Exceptions\LabRuleViolation;
use App\Models\Appointment\Appointment;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\Lab\OrderService;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/**
 * Appointment -> order in one click through the existing OrderService (no second entry of patient / tests / home details). The appointment row
 * is locked, so a double click or two receptionists get the SAME order back; orders.appointment_id has a partial unique index as the backstop.
 */
class AppointmentConversion
{
    public function __construct(private OrderService $orders, private AppointmentService $appointments, private CurrentTenant $tenant) {}

    /**
     * @param  array<string, mixed>  $extra  collect_now, payments[], priority, coupon_code, clinical_notes
     * @return array{order: Order, created: bool, result: array<string, mixed>|null}
     */
    public function convert(Appointment $appointment, User $by, array $extra = []): array
    {
        return DB::transaction(function () use ($appointment, $by, $extra) {
            $a = Appointment::query()->whereKey($appointment->id)->lockForUpdate()->firstOrFail();

            if ($a->order_id !== null) {
                $existing = Order::query()->find($a->order_id);
                if ($existing !== null && $existing->status !== 'cancelled') {
                    return ['order' => $existing, 'created' => false, 'result' => null];
                }
            }
            if (! in_array($a->status, [...Appointment::OPEN, 'arrived', 'dispatched', 'collected'], true)) {
                throw new LabRuleViolation('A '.str_replace('_', ' ', $a->status).' booking cannot be turned into an order.', 'not_convertible', 409);
            }
            if ($this->tenant->branchId() !== $a->branch_id) {
                throw new LabRuleViolation('Switch to the booking\'s branch to create its order.', 'wrong_branch', 409);
            }

            $items = DB::table('appointment_items')->where('appointment_id', $a->id)->get(['item_type', 'test_id', 'package_id']);
            if ($items->isEmpty()) {
                throw new LabRuleViolation('Add at least one test to the booking before creating the order.', 'no_tests', 422);
            }

            $payload = [
                'patient_id' => $a->patient_id, 'referrer_id' => $a->referrer_id, 'corporate_client_id' => $a->corporate_client_id, 'collection_centre_id' => $a->collection_centre_id,
                'items' => $items->map(fn ($i) => ['type' => $i->item_type, 'id' => $i->item_type === 'test' ? $i->test_id : $i->package_id])->all(),
                'priority' => $extra['priority'] ?? 'routine', 'clinical_notes' => $extra['clinical_notes'] ?? null, 'collect_now' => (bool) ($extra['collect_now'] ?? false),
                'coupon_code' => $extra['coupon_code'] ?? null, 'payments' => $extra['payments'] ?? [],
            ];

            if ($a->type === 'home_collection') {
                $payload['home_collection'] = [
                    'address' => $a->address, 'city' => $a->city, 'latitude' => $a->latitude, 'longitude' => $a->longitude, 'contact_phone' => $a->contact_phone,
                    'scheduled_date' => $a->appointment_date->toDateString(), 'slot_start' => substr((string) $a->slot_start, 0, 5), 'slot_end' => substr((string) $a->slot_end, 0, 5),
                    'phlebotomist_id' => $a->resource?->user_id, 'visit_charge' => $a->visit_charge, 'notes' => $a->notes,
                ];
            }

            // the advance taken at booking becomes the first payment, once (a later re-conversion after a cancelled order does not repeat it)
            $advanceApplied = false;
            if ($a->converted_at === null && Money::cents($a->advance_amount) > 0) {
                $quote = $this->orders->quote($payload, $by);
                $cap = min(Money::cents($a->advance_amount), Money::cents($quote['total']));
                if ($cap > 0) {
                    array_unshift($payload['payments'], ['method' => $a->advance_method ?? 'cash', 'amount' => Money::fmt($cap), 'reference' => $a->advance_reference ?: 'Advance '.$a->appointment_no]);
                    $advanceApplied = true;
                }
            }

            $result = $this->orders->create($payload, $by);
            /** @var Order $order */
            $order = $result['order'];
            DB::table('orders')->where('id', $order->id)->update(['appointment_id' => $a->id]);

            $from = $a->status;
            $to = $a->type === 'home_collection' || in_array($from, ['arrived', 'dispatched', 'collected'], true) ? $from : 'arrived';
            $a->forceFill(['order_id' => $order->id, 'converted_at' => now(), 'converted_by' => $by->getKey(), 'status' => $to, 'arrived_at' => $a->arrived_at ?? ($to === 'arrived' ? now() : null)])->save();
            $this->appointments->history($a, 'converted', $from, $to, null, $by, ['order_id' => $order->id, 'order_no' => $order->order_no, 'advance_applied' => $advanceApplied]);

            return ['order' => $order, 'created' => true, 'result' => $result];
        });
    }
}
