<?php

namespace App\Models\Appointment;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Models\Scopes\PortalPatientScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Appointment extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasUuids;

    public const TYPES = ['lab_visit', 'home_collection', 'centre_visit', 'corporate', 'imaging'];

    public const SOURCES = ['phone', 'walk_in', 'whatsapp', 'web_link', 'corporate', 'portal'];

    /** Statuses that hold a place in the schedule. */
    public const LIVE = ['requested', 'confirmed', 'reminded', 'rescheduled', 'arrived', 'dispatched', 'collected', 'completed'];

    /** Statuses a booking can still be moved / cancelled from. */
    public const OPEN = ['requested', 'confirmed', 'reminded', 'rescheduled'];

    protected $table = 'appointments';

    protected $guarded = ['id', 'company_id'];

    /** PHI: the audit log shows THAT these changed, never the values. */
    protected array $auditMask = ['contact_phone', 'address', 'notes'];

    protected static function booted(): void
    {
        static::addGlobalScope(new PortalPatientScope('patient_id'));
    }

    protected function casts(): array
    {
        return [
            'contact_phone' => 'encrypted',
            'address' => 'encrypted',
            'appointment_date' => 'date',
            'starts_at' => 'datetime',
            'visit_charge' => 'decimal:2',
            'estimated_total' => 'decimal:2',
            'advance_amount' => 'decimal:2',
            'latitude' => 'decimal:6',
            'longitude' => 'decimal:6',
            'advance_received_at' => 'datetime',
            'converted_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'arrived_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'collected_at' => 'datetime',
            'completed_at' => 'datetime',
            'no_show_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'reschedule_count' => 'integer',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(AppointmentResource::class, 'resource_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(AppointmentItem::class);
    }

    public function history(): HasMany
    {
        return $this->hasMany(AppointmentHistory::class)->orderBy('created_at');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AppointmentMessage::class)->orderBy('created_at');
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE, true);
    }
}
