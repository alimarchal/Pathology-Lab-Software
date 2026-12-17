<?php

namespace App\Http\Requests\Ai;

use App\Http\Requests\Lab\LabRequest;

class AcceptAiConsentRequest extends LabRequest
{
    public function rules(): array
    {
        return ['accept' => ['required', 'accepted']];
    }
}
