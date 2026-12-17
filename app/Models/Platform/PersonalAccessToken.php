<?php

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * Sanctum token with a UUID v7 key and a per-token rate limit (the company is its user's; deliberately not a tenant-scoped table, the token is resolved before any tenant exists). The plain token is "{uuid}|{secret}"; only
 * sha256(secret) is stored. `tokenable` is eager-loaded so the guard never lazy-loads (lazy loading is forbidden outside production).
 */
class PersonalAccessToken extends SanctumToken
{
    use HasUuids;

    protected $table = 'personal_access_tokens';

    protected $with = ['tokenable'];

    protected $fillable = ['name', 'token', 'abilities', 'expires_at'];

    protected function casts(): array
    {
        return [
            'abilities' => 'json',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'rate_limit_per_minute' => 'integer',
        ];
    }
}
