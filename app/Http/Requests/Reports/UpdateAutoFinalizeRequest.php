<?php

namespace App\Http\Requests\Reports;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAutoFinalizeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('branding.manage') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $company = (string) app(CurrentTenant::class)->companyId();

        return [
            // null removes the override (falls back to the next level); the company default is off
            'enabled' => ['present', 'nullable', 'boolean'],
            'branch_id' => ['nullable', 'uuid', Rule::in(app(CurrentTenant::class)->accessibleBranchIds())],
            'department_id' => ['nullable', 'uuid', Rule::exists('departments', 'id')->where('company_id', $company)->whereNull('deleted_at')],
        ];
    }
}
