<?php

namespace App\Http\Requests\Appointments;

use App\Http\Requests\Lab\LabRequest;

class ResourceRequest extends LabRequest
{
    public function rules(): array
    {
        $req = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'kind' => [$req, 'in:modality,room,route'], 'code' => [$req, 'string', 'max:30', 'regex:/^[A-Za-z0-9._-]+$/'], 'name' => [$req, 'string', 'min:2', 'max:150'],
            'modality' => ['nullable', 'in:ultrasound,xray,ecg,echo,doppler,ct,mri,other'],
            'capacity_per_slot' => ['sometimes', 'integer', 'between:1,500'], 'daily_capacity' => ['nullable', 'integer', 'between:1,5000'],
            'zone_areas' => ['nullable', 'string', 'max:1000'], 'zone_charge' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'user_id' => ['nullable', 'uuid'], 'sort_order' => ['nullable', 'integer', 'between:0,9999'], 'is_active' => ['boolean'],
        ];
    }
}
