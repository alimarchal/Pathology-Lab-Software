<?php

namespace Tests\Feature\Actions;

use App\Actions\CreateCompanyWithDefaults;
use App\Models\Company;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Onboarding is one transaction: a failure on the last steps must leave nothing behind. */
class CreateCompanyRollbackTest extends TestCase
{
    use RefreshDatabase;

    private function counts(): array
    {
        return app(CurrentTenant::class)->withoutTenancy(fn () => [
            'companies' => DB::table('companies')->count(),
            'branches' => DB::table('branches')->count(),
            'users' => DB::table('users')->count(),
            'branch_user' => DB::table('branch_user')->count(),
            'roles' => DB::table('roles')->count(),
            'model_has_roles' => DB::table('model_has_roles')->count(),
        ]);
    }

    public function test_duplicate_owner_email_rolls_back_company_and_branch(): void
    {
        $existing = $this->createLab('Existing Lab');
        $before = $this->counts();

        try {
            // company + main branch are inserted first; the owner insert then violates users.email uniqueness
            app(CreateCompanyWithDefaults::class)->handle(
                ['name' => 'Doomed Lab'],
                ['owner_name' => 'Dup', 'owner_email' => $existing['owner']->email, 'owner_password' => 'secret-password'],
            );
            $this->fail('Expected a unique violation');
        } catch (QueryException $e) {
            $this->assertStringContainsString('unique', strtolower($e->getMessage()));
        }

        $this->assertSame($before, $this->counts(), 'a failed onboarding must not leave partial rows');
        $this->assertFalse(Company::withoutGlobalScopes()->where('name', 'Doomed Lab')->exists());
        $this->assertSame(0, DB::transactionLevel() - 1, 'the failed action must not leave a dangling transaction (only the RefreshDatabase wrapper remains)');
    }

    public function test_failure_in_the_last_step_rolls_back_everything_including_the_owner(): void
    {
        $before = $this->counts();

        $lab = null;
        try {
            // Fail while the Owner role is saved: company, branch and owner user were already written by then.
            Role::saved(function ($role) {
                if ($role->name === 'Owner') {
                    throw new \RuntimeException('simulated failure while provisioning roles');
                }
            });
            $lab = app(CreateCompanyWithDefaults::class)->handle(
                ['name' => 'Half Lab'],
                ['owner_name' => 'Half', 'owner_email' => 'half@lab.test', 'owner_password' => 'secret-password'],
            );
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('simulated failure', $e->getMessage());
        } finally {
            Role::flushEventListeners();
        }

        $this->assertNull($lab);
        $this->assertSame($before, $this->counts());
        $this->assertFalse(User::withoutGlobalScopes()->where('email', 'half@lab.test')->exists());
    }

    public function test_the_happy_path_creates_everything_atomically(): void
    {
        $before = $this->counts();
        $lab = $this->createLab('Happy Lab');
        $after = $this->counts();

        $this->assertSame($before['companies'] + 1, $after['companies']);
        $this->assertSame($before['branches'] + 1, $after['branches']);
        $this->assertSame($before['users'] + 1, $after['users']);
        $this->assertSame($before['branch_user'] + 1, $after['branch_user']);
        $this->assertGreaterThan($before['roles'], $after['roles']);
        $this->assertSame($before['model_has_roles'] + 1, $after['model_has_roles']);
        $this->assertTrue($lab['branch']->is_main);
    }
}
