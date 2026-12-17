<?php

namespace App\Http\Requests\Appointments;

use App\Http\Requests\Lab\LabRequest;

class BlackoutRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'date_from' => ['required', 'date_format:Y-m-d'], 'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'reason' => ['required', 'string', 'min:2', 'max:150'], 'resource_id' => ['nullable', 'uuid'], 'collection_centre_id' => ['nullable', 'uuid'],
        ];
    }
}
