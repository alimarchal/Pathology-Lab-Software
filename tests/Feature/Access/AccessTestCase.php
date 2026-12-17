<?php

namespace Tests\Feature\Access;

use App\Models\User;
use App\Services\Access\EffectivePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

abstract class AccessTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // React pages are built by the UI wave; the contract (component name + props) is what these tests check.
        config(['inertia.testing.ensure_pages_exist' => false]);
    }

    /** Switch the signed-in user (the session keeps the previous user's password hash, which AuthenticateSession would treat as a password change). */
    protected function signIn(User $user): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $this->app['auth']->shouldUse('web');

        return $this->actingAs($user, 'web');
    }

    /** Fresh permission check outside a request (team bound, no stale Spatie relation cache). */
    protected function allowed(User $user, string $permission): bool
    {
        app(PermissionRegistrar::class)->setPermissionsTeamId($user->company_id);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(EffectivePermissions::class)->flush();
        $user = User::query()->findOrFail($user->id);

        return $user->can($permission);
    }

    /** @return array<string, mixed> JSON body of the "create user" call for the given lab */
    protected function userPayload(array $lab, string $role = 'Receptionist', array $extra = []): array
    {
        static $n = 0;
        $n++;
        $roleId = \DB::table('roles')->where('company_id', $lab['company']->id)->where('name', $role)->value('id');

        return $extra + ['name' => "Staff {$n}", 'email' => "staff{$n}@acc.test", 'role_ids' => [$roleId], 'branch_ids' => [$lab['branch']->id]];
    }

    protected function roleId(array $lab, string $name): string
    {
        return (string) \DB::table('roles')->where('company_id', $lab['company']->id)->where('name', $name)->value('id');
    }
}
