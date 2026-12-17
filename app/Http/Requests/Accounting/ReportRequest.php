<?php

namespace App\Http\Requests\Accounting;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('accounting.reports');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $company = app(CurrentTenant::class)->companyId();
        $own = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $company);

        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'as_of' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'string', fn ($a, $v, $fail) => $v === 'all' || Str::isUuid((string) $v) || $fail('The branch must be a branch id or "all".')],
            'department_id' => ['nullable', 'uuid', $own('departments')],
            'account_id' => ['nullable', 'uuid', $own('accounting_chart_of_accounts')],
            'account_ids' => ['nullable', 'array', 'max:100'],
            'account_ids.*' => ['uuid', $own('accounting_chart_of_accounts')],
            'party_id' => ['nullable', 'uuid', $own('accounting_parties')],
            'compare' => ['nullable', 'boolean'],
            'detail' => ['nullable', 'boolean'],
            'include_zero' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
            'per_account' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ];
    }
}
