<?php

namespace App\Http\Requests\Integrations;

use App\Models\Messaging\WhatsAppMessage;
use Illuminate\Foundation\Http\FormRequest;

/** Free-form reply (text) or a released report PDF as a document, inside the 24 h window. */
class SendMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('send', WhatsAppMessage::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'to' => ['required', 'string', 'max:30'],
            'type' => ['required', 'in:text,report_pdf'],
            'text' => ['required_if:type,text', 'nullable', 'string', 'max:4000'],
            'report_id' => ['required_if:type,report_pdf', 'nullable', 'uuid'],
            'caption' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
