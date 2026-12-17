<?php

namespace App\Http\Requests\Ai;

use App\Http\Requests\Lab\LabRequest;
use App\Models\Lab\Department;
use Illuminate\Validation\Rule;

/** Minimal by design: five simple fields; everything technical sits under `advanced`. */
class UpdateAiSettingsRequest extends LabRequest
{
    public function rules(): array
    {
        $providers = array_keys((array) config('ai.providers'));

        return [
            'enabled' => ['sometimes', 'boolean'],
            'use_recommended_models' => ['sometimes', 'boolean'],
            'language' => ['sometimes', Rule::in(['both', 'en', 'ur'])],
            'monthly_budget_usd' => ['sometimes', 'nullable', 'numeric', 'min:1', 'max:100000'],
            'advanced' => ['sometimes', 'array'],
            'advanced.providers' => ['sometimes', 'array', 'max:3'],
            'advanced.providers.*.provider' => ['required', Rule::in($providers)],
            'advanced.providers.*.model' => ['nullable', 'string', 'max:120'],
            'advanced.ensemble_size' => ['sometimes', 'integer', 'min:1', 'max:'.(int) config('ai.max_ensemble_size', 3)],
            'advanced.rate_per_hour' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'advanced.allowed_departments' => ['sometimes', 'nullable', 'array', 'max:100'],
            'advanced.allowed_departments.*' => ['bail', 'uuid', fn ($attr, $value, $fail) => Department::query()->whereKey($value)->exists() ?: $fail('Unknown department.')],
            'advanced.auto_on_entered' => ['sometimes', 'boolean'],
            'advanced.keys' => ['sometimes', 'array'],
            'advanced.keys.*' => ['string', 'min:8', 'max:500'],
            'advanced.clear_keys' => ['sometimes', 'array'],
            'advanced.clear_keys.*' => [Rule::in($providers)],
            'advanced.custom' => ['sometimes', 'array'],
            'advanced.custom.base_url' => ['nullable', 'url:https', 'max:300'],
            'advanced.custom.model' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($v): void {
            foreach (array_keys((array) $this->input('advanced.keys', [])) as $provider) {
                if (! array_key_exists($provider, (array) config('ai.providers'))) {
                    $v->errors()->add('advanced.keys', 'Unknown provider.');
                }
            }
        });
    }
}
