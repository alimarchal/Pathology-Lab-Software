<?php

namespace App\Http\Requests\Integrations;

use App\Models\Messaging\WhatsAppSetting;
use Illuminate\Foundation\Http\FormRequest;

/** company default + optional overrides per branch / per department (a null entry removes the override). */
class UpdateAutoSendRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', WhatsAppSetting::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['company' => ['required', 'array'], 'company.mode' => ['required', 'in:off,on_release,on_release_if_paid'], 'company.content' => ['required', 'in:pdf,link'], 'company.copy_referrer' => ['nullable', 'boolean'],
            'branches' => ['nullable', 'array'], 'branches.*' => ['nullable', 'array'], 'branches.*.mode' => ['required_with:branches.*', 'in:off,on_release,on_release_if_paid'], 'branches.*.content' => ['required_with:branches.*', 'in:pdf,link'], 'branches.*.copy_referrer' => ['nullable', 'boolean'],
            'departments' => ['nullable', 'array'], 'departments.*' => ['nullable', 'array'], 'departments.*.mode' => ['required_with:departments.*', 'in:off,on_release,on_release_if_paid'], 'departments.*.content' => ['required_with:departments.*', 'in:pdf,link'], 'departments.*.copy_referrer' => ['nullable', 'boolean'],
        ];
    }
}
