<?php

namespace App\Http\Requests\Appointments;

use App\Http\Requests\Lab\LabRequest;
use App\Services\Lab\PaymentService;
use Illuminate\Validation\Rule;

class UpdateAppointmentRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'items' => ['sometimes', 'array', 'max:100'], 'items.*.type' => ['required', 'in:test,package'], 'items.*.id' => ['required', 'uuid'],
            'notes' => ['nullable', 'string', 'max:1000'], 'contact_phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'], 'city' => ['nullable', 'string', 'max:100'], 'zone' => ['nullable', 'string', 'max:150'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'referrer_id' => ['nullable', 'uuid'], 'corporate_client_id' => ['nullable', 'uuid'], 'visit_charge' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'advance_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'], 'advance_method' => ['nullable', Rule::in(PaymentService::METHODS)], 'advance_reference' => ['nullable', 'string', 'max:80'],
        ];
    }
}
