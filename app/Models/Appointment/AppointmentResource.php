<?php

namespace App\Models\Appointment;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AppointmentResource extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasUuids, SoftDeletes;

    protected $table = 'appointment_resources';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'zone_charge' => 'decimal:2', 'capacity_per_slot' => 'integer', 'daily_capacity' => 'integer', 'deleted_at' => 'datetime'];
    }
}
