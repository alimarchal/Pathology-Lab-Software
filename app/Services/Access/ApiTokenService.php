<?php

namespace App\Services\Access;

use App\Models\Platform\PersonalAccessToken;
use App\Models\User;
use Carbon\CarbonInterface;

/** Issues Sanctum tokens whose abilities are the user's effective permissions at that moment (never wider than what the user may do). */
class ApiTokenService
{
    public const PASSWORD_CHANGE = 'password:change';

    public function __construct(private readonly EffectivePermissions $effective, private readonly PasswordState $passwordState, private readonly AccessAudit $audit) {}

    /** @return list<string> */
    public function abilitiesFor(User $user): array
    {
        if ($this->passwordState->pending($user) !== null) {
            return [self::PASSWORD_CHANGE];   // a temporary password only unlocks the change-password call
        }

        return [...$this->effective->names($user), $user->isPortalUser() ? 'patient' : 'staff'];
    }

    /**
     * @param  list<string>|null  $requested  narrower ability list; anything the user does not hold is dropped
     * @return array{token: string, model: PersonalAccessToken}
     */
    public function issue(User $user, string $name, ?array $requested = null, ?int $rateLimit = null, ?CarbonInterface $expiresAt = null): array
    {
        $abilities = $this->abilitiesFor($user);

        if ($requested !== null && $abilities !== [self::PASSWORD_CHANGE]) {
            $marker = $user->isPortalUser() ? 'patient' : 'staff';   // account-type marker always stays so the token can reach /me
            $abilities = array_values(array_unique([...array_intersect($abilities, $requested), $marker]));
        }

        $expiresAt ??= now()->addMinutes((int) config('access.api.token_ttl_minutes'));
        $rateLimit = min($rateLimit ?? (int) config('access.api.default_rate_limit'), (int) config('access.api.max_rate_limit'));

        $new = $user->createToken(mb_substr($name, 0, 120), $abilities, $expiresAt);
        $new->accessToken->forceFill(['rate_limit_per_minute' => $rateLimit])->save();

        // keep the newest N tokens per user
        $max = (int) config('access.api.max_tokens_per_user');
        $stale = $user->tokens()->orderByDesc('created_at')->skip($max)->take(1000)->pluck('id');
        if ($stale->isNotEmpty()) {
            $user->tokens()->whereIn('id', $stale)->delete();
        }

        if ($user->company_id !== null) {
            $this->audit->log('api_token_created', 'api_token', $new->accessToken->getKey(), null, ['name' => $name, 'abilities' => count($abilities), 'rate_limit' => $rateLimit], $user->company_id);
        }

        return ['token' => $new->plainTextToken, 'model' => $new->accessToken];
    }

    public function revoke(User $user, string $tokenId): bool
    {
        $token = $user->tokens()->whereKey($tokenId)->first();

        if ($token === null) {
            return false;
        }

        $token->delete();

        if ($user->company_id !== null) {
            $this->audit->log('api_token_revoked', 'api_token', $tokenId, null, ['name' => $token->name], $user->company_id);
        }

        return true;
    }
}
