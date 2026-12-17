<?php

namespace App\Http\Requests\Access;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('users.update') === true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('email')) {
            $this->merge(['email' => mb_strtolower(trim((string) $this->input('email')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'email' => ['sometimes', 'required', 'string', 'email:rfc', 'max:190', Rule::unique('users', 'email')->ignore((string) $this->route('user'))],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'default_branch_id' => ['sometimes', 'nullable', 'uuid'],
            'discount_limit_percent' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            'cash_shift_rule' => ['sometimes', Rule::in(['none', 'optional', 'required'])],
        ];
    }
}
