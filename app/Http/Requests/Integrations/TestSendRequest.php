<?php

namespace App\Http\Requests\Integrations;

use App\Models\Messaging\WhatsAppSetting;
use Illuminate\Foundation\Http\FormRequest;

class TestSendRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('test', WhatsAppSetting::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'to' => ['required', 'string', 'max:30'],
            'purpose' => ['required', 'in:report_ready,appointment_confirmation,appointment_reminder,payment_receipt,due_balance,portal_login'],
            'locale' => ['nullable', 'in:en,ur'],
        ];
    }
}
