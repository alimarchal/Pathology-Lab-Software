<?php

namespace App\Http\Requests\Lab;

use App\Models\Party\Household;
use Illuminate\Validation\Rule;

class PatientRequest extends LabRequest
{
    public function rules(): array
    {
        $update = $this->isMethod('PUT') || $this->isMethod('PATCH');
        $req = $update ? 'sometimes' : 'required';

        return [
            'name' => [$req, 'string', 'min:2', 'max:150'],
            'sex' => [$req, 'in:male,female,other'],
            'dob' => ['nullable', 'date', 'before_or_equal:today', 'after:1900-01-01'],
            'age_years' => ['nullable', 'integer', 'between:0,130'], 'age_months' => ['nullable', 'integer', 'between:0,11'], 'age_days' => ['nullable', 'integer', 'between:0,31'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s()]{7,30}$/'],
            'cnic' => ['nullable', 'string', 'max:20', 'regex:/^[0-9\-]{13,15}$/'],
            'email' => ['nullable', 'email', 'max:190'], 'address' => ['nullable', 'string', 'max:500'], 'city' => ['nullable', 'string', 'max:100'],
            'guardian_name' => ['nullable', 'string', 'max:150'], 'blood_group' => ['nullable', 'in:A+,A-,B+,B-,AB+,AB-,O+,O-'],
            'is_vip' => ['boolean'], 'is_infectious_risk' => ['boolean'], 'is_pregnant' => ['boolean'], 'is_difficult_draw' => ['boolean'],
            'alert_note' => ['nullable', 'string', 'max:255'],
            'referrer_report_access' => ['sometimes', 'in:inherit,allow,deny'],
            'confirm_duplicate' => ['boolean'],
            'household_id' => ['nullable', 'uuid'], 'household_relation' => ['nullable', Rule::in(Household::RELATIONS)], 'is_guardian' => ['boolean'],
        ];
    }

    public function after(): array
    {
        return [fn ($v) => ! $this->isMethod('POST') || $this->filled('dob') || $this->filled('age_years') || $this->filled('age_months') || $this->filled('age_days')
            ? null : $v->errors()->add('dob', 'Enter the date of birth or the age.')];
    }
}
