<?php

namespace App\Http\Requests\Appointments;

use App\Http\Requests\Lab\LabRequest;

/** Replaces every working-hours window of one scope (branch / centre / resource) and channel in one go. */
class ScheduleRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'channel' => ['required', 'in:lab,home,imaging'], 'collection_centre_id' => ['nullable', 'uuid'], 'resource_id' => ['nullable', 'uuid'],
            'windows' => ['present', 'array', 'max:70'],
            'windows.*.weekday' => ['required', 'integer', 'between:0,6'],
            'windows.*.opens_at' => ['required', 'date_format:H:i'], 'windows.*.closes_at' => ['required', 'date_format:H:i', 'after:windows.*.opens_at'],
            'windows.*.slot_minutes' => ['required', 'integer', 'between:5,240'], 'windows.*.capacity' => ['required', 'integer', 'between:1,500'],
            'windows.*.is_active' => ['boolean'],
        ];
    }
}
