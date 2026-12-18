<?php

namespace App\Models\Scopes;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Defence in depth for the patient portal: a user with account_type = 'patient' only ever sees rows that belong to their own patient,
 * whatever route or query a developer writes. Staff are unaffected (one cheap in-memory check). A portal user without an active
 * portal account sees nothing.
 *
 * $path says how the model reaches the patient: 'self' (the patients table), 'patient_id', 'order_id', 'order_item_id'.
 */
class PortalPatientScope implements Scope
{
    public function __construct(private readonly string $path = 'patient_id') {}

    public function apply(Builder $builder, Model $model): void
    {
        $tenant = app(CurrentTenant::class);

        if ($tenant->isReferrerUser()) {
            $this->applyReferrer($builder, $model, $tenant->portalReferrerId());

            return;
        }

        if (! $tenant->isPortalUser()) {
            return;
        }

        $patientId = $tenant->portalPatientId();

        if ($patientId === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $column = fn (string $name) => $model->qualifyColumn($name);

        match ($this->path) {
            'self' => $builder->where($column('id'), $patientId),
            'patient_id' => $builder->where($column('patient_id'), $patientId),
            'order_id' => $builder->whereIn($column('order_id'), fn ($q) => $q->select('id')->from('orders')->where('patient_id', $patientId)),
            'order_item_id' => $builder->whereIn($column('order_item_id'), fn ($q) => $q->select('order_items.id')->from('order_items')
                ->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.patient_id', $patientId)),
            default => throw new \InvalidArgumentException("Unknown portal path [{$this->path}]."),
        };
    }

    /**
     * Doctor-portal logins: orders that name their referrer, the patients and reports of those orders, and nothing else. A model that reaches the
     * patient another way (invoices, payments, appointments) is invisible to a doctor: money and bookings are not theirs to see.
     */
    private function applyReferrer(Builder $builder, Model $model, ?string $referrerId): void
    {
        if ($referrerId === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $column = fn (string $name) => $model->qualifyColumn($name);
        $mine = fn ($q) => $q->select('orders.id')->from('orders')->where('orders.referrer_id', $referrerId);

        match (true) {
            $model->getTable() === 'orders' => $builder->where($column('referrer_id'), $referrerId),
            $this->path === 'self' => $builder->whereIn($column('id'), fn ($q) => $q->select('orders.patient_id')->from('orders')->where('orders.referrer_id', $referrerId)),
            $this->path === 'order_id' => $builder->whereIn($column('order_id'), $mine),
            $this->path === 'order_item_id' => $builder->whereIn($column('order_item_id'), fn ($q) => $q->select('order_items.id')->from('order_items')
                ->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.referrer_id', $referrerId)),
            default => $builder->whereRaw('1 = 0'),
        };
    }
}
