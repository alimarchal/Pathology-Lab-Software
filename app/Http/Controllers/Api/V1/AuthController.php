<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\MeResource;
use App\Http\Resources\Api\V1\TokenResource;
use App\Models\Party\PatientPortalAccount;
use App\Models\User;
use App\Services\Access\AccessAudit;
use App\Services\Access\ApiTokenService;
use App\Services\Access\CredentialVerifier;
use App\Services\Access\PasswordState;
use App\Services\Access\TwoFactorService;
use App\Services\AuditLogger;
use App\Services\PatientPortalService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** Token issuing for staff and patient-portal accounts. Tokens carry the user's effective permissions as abilities. */
class AuthController extends Controller
{
    public function __construct(private readonly ApiTokenService $tokens) {}

    public function login(Request $request, CredentialVerifier $verifier, TwoFactorService $twoFactor, PasswordState $state, PatientPortalService $portal, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', 'max:1000'],
            'device_name' => ['nullable', 'string', 'max:120'], 'otp' => ['nullable', 'string', 'max:20'],
        ]);

        $user = $verifier->verify($request, $data['login'], $data['password'], null, 'api');

        if ($user->company_id === null) {
            abort(403, 'Platform accounts cannot use the tenant API.');
        }

        if ($user->isReferrerUser()) {
            abort(403, 'Doctor-portal accounts cannot use the API.');
        }

        if ($user->isPortalUser()) {
            $account = app(CurrentTenant::class)->withoutTenancy(fn () => PatientPortalAccount::query()->where('user_id', $user->getKey())->where('is_active', true)->first());

            if ($account === null) {
                throw ValidationException::withMessages(['login' => __('auth.failed')]);
            }

            if ($portal->temporaryPasswordExpired($account)) {
                throw ValidationException::withMessages(['login' => 'Your temporary password has expired. Ask the lab for a new one.']);
            }
        } elseif ($user->temp_password_expires_at !== null && $user->must_change_password && $user->temp_password_expires_at->isPast()) {
            throw ValidationException::withMessages(['login' => 'The temporary password has expired. Ask an administrator for a new one.']);
        }

        if ($user->hasTwoFactorEnabled() && ! $twoFactor->check($user, (string) ($data['otp'] ?? ''))) {
            throw ValidationException::withMessages(['otp' => 'A valid two-factor code is required.']);
        }

        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        $audit->custom($user->company_id, $user->default_branch_id, 'login', $user->getMorphClass(), $user->id, null, ['api' => true]);

        return $this->issued($user, $data['device_name'] ?? 'api', $state);
    }

    /** Change own password (also the only call a temporary-password token may make). All tokens are revoked and a fresh one is returned. */
    public function password(Request $request, PatientPortalService $portal, PasswordState $state, AccessAudit $audit): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string', fn ($attr, $value, $fail) => Hash::check((string) $value, $user->password) ? null : $fail('The password is incorrect.')],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', Password::defaults()],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        DB::transaction(function () use ($user, $data, $portal, $audit): void {
            if ($user->isPortalUser()) {
                $portal->completePasswordChange(PatientPortalAccount::query()->where('user_id', $user->getKey())->firstOrFail(), $data['password']);
                $user->refresh();
            } else {
                $user->forceFill(['password' => $data['password'], 'must_change_password' => false, 'temp_password_expires_at' => null])->save();
            }

            $user->forceFill(['password_changed_at' => now()])->saveQuietly();
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->getKey())->delete();
            $audit->log('password_changed', $user->getMorphClass(), $user->id, null, ['api' => true], $user->company_id);
        });

        return $this->issued($user->refresh(), $data['device_name'] ?? 'api', $state);
    }

    public function me(Request $request): MeResource
    {
        return new MeResource($request->user());
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    public function tokens(Request $request)
    {
        return TokenResource::collection($request->user()->tokens()->orderByDesc('created_at')->get());
    }

    public function createToken(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user->tokenCan(ApiTokenService::PASSWORD_CHANGE) && count($user->currentAccessToken()->abilities ?? []) === 1, 403, 'Change your temporary password first.');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'abilities' => ['nullable', 'array', 'max:400'], 'abilities.*' => ['string', 'max:80'],
            'rate_limit_per_minute' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('access.api.max_rate_limit')], 'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        // a token can only be narrower than the token that creates it
        $requested = $data['abilities'] ?? null;
        $current = $user->currentAccessToken()?->abilities ?? [];
        $requested = $requested === null ? $current : array_values(array_intersect($requested, $current));

        $issued = $this->tokens->issue($user, $data['name'], $requested, $data['rate_limit_per_minute'] ?? null, isset($data['expires_in_days']) ? now()->addDays($data['expires_in_days']) : null);

        return response()->json(['data' => ['token' => $issued['token'], 'token_type' => 'Bearer', 'token_info' => new TokenResource($issued['model'])]], 201);
    }

    public function revokeToken(Request $request, string $token): JsonResponse
    {
        abort_unless($this->tokens->revoke($request->user(), $token), 404);

        return response()->json(['message' => 'Token revoked.']);
    }

    private function issued(User $user, string $device, PasswordState $state): JsonResponse
    {
        $issued = $this->tokens->issue($user, $device);

        return response()->json(['data' => [
            'token' => $issued['token'], 'token_type' => 'Bearer', 'expires_at' => $issued['model']->expires_at?->toIso8601String(),
            'abilities' => $issued['model']->abilities, 'rate_limit_per_minute' => $issued['model']->rate_limit_per_minute,
            'must_change_password' => $state->pending($user) !== null,
            'user' => new MeResource($user),
        ]], 200);
    }
}
