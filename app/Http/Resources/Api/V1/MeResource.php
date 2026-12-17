<?php

namespace App\Http\Resources\Api\V1;

use App\Models\User;
use App\Services\Access\EffectivePermissions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class MeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'email' => $this->email, 'account_type' => $this->account_type,
            'company_id' => $this->company_id, 'default_branch_id' => $this->default_branch_id,
            'discount_limit_percent' => $this->discount_limit_percent, 'cash_shift_rule' => $this->cash_shift_rule,
            'two_factor_enabled' => $this->hasTwoFactorEnabled(),
            'permissions' => app(EffectivePermissions::class)->names($this->resource),
            'token' => $this->when($this->currentAccessToken() !== null, fn () => ['id' => $this->currentAccessToken()?->getKey(), 'abilities' => $this->currentAccessToken()?->abilities, 'expires_at' => $this->currentAccessToken()?->expires_at?->toIso8601String()]),
        ];
    }
}
