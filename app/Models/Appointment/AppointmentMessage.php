<?php

namespace App\Models\Appointment;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AppointmentMessage extends Model
{
    use BelongsToBranch, BelongsToCompany, HasUuids;

    protected $table = 'appointment_messages';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }
}
