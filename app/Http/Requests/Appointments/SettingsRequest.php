<?php

namespace App\Http\Requests\Appointments;

use App\Http\Requests\Lab\LabRequest;
use App\Models\Appointment\Appointment;
use Illuminate\Validation\Rule;

class SettingsRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'public_booking_enabled' => ['sometimes', 'boolean'], 'rotate_link' => ['sometimes', 'boolean'],
            'public_types' => ['sometimes', 'array', 'min:1'], 'public_types.*' => [Rule::in(Appointment::TYPES)],
            'min_notice_minutes' => ['sometimes', 'integer', 'between:0,43200'], 'max_advance_days' => ['sometimes', 'integer', 'between:1,365'],
            'public_cancel_cutoff_minutes' => ['sometimes', 'integer', 'between:0,43200'],
            'send_confirmation' => ['sometimes', 'boolean'], 'send_reminders' => ['sometimes', 'boolean'],
            'channels' => ['sometimes', 'array', 'min:1'], 'channels.*' => ['in:whatsapp,sms,email'],
        ];
    }
}
