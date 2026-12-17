<?php

namespace App\Models\Appointment;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AppointmentBlackout extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasUuids;

    protected $table = 'appointment_blackouts';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['date_from' => 'date', 'date_to' => 'date'];
    }
}
