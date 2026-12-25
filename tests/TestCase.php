<?php

namespace Tests;

use App\Actions\CreateCompanyWithDefaults;
use App\Models\Branch;
use App\Models\Catalog\Test;
use App\Models\Catalog\TestParameter;
use App\Models\Company;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Party\Patient;
use App\Models\User;
use App\Support\Database\Engine;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

abstract class TestCase extends BaseTestCase
{
    /** Fixture labs are bare (accounting is opt-in for most suites); a test class sets this to true to get the production onboarding. */
    protected bool $provisionAccounting = false;

    /**
     * Onboard a company the way production does (company + main branch + owner + roles).
     *
     * @return array{company: Company, branch: Branch, owner: User}
     */
    protected function createLab(string $name = 'Alpha Lab'): array
    {
        static $n = 0;
        $n++;

        return app(CreateCompanyWithDefaults::class)->handle(
            ['name' => $name.' '.$n],
            ['owner_name' => "Owner {$n}", 'owner_email' => "owner{$n}@lab{$n}.test", 'owner_password' => 'secret-password'],
            provisionAccounting: $this->provisionAccounting,
        );
    }

    /** Run test setup/assertions as one company (tenancy is fail-closed: nothing is visible or writable without a tenant). */
    protected function inLab(array $lab, Closure $callback, ?Branch $branch = null): mixed
    {
        return app(CurrentTenant::class)->runAs($lab['company']->id, ($branch ?? $lab['branch'])->id, $callback);
    }

    /** Raw insert with a fresh UUID v7 primary key (the DB has no id default); returns the new id. Pivot tables have no id column. */
    protected function ins(string $table, array $row): string
    {
        if (in_array($table, ['model_has_roles', 'model_has_permissions', 'role_has_permissions', 'branch_user'], true)) {
            DB::table($table)->insert($row);

            return '';
        }

        $id = $row['id'] ?? Str::uuid7()->toString();
        DB::table($table)->insert(['id' => $id] + $row);

        return $id;
    }

    /** For tests of PostgreSQL's own machinery (partitions, catalogs, plans, DISABLE TRIGGER); everything else runs on both engines. */
    protected function needsPostgres(): void
    {
        if (Engine::isMariaDb()) {
            $this->markTestSkipped('About PostgreSQL itself.');
        }
    }

    /** Empties every table that belongs to a company, directly or through others: for tests that commit so a second process can see their data. */
    protected function wipeCommittedData(): void
    {
        if (! Engine::isMariaDb()) {
            DB::statement('TRUNCATE companies RESTART IDENTITY CASCADE');

            return;
        }
        $children = collect(DB::select('SELECT DISTINCT referenced_table_name AS parent, table_name AS child FROM information_schema.referential_constraints WHERE constraint_schema = database()'))->groupBy('parent');
        $tables = ['companies'];
        for ($i = 0; $i < count($tables); $i++) {
            $tables = array_values(array_unique([...$tables, ...($children[$tables[$i]] ?? collect())->pluck('child')]));
        }
        DB::statement('SET foreign_key_checks = 0');
        foreach ($tables as $table) {
            DB::statement("TRUNCATE TABLE `{$table}`");
        }
        DB::statement('SET foreign_key_checks = 1');
    }

    /** Explicit system-level access across all companies (fixtures only). */
    protected function asSystem(Closure $callback): mixed
    {
        return app(CurrentTenant::class)->withoutTenancy($callback);
    }

    /** A staff member of the lab with one of the default roles and access to the given branch. */
    protected function staff(array $lab, string $role, ?Branch $branch = null): User
    {
        $branch ??= $lab['branch'];
        $user = $this->asSystem(fn () => User::factory()->forCompany($lab['company'], $branch)->create());

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($lab['company']->id);
        $user->assignRole($role);
        $registrar->setPermissionsTeamId(null);
        $user->unsetRelation('roles')->unsetRelation('permissions');

        return $user;
    }

    /** An order line (test ordered for a patient) inside a lab, built as the system so no user/branch context is needed. */
    protected function makeOrderItem(array $lab, ?Patient $patient = null, ?Test $test = null, ?Order $order = null): OrderItem
    {
        return $this->asSystem(function () use ($lab, $patient, $test, $order) {
            $order ??= Order::factory()->forBranch($lab['branch'])->create($patient ? ['patient_id' => $patient->id] : []);

            return OrderItem::factory()->state(['company_id' => $lab['company']->id, 'order_id' => $order->id] + ($test ? ['test_id' => $test->id] : []))->create();
        });
    }

    protected function makeParameter(array $lab, ?Test $test = null, array $attrs = []): TestParameter
    {
        return $this->asSystem(fn () => TestParameter::factory()->state(['company_id' => $lab['company']->id] + ($test ? ['test_id' => $test->id] : []))->create($attrs));
    }
}
