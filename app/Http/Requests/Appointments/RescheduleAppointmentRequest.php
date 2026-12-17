<?php

namespace App\Http\Requests\Appointments;

use App\Http\Requests\Lab\LabRequest;

class RescheduleAppointmentRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'], 'slot_start' => ['required', 'date_format:H:i'], 'resource_id' => ['nullable', 'uuid'],
            'reason' => ['nullable', 'string', 'max:255'], 'override_reason' => ['nullable', 'string', 'min:3', 'max:255'],
        ];
    }
}
