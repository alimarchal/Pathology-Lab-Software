<?php

namespace App\Http\Requests\Appointments;

use App\Http\Requests\Lab\ReasonRequest;

/** Cancelling can also ask for the advance to be refunded (the refund itself still needs a second person's approval). */
class CancelAppointmentRequest extends ReasonRequest
{
    public function rules(): array
    {
        return parent::rules() + ['refund_advance' => ['nullable', 'boolean']];
    }
}
