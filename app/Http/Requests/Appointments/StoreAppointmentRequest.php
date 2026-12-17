<?php

namespace App\Http\Requests\Appointments;

use App\Http\Requests\Lab\LabRequest;
use App\Models\Appointment\Appointment;
use App\Services\Lab\PaymentService;
use Illuminate\Validation\Rule;

class StoreAppointmentRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'patient_id' => ['nullable', 'uuid', 'required_without:new_patient'],
            'new_patient' => ['nullable', 'array', 'required_without:patient_id'],
            'new_patient.name' => ['required_with:new_patient', 'string', 'min:2', 'max:150'],
            'new_patient.sex' => ['required_with:new_patient', 'in:male,female,other'],
            'new_patient.age_years' => ['nullable', 'integer', 'between:0,120'], 'new_patient.dob' => ['nullable', 'date', 'before_or_equal:today'],
            'new_patient.phone' => ['nullable', 'string', 'max:30'], 'new_patient.email' => ['nullable', 'email', 'max:190'],
            'confirm_household' => ['boolean'], 'confirm_duplicate' => ['boolean'],
            'type' => ['required', Rule::in(Appointment::TYPES)],
            'source' => ['nullable', Rule::in(Appointment::SOURCES)],
            'date' => ['required', 'date_format:Y-m-d'], 'slot_start' => ['required', 'date_format:H:i'],
            'resource_id' => ['nullable', 'uuid'], 'collection_centre_id' => ['nullable', 'uuid'], 'corporate_client_id' => ['nullable', 'uuid'], 'referrer_id' => ['nullable', 'uuid'],
            'items' => ['nullable', 'array', 'max:100'], 'items.*.type' => ['required', 'in:test,package'], 'items.*.id' => ['required', 'uuid'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'], 'city' => ['nullable', 'string', 'max:100'], 'zone' => ['nullable', 'string', 'max:150'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'visit_charge' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'advance_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'], 'advance_method' => ['nullable', Rule::in(PaymentService::METHODS)], 'advance_reference' => ['nullable', 'string', 'max:80'],
            'override_reason' => ['nullable', 'string', 'min:3', 'max:255'],
        ];
    }
}
