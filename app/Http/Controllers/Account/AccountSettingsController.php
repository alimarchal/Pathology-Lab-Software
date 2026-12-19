<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\User;
use App\Services\Access\AccessAudit;
use App\Services\Access\EffectivePermissions;
use App\Services\Account\UserPreferences;
use App\Services\Lab\NotificationInbox;
use App\Support\Fonts\UrduFonts;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "My settings" (/account/settings): everything that belongs to ONE person, separate from the company Settings hub. Language, theme, Urdu font,
 * notification choices (only for events this person may receive), default branch, password, two-factor, active sessions, saved views.
 */
class AccountSettingsController extends Controller
{
    public function __construct(private readonly UserPreferences $prefs, private readonly NotificationInbox $inbox, private readonly CurrentTenant $tenant) {}

    public function show(Request $request): Response|JsonResponse
    {
        $user = $request->user();
        abort_if($user->isPortalUser(), 404);

        $props = [
            'preferences' => $this->prefs->get($user),
            'notifications' => ['events' => $this->inbox->preferences($user), 'channels' => NotificationInbox::CHANNELS],
            'branches' => $this->branches($user),
            'default_branch_id' => $user->default_branch_id,
            'two_factor' => ['enabled' => $user->hasTwoFactorEnabled(), 'pending' => $user->two_factor_secret !== null && ! $user->hasTwoFactorEnabled()],
            'sessions' => $this->sessions($request),
            'urdu_font' => [
                'catalog' => UrduFonts::catalog(), 'sample' => UrduFonts::SAMPLE, 'company' => UrduFonts::company(),
                'mine' => ['choice' => UrduFonts::userChoice($user), 'effective' => UrduFonts::forUser($user)],
            ],
            'password_rules' => ['min_length' => (int) config('access.password.min_length')],
            'can_view_users' => in_array('users.view', app(EffectivePermissions::class)->names($user), true),
        ];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Account/Settings', $props);
    }

    /** The stored personal settings (the browser pulls them once after sign-in). */
    public function preferences(Request $request): JsonResponse
    {
        abort_if($request->user()->isPortalUser(), 404);

        return response()->json(['data' => $this->prefs->get($request->user())]);
    }

    /** Language, theme, sidebar state and saved views (whitelisted and validated). */
    public function update(Request $request): JsonResponse
    {
        abort_if($request->user()->isPortalUser(), 404);

        return response()->json(['data' => $this->prefs->update($request->user(), $request->only(['locale', 'theme', 'print_format', 'sidebar', 'saved_views']))]);
    }

    public function defaultBranch(Request $request, AccessAudit $audit): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_if($user->isPortalUser(), 404);
        $allowed = $this->tenant->accessibleBranchIds($user);
        $data = $request->validate(['branch_id' => ['required', 'uuid', fn ($a, $v, $fail) => in_array($v, $allowed, true) ? null : $fail('You cannot use that branch.')]]);

        if ($user->default_branch_id !== $data['branch_id']) {
            $old = $user->default_branch_id;
            $user->forceFill(['default_branch_id' => $data['branch_id']])->saveQuietly();
            $audit->log('default_branch_changed', $user->getMorphClass(), $user->id, ['branch_id' => $old], ['branch_id' => $data['branch_id']], $user->company_id);
        }

        return $request->expectsJson() ? response()->json(['data' => ['default_branch_id' => $data['branch_id']]]) : back()->with('success', 'Default branch saved.');
    }

    /** Sign out of every other browser and device (this one stays). Needs the current password. */
    public function signOutOthers(Request $request, AccessAudit $audit): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_if($user->isPortalUser(), 404);
        $data = $request->validate(['password' => ['required', 'string']]);

        if (! Hash::check($data['password'], $user->password)) {
            return $request->expectsJson() ? response()->json(['message' => 'The password is incorrect.', 'errors' => ['password' => ['The password is incorrect.']]], 422) : back()->withErrors(['password' => 'The password is incorrect.']);
        }

        $gone = config('session.driver') === 'database'
            ? DB::table('sessions')->where('user_id', $user->getKey())->where('id', '!=', $request->session()->getId())->delete()
            : 0;
        $user->tokens()->delete();
        $audit->log('sessions_revoked', $user->getMorphClass(), $user->id, null, ['count' => $gone], $user->company_id);

        return $request->expectsJson() ? response()->json(['data' => ['signed_out' => $gone]]) : back()->with('success', 'Signed out of your other devices.');
    }

    /** @return list<array{id: string, name: string, code: string}> */
    private function branches(User $user): array
    {
        $ids = $this->tenant->accessibleBranchIds($user);

        return $this->tenant->withoutTenancy(fn () => Branch::query()->whereIn('id', $ids)->orderByDesc('is_main')->orderBy('name')->get(['id', 'name', 'code'])->map->only(['id', 'name', 'code'])->values()->all());
    }

    /** @return array{supported: bool, items: list<array<string, mixed>>} */
    private function sessions(Request $request): array
    {
        if (config('session.driver') !== 'database') {
            return ['supported' => false, 'items' => []];
        }

        $rows = DB::table('sessions')->where('user_id', $request->user()->getKey())->orderByDesc('last_activity')->limit(20)->get(['id', 'ip_address', 'user_agent', 'last_activity']);
        $current = $request->session()->getId();

        return ['supported' => true, 'items' => $rows->map(fn ($r) => [
            'id' => substr(hash('sha256', $r->id), 0, 12), 'current' => $r->id === $current, 'ip' => $r->ip_address,
            'device' => $this->device((string) $r->user_agent), 'last_active' => Carbon::createFromTimestamp((int) $r->last_activity)->toIso8601String(),
        ])->values()->all()];
    }

    private function device(string $ua): string
    {
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge', str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera', str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') => 'Chrome', str_contains($ua, 'Safari/') => 'Safari', default => 'Browser',
        };
        $os = match (true) {
            str_contains($ua, 'Windows') => 'Windows', str_contains($ua, 'Android') => 'Android', str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Mac OS') => 'macOS', str_contains($ua, 'Linux') => 'Linux', default => '',
        };

        return trim($browser.($os !== '' ? " on {$os}" : ''));
    }
}
