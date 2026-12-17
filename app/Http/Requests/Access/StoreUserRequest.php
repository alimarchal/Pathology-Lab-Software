<?php

namespace App\Http\Requests\Access;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('users.create') === true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['email' => mb_strtolower(trim((string) $this->input('email')))]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $company = app(CurrentTenant::class)->companyId();

        return [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'string', 'email:rfc', 'max:190', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', 'max:30'],
            'role_ids' => ['required', 'array', 'min:1', 'max:10'],
            'role_ids.*' => ['uuid', 'distinct'],
            'branch_ids' => ['required', 'array', 'min:1', 'max:200'],
            'branch_ids.*' => ['uuid', 'distinct', Rule::exists('branches', 'id')->where('company_id', $company)->whereNull('deleted_at')],
            'default_branch_id' => ['nullable', 'uuid'],
            'discount_limit_percent' => ['nullable', 'numeric', 'between:0,100'],
            'cash_shift_rule' => ['nullable', Rule::in(['none', 'optional', 'required'])],
        ];
    }
}
