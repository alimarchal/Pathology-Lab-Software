<?php

namespace App\Models\Appointment;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AppointmentItem extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'appointment_items';

    protected $guarded = ['id', 'company_id'];

    public $timestamps = false;
}
