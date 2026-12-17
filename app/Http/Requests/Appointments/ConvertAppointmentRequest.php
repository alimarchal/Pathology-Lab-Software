<?php

namespace App\Http\Requests\Appointments;

use App\Http\Requests\Lab\LabRequest;
use App\Services\Lab\PaymentService;
use Illuminate\Validation\Rule;

class ConvertAppointmentRequest extends LabRequest
{
    public function rules(): array
    {
        return [
            'priority' => ['nullable', 'in:routine,urgent,stat'], 'collect_now' => ['boolean'], 'coupon_code' => ['nullable', 'string', 'max:40'], 'clinical_notes' => ['nullable', 'string', 'max:2000'],
            'payments' => ['nullable', 'array', 'max:6'],
            'payments.*.method' => ['required', Rule::in(PaymentService::METHODS)], 'payments.*.amount' => ['required', 'numeric', 'gt:0', 'max:99999999'], 'payments.*.reference' => ['nullable', 'string', 'max:80'],
        ];
    }
}
