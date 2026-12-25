<?php

namespace Tests\Feature\Security;

use App\Models\Billing\Invoice;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Inventory\Supplier;
use App\Models\Order\Order;
use App\Models\Order\Sample;
use App\Models\Party\Patient;
use App\Models\Platform\NotificationLog;
use App\Models\Platform\Setting;
use App\Models\Rbac\Role;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Database\Engine;
use App\Support\Tenancy\CurrentTenant;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AuditAndSchemaHardeningTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->createLab('Lab A');
        $this->b = $this->createLab('Lab B');
    }

    private function assertDbRejects(Closure $statement, string $contains): void
    {
        try {
            DB::transaction($statement); // savepoint, so the outer test transaction survives
        } catch (QueryException $e) {
            $words = Engine::isMariaDb() ? ['null value' => 'cannot be null', 'value too long' => 'too long'] : [];
            $this->assertStringContainsStringIgnoringCase($words[$contains] ?? $contains, $e->getMessage());

            return;
        }

        $this->fail("Expected PostgreSQL to reject the statement ({$contains}).");
    }

    // ---- M1: actor FKs are composite -------------------------------------------------------------------------

    public function test_actor_columns_cannot_point_at_a_user_of_another_company(): void
    {
        $foreignUser = $this->b['owner'];

        $this->assertDbRejects(fn () => $this->ins('patients', [
            'company_id' => $this->a['company']->id,
            'registered_branch_id' => $this->a['branch']->id, 'mrn' => 'MRN-X', 'name' => 'X', 'sex' => 'male', 'dob' => '1990-01-01',
            'created_by' => $foreignUser->id,
        ]), 'patients_created_by_user_fk');

        $this->assertDbRejects(fn () => $this->ins('audit_logs', [
            'company_id' => $this->a['company']->id, 'user_id' => $foreignUser->id,
            'event' => 'custom', 'auditable_type' => 'x', 'auditable_id' => (string) Str::uuid7(),
        ]), 'audit_logs_user_id_user_fk');

        // own company's user and NULL are fine
        $this->ins('audit_logs', ['company_id' => $this->a['company']->id, 'user_id' => $this->a['owner']->id, 'event' => 'custom', 'auditable_type' => 'x', 'auditable_id' => (string) Str::uuid7()]);
        $this->ins('audit_logs', ['company_id' => $this->a['company']->id, 'user_id' => null, 'event' => 'custom', 'auditable_type' => 'x', 'auditable_id' => (string) Str::uuid7()]);
        $this->addToAssertionCount(1);
    }

    public function test_no_plain_user_foreign_keys_remain_on_tenant_tables(): void
    {
        $this->needsPostgres();
        $plain = DB::select(<<<'SQL'
            SELECT conrelid::regclass::text AS tbl, conname
            FROM pg_constraint
            WHERE contype = 'f' AND confrelid = 'users'::regclass AND array_length(conkey, 1) = 1
              AND conrelid::regclass::text NOT IN ('audit_logs') AND conrelid::regclass::text NOT LIKE 'audit_logs_%'
        SQL);

        $this->assertSame([], $plain, 'single-column FKs to users: '.json_encode($plain));
    }

    // ---- M2: spatie tables -----------------------------------------------------------------------------------

    public function test_spatie_tables_are_pinned_to_the_company(): void
    {
        $this->assertDbRejects(fn () => $this->ins('roles', ['name' => 'Ghost', 'guard_name' => 'web', 'company_id' => null]), 'null value');
        $this->assertDbRejects(fn () => $this->ins('roles', ['name' => 'Ghost', 'guard_name' => 'web', 'company_id' => (string) Str::uuid7()]), 'roles_company_id_foreign');

        $roleOfB = Role::query()->where('company_id', $this->b['company']->id)->first();

        // user of A + role of B (team A)
        $this->assertDbRejects(fn () => $this->ins('model_has_roles', [
            'role_id' => $roleOfB->id, 'model_type' => User::class, 'model_id' => $this->a['owner']->id, 'company_id' => $this->a['company']->id,
        ]), 'model_has_roles_role_company_fk');

        // user of A assigned under team B
        $roleOfA = Role::query()->where('company_id', $this->a['company']->id)->first();
        $this->assertDbRejects(fn () => $this->ins('model_has_roles', [
            'role_id' => $roleOfB->id, 'model_type' => User::class, 'model_id' => $this->a['owner']->id, 'company_id' => $this->b['company']->id,
        ]), 'model_has_roles_user_fk');

        // not a user
        $this->assertDbRejects(fn () => $this->ins('model_has_roles', [
            'role_id' => $roleOfA->id, 'model_type' => 'App\\Models\\Branch', 'model_id' => $this->a['branch']->id, 'company_id' => $this->a['company']->id,
        ]), 'model_has_roles_model_type_chk');

        $permissionId = DB::table('permissions')->value('id');
        $this->assertDbRejects(fn () => $this->ins('model_has_permissions', [
            'permission_id' => $permissionId, 'model_type' => User::class, 'model_id' => $this->a['owner']->id, 'company_id' => $this->b['company']->id,
        ]), 'model_has_permissions_user_fk');

        // platform admins (company NULL) can never hold tenant roles
        $admin = User::factory()->create();
        $this->assertDbRejects(fn () => $this->ins('model_has_roles', [
            'role_id' => $roleOfA->id, 'model_type' => User::class, 'model_id' => $admin->id, 'company_id' => $this->a['company']->id,
        ]), 'model_has_roles_user_fk');
    }

    // ---- M3 / M4: audit coverage and PHI masking --------------------------------------------------------------

    public function test_newly_audited_models_and_rbac_changes_are_logged(): void
    {
        $this->actingAs($this->a['owner']);
        $tenant = app(CurrentTenant::class);
        $tenant->setBranchId($this->a['branch']->id);

        $branch = Branch::create(['code' => 'NORTH', 'name' => 'North']);
        $supplier = Supplier::create(['code' => 'ACME', 'name' => 'ACME', 'phone' => '0300-1234567']);
        $setting = Setting::create(['group' => 'sms', 'key' => 'api_key', 'value' => ['secret' => 'abc']]);
        $this->a['company']->update(['phone' => '021-111']);

        $count = fn (string $type, string $event) => DB::table('audit_logs')->where('company_id', $this->a['company']->id)->where('auditable_type', $type)->where('event', $event)->count();
        $this->assertSame(2, $count(Branch::class, 'created'));
        $this->assertSame(1, $count(Supplier::class, 'created'));
        $this->assertSame(1, $count(Setting::class, 'created'));
        $this->assertSame(1, $count(Company::class, 'updated'));

        // masked columns
        $row = DB::table('audit_logs')->where('auditable_type', Supplier::class)->where('auditable_id', $supplier->id)->first();
        $this->assertSame('[masked]', json_decode($row->new_values, true)['phone']);
        $row = DB::table('audit_logs')->where('auditable_type', Setting::class)->where('auditable_id', $setting->id)->first();
        $this->assertSame('[masked]', json_decode($row->new_values, true)['value']);

        // role assignment is audited
        $staff = $this->staff($this->a, 'Receptionist');
        $assigned = DB::table('audit_logs')->where('event', 'role_assigned')->where('auditable_id', $staff->id)->first();
        $this->assertSame(['roles' => ['Receptionist']], json_decode($assigned->new_values, true));

        app(PermissionRegistrar::class)->setPermissionsTeamId($this->a['company']->id);
        $staff->removeRole('Receptionist');
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'role_revoked')->where('auditable_id', $staff->id)->count());
        $this->assertNotNull($branch->id);
    }

    public function test_patient_phi_and_passwords_never_reach_the_audit_json(): void
    {
        $this->actingAs($this->a['owner']);
        $patient = Patient::create([
            'registered_branch_id' => $this->a['branch']->id, 'mrn' => 'MRN-PHI', 'name' => 'Ayesha', 'sex' => 'female', 'dob' => '1985-03-04',
            'cnic' => '35202-1234567-1', 'phone' => '03001234567', 'email' => 'ayesha@example.test', 'address' => '12 Mall Road',
        ]);
        $patient->update(['phone' => '03007654321']);

        $json = DB::table('audit_logs')->where('auditable_type', Patient::class)->where('auditable_id', $patient->id)->pluck('new_values', 'event')->implode('');
        foreach (['35202-1234567-1', '03001234567', '03007654321', 'ayesha@example.test', '1985-03-04', 'Mall Road'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertStringContainsString('Ayesha', $json); // name stays: it identifies the record

        $this->a['owner']->update(['password' => 'brand-new-password']);
        $userLog = DB::table('audit_logs')->where('auditable_type', User::class)->where('event', 'updated')->where('auditable_id', $this->a['owner']->id)->first();
        $this->assertSame(['password' => '[masked]'], json_decode($userLog->new_values, true));
        $this->assertStringNotContainsString('brand-new-password', $userLog->new_values.$userLog->old_values);
    }

    public function test_notification_body_is_truncated(): void
    {
        $this->actingAs($this->a['owner']);
        $log = NotificationLog::create(['channel' => 'sms', 'recipient' => '0300', 'body' => str_repeat('Your HIV result is positive. ', 60), 'branch_id' => null]);

        $this->assertLessThanOrEqual(203, mb_strlen($log->fresh()->body));
        $this->assertDbRejects(fn () => $this->ins('notification_logs', [
            'company_id' => $this->a['company']->id, 'channel' => 'sms', 'recipient' => 'x', 'body' => str_repeat('x', 501),
        ]), 'value too long');
    }

    public function test_viewed_helper_records_phi_access(): void
    {
        $patient = $this->asSystem(fn () => Patient::factory()->forBranch($this->a['branch'])->create());
        $this->actingAs($this->a['owner']);

        app(AuditLogger::class)->viewed($patient, ['via' => 'show']);

        $row = DB::table('audit_logs')->where('event', 'viewed')->where('auditable_id', $patient->id)->first();
        $this->assertSame($this->a['owner']->id, $row->user_id);
        $this->assertSame(['via' => 'show'], json_decode($row->new_values, true));
    }

    // ---- M5: immutability -------------------------------------------------------------------------------------

    public function test_audit_logs_reject_update_and_delete_but_partitions_can_still_be_maintained(): void
    {
        $id = $this->ins('audit_logs', ['company_id' => $this->a['company']->id, 'event' => 'custom', 'auditable_type' => 'x', 'auditable_id' => (string) Str::uuid7()]);

        $this->assertDbRejects(fn () => DB::table('audit_logs')->where('id', $id)->update(['event' => 'deleted']), 'append-only');
        $this->assertDbRejects(fn () => DB::table('audit_logs')->where('id', $id)->delete(), 'append-only');
        $this->assertDbRejects(fn () => DB::table('audit_logs')->update(['user_agent' => 'x']), 'append-only');

        if (Engine::isMariaDb()) {
            return; // no partitions there
        }

        // Retention workflow: detach an old partition (DDL, no row trigger) and drop it
        DB::statement("CREATE TABLE audit_logs_2099 PARTITION OF audit_logs FOR VALUES FROM ('2099-01-01+00') TO ('2100-01-01+00')");
        $this->ins('audit_logs', ['created_at' => '2099-06-01+00', 'company_id' => $this->a['company']->id, 'event' => 'custom', 'auditable_type' => 'x', 'auditable_id' => (string) Str::uuid7()]);
        DB::statement('ALTER TABLE audit_logs DETACH PARTITION audit_logs_2099');
        DB::statement('DROP TABLE audit_logs_2099');
        $this->assertSame(1, DB::table('audit_logs')->where('id', $id)->count());
    }

    // ---- L2: workflow columns are guarded; transitions go through methods -----------------------------------

    public function test_status_and_approval_columns_cannot_be_mass_assigned(): void
    {
        $sample = new Sample(['barcode' => 'S1', 'status' => 'received', 'received_by' => 1, 'received_at' => now()]);
        $this->assertNull($sample->status);
        $this->assertNull($sample->received_by);

        $invoice = new Invoice(['status' => 'paid', 'amount_paid' => 100, 'voided_by' => 1]);
        $this->assertNull($invoice->status);
        $this->assertNull($invoice->amount_paid);

        $company = new Company(['name' => 'X', 'is_active' => false, 'id' => 5]);
        $this->assertNull($company->is_active);
        $this->assertNull($company->id);
    }

    public function test_sample_transitions_are_ordered_and_stamped(): void
    {
        $sample = $this->asSystem(function () {
            $order = Order::factory()->forBranch($this->a['branch'])->create();

            return Sample::factory()->create(['company_id' => $this->a['company']->id, 'branch_id' => $this->a['branch']->id, 'order_id' => $order->id])->fresh();
        });
        $this->assertSame('pending', $sample->status);

        $this->actingAs($this->a['owner']);
        app(CurrentTenant::class)->setBranchId($this->a['branch']->id);

        $sample->markCollected($this->a['owner']);
        $sample->markReceived($this->a['owner']);
        $this->assertSame('received', $sample->fresh()->status);
        $this->assertSame($this->a['owner']->id, $sample->fresh()->received_by);

        $this->expectException(InvalidArgumentException::class);
        $sample->markCollected($this->a['owner']); // cannot go back
    }
}
