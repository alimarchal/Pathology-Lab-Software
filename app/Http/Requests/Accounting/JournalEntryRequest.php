<?php

namespace App\Http\Requests\Accounting;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Create (POST) or replace a draft (PUT). `post=true` posts it straight away (needs accounting.journal_post). */
class JournalEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('accounting.journal_create') && (! $this->boolean('post') || $this->user()->can('accounting.journal_post'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $company = app(CurrentTenant::class)->companyId();
        $own = fn (string $table) => Rule::exists($table, 'id')->where('company_id', $company);
        $create = $this->isMethod('POST');

        return [
            'branch_id' => [$create ? 'required' : 'prohibited', 'uuid', $own('branches')],
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'voucher_type' => ['sometimes', 'string', Rule::exists('accounting_voucher_types', 'code')],
            'reference' => ['nullable', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:500'],
            'post' => ['sometimes', 'boolean'],
            'lines' => ['required', 'array', 'min:2', 'max:200'],
            'lines.*.account_id' => ['required', 'uuid', $own('accounting_chart_of_accounts')],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'lines.*.branch_id' => ['nullable', 'uuid', $own('branches')],
            'lines.*.department_id' => ['nullable', 'uuid', $own('departments')],
            'lines.*.party_id' => ['nullable', 'uuid', $own('accounting_parties')],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
        ];
    }
}
