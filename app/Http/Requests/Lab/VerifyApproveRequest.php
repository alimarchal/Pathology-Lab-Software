<?php

namespace App\Http\Requests\Lab;

class VerifyApproveRequest extends LabRequest
{
    public function rules(): array
    {
        return ['result_ids' => ['nullable', 'array', 'max:500'], 'result_ids.*' => ['uuid'], 'order_item_ids' => ['nullable', 'array', 'max:200'], 'order_item_ids.*' => ['uuid'], 'department_id' => ['nullable', 'uuid']];
    }
}
