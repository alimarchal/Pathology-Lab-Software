<?php

namespace App\Models\Appointment;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AppointmentSetting extends Model
{
    use Auditable, BelongsToBranch, BelongsToCompany, HasUuids;

    protected $table = 'appointment_settings';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['public_booking_enabled' => 'boolean', 'send_confirmation' => 'boolean', 'send_reminders' => 'boolean', 'public_types' => 'array', 'channels' => 'array', 'public_link_version' => 'integer'];
    }
}
