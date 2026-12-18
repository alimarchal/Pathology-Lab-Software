<?php

namespace App\Http\Requests\Analyzer;

use App\Models\Inventory\Instrument;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class CreateFromLibraryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', Instrument::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $company = (string) app(CurrentTenant::class)->companyId();

        return [
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9_.\/-]+$/', Rule::unique('instruments', 'code')->where('company_id', $company)->whereNull('deleted_at')],
            'name' => ['required', 'string', 'max:150'],
            'branch_id' => ['required', 'uuid', Rule::exists('branches', 'id')->where('company_id', $company)],
            'department_id' => ['nullable', 'uuid', Rule::exists('departments', 'id')->where('company_id', $company)->whereNull('deleted_at')],
            // what the machine sends: the catalog's own units (default) or SI (mmol/L, umol/L, g/L); SI is converted with the unit_conversions table
            'unit_system' => ['nullable', 'in:catalog,si'],
            'serial_no' => ['nullable', 'string', 'max:80'],
            // a single IPv4/IPv6 address or CIDR list: the listener refuses everything else
            'machine_ip' => ['nullable', 'string', 'max:255', 'regex:/^[0-9a-fA-F:.\/,;\s]*$/'],
        ];
    }
}
