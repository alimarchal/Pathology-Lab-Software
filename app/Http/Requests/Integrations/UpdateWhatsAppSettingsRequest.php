<?php

namespace App\Http\Requests\Integrations;

use App\Models\Messaging\WhatsAppSetting;
use App\Services\Messaging\WhatsApp\TemplateCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

class UpdateWhatsAppSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', WhatsAppSetting::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'enabled' => ['required', 'boolean'],
            'default_language' => ['required', 'in:en,ur'],
            'daily_cap' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'phone_number_id' => ['nullable', 'regex:/^\d{5,30}$/', $this->senderIdRule()],
            'templates' => ['nullable', 'array'],
        ];

        foreach (TemplateCatalog::purposes() as $p) {
            $rules["templates.{$p}"] = ['nullable', 'array'];
            // Meta: lower-case letters, digits and underscores only
            $rules["templates.{$p}.name"] = ['nullable', 'regex:/^[a-z0-9_]{1,200}$/'];
            $rules["templates.{$p}.en"] = ['nullable', 'regex:/^[a-z]{2,3}(_[A-Z]{2})?$/'];
            $rules["templates.{$p}.ur"] = ['nullable', 'regex:/^[a-z]{2,3}(_[A-Z]{2})?$/'];
        }

        return $rules;
    }

    /** A tenant can never claim the platform's shared sender nor a number another company already routes inbound messages for. */
    private function senderIdRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }
            $platform = array_filter([(string) config('whatsapp.phone_number_id'), (string) config('reports.whatsapp.phone_number_id')]);
            $mine = (string) WhatsAppSetting::current()->company_id;
            $taken = DB::table('whatsapp_settings')->where('phone_number_id', (string) $value)->where('company_id', '!=', $mine)->exists();
            if (in_array((string) $value, $platform, true) || $taken) {
                $fail('This phone number ID cannot be used for this company.');
            }
        };
    }

    public function messages(): array
    {
        return [
            'templates.*.name.regex' => 'A template name uses only lower-case letters, numbers and underscores (as Meta requires).',
            'templates.*.en.regex' => 'Use the language code Meta shows, for example en, en_US or ur.',
            'templates.*.ur.regex' => 'Use the language code Meta shows, for example en, en_US or ur.',
            'phone_number_id.regex' => 'The phone number ID is a number of 5 to 30 digits (not the phone number itself).',
        ];
    }
}
