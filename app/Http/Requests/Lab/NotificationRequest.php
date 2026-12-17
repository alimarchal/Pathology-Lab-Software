<?php

namespace App\Http\Requests\Lab;

class NotificationRequest extends LabRequest
{
    public function rules(): array
    {
        return ['ids' => ['nullable', 'array', 'max:100'], 'ids.*' => ['uuid'], 'preferences' => ['nullable', 'array'], 'preferences.*' => ['array'], 'preferences.*.*' => ['boolean']];
    }
}
