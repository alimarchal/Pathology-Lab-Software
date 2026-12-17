<?php

namespace App\Http\Requests\Lab;

use Illuminate\Foundation\Http\FormRequest;

/** Authorization lives in policies / `permission:` middleware on the route; requests only validate shape. */
abstract class LabRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }
}
