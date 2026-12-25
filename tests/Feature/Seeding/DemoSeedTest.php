<?php

namespace Tests\Feature\Seeding;

use App\Models\User;
use App\Support\Rbac\PermissionCatalog;
use App\Support\Tenancy\CurrentTenant;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoSeeder;
use Database\Seeders\DemoStaffSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** `migrate:fresh --seed`: a complete demo lab, one working sign-in per role, nothing added twice, nothing of it outside local / testing. */
class DemoSeedTest extends TestCase
{
    use RefreshDatabase;

    /** The seed commits as it does for real (a single test transaction would hold thousands of locks); tearDown has the next test migrate afresh. */
    protected array $connectionsToTransact = [];

    private string $files = '';

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.testing.ensure_pages_exist' => false]);
        // a private folder: the report PDFs of the seed must not land in the real storage nor in the shared Storage::fake() one
        $this->files = sys_get_temp_dir().'/demo-seed-'.getmypid();
        config(['filesystems.disks.phi.root' => $this->files]);
        Storage::forgetDisk('phi');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->files);
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    /** One test for the whole seed: it is the slowest fixture of the suite, so it runs once. */
    public function test_the_seed_fills_the_lab_once_and_every_role_can_sign_in(): void
    {
        RefreshDatabaseState::$migrated = false; // also when the run is cut off
        $this->seed(DatabaseSeeder::class);
        $this->assertFalse(now()->hasTestNow(), 'the real clock is back');
        $this->assertGuest();

        $this->assertLabIsBusy();
        $this->assertBooksBalance();
        $this->assertNothingIsFromTheFuture();
        $this->assertEveryRoleSignsIn();

        $before = $this->rowCounts();
        $this->seed(DatabaseSeeder::class);
        $this->assertSame($before, $this->rowCounts(), 'a second db:seed adds nothing');

        // a seed that was cut off is reported, not continued on top of half the data
        DB::table('settings')->where('key', DemoActivitySeeder::MARKER)->update(['value' => json_encode(['started_at' => 'x'])]);
        $this->assertThrows(fn () => $this->seed(DemoActivitySeeder::class), RuntimeException::class, 'interrupted');
        $this->assertSame($before, $this->rowCounts());
    }

    private function assertLabIsBusy(): void
    {
        $states = fn (string $table) => DB::table($table)->distinct()->pluck('status')->all();

        $this->assertGreaterThanOrEqual(40, DB::table('patients')->count());
        $this->assertGreaterThanOrEqual(80, DB::table('orders')->count());
        $this->assertLessThanOrEqual(130, DB::table('orders')->count());
        $this->assertSame(3, DB::table('orders')->distinct()->count('branch_id'));
        $this->assertEmpty(array_diff(['registered', 'sample_collected', 'in_progress', 'completed', 'cancelled'], $states('orders')), 'orders: '.implode(',', $states('orders')));
        $this->assertEmpty(array_diff(['pending', 'collected', 'received', 'rejected'], $states('samples')));
        $this->assertEmpty(array_diff(['draft', 'entered', 'verified', 'approved'], $states('results')));
        $this->assertEmpty(array_diff(['issued', 'partially_paid', 'paid', 'void'], $states('invoices')));
        $this->assertEmpty(array_diff(['open', 'closed'], $states('cashier_shifts')));
        $this->assertEmpty(array_diff(['draft', 'sent', 'partially_received', 'received'], $states('purchase_orders')));
        $this->assertTrue(DB::table('results')->where('is_critical', true)->whereNull('critical_notified_at')->exists(), 'a critical value still waits for its call');
        $this->assertTrue(DB::table('reports')->where('status', 'final')->whereNull('released_at')->exists(), 'a report is held because the visit is unpaid');
        foreach (['appointments', 'finance_entries', 'qc_runs', 'claims', 'sample_transfers', 'narrative_results', 'referrer_commissions', 'approval_requests', 'daily_branch_stats', 'referrer_portal_notifications'] as $table) {
            $this->assertTrue(DB::table($table)->exists(), "{$table} is empty");
        }

        $signature = DB::table('user_signatures as s')->join('users as u', 'u.id', '=', 's.user_id')->where('u.email', DemoStaffSeeder::email('pathologist'))->first(['s.*']);
        $this->assertTrue($signature->auto_sign_enabled && $signature->consent_user_id === $signature->user_id);
        $this->assertTrue(DB::table('report_signers')->where('stamped', true)->exists());
        $this->assertFalse(DB::table('settings')->where('key', 'reports.digital_signature')->orWhere('key', 'like', 'results.%')->exists(), 'the lab-wide switches keep their defaults');
    }

    private function assertBooksBalance(): void
    {
        $sum = DB::table('accounting_journal_entry_lines')->selectRaw('SUM(debit) AS d, SUM(credit) AS c')->first();
        $this->assertGreaterThan(0, (float) $sum->d);
        $this->assertSame($sum->d, $sum->c);
        $this->assertSame(0, DB::table('invoices as i')->whereRaw("i.status <> 'void' AND i.amount_paid <> COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id AND p.status = 'posted'), 0) - COALESCE((SELECT SUM(r.amount) FROM refunds r JOIN payments p ON p.id = r.payment_id WHERE p.invoice_id = i.id), 0)")->count());
        $this->assertSame(0, DB::table('stock_batches as b')->whereRaw('b.quantity_on_hand <> (SELECT SUM(m.quantity) FROM stock_movements m WHERE m.batch_id = b.id)')->count());
    }

    private function assertNothingIsFromTheFuture(): void
    {
        $now = now()->addMinute()->toDateTimeString();
        foreach (['orders' => 'ordered_at', 'invoices' => 'issued_at', 'payments' => 'received_at', 'reports' => 'generated_at', 'audit_logs' => 'created_at'] as $table => $column) {
            $this->assertFalse(DB::table($table)->where($column, '>', $now)->exists(), "{$table}.{$column}");
        }
        $this->assertSame(0, DB::table('invoices as i')->join('orders as o', 'o.id', '=', 'i.order_id')->whereColumn('i.issued_at', '<', 'o.ordered_at')->count());
        $this->assertGreaterThan(60, DB::table('orders')->selectRaw('(max(ordered_at)::date - min(ordered_at)::date) AS days')->value('days'));
        $old = now()->subDays(60)->toDateTimeString();
        $this->assertTrue(DB::table('audit_logs')->where('created_at', '<', $old)->where('auditable_type', 'order')->exists(), 'the audit trail carries the dates of the work');
    }

    private function assertEveryRoleSignsIn(): void
    {
        $portals = ['Patient', 'Referring Doctor'];
        $staff = ['owner' => 'Owner'] + array_map(fn (array $l) => $l[1], DemoStaffSeeder::LOGINS);
        $this->assertEqualsCanonicalizing(array_values(array_diff(array_keys(PermissionCatalog::defaultRoles()), $portals)), array_values(array_unique($staff)), 'every staff role has a demo login');

        foreach ($staff as $handle => $role) {
            $email = DemoStaffSeeder::email($handle);
            $this->signIn('/login', ['email' => $email], $email);
            app(PermissionRegistrar::class)->setPermissionsTeamId(Auth::user()->company_id);
            $this->assertTrue(User::query()->findOrFail(Auth::id())->hasRole($role), "{$email} is {$role}");
        }
        $this->signIn('/portal/login', ['login' => DemoActivitySeeder::PATIENT_EMAIL], DemoActivitySeeder::PATIENT_EMAIL);
        $this->signIn('/doctor/login', ['login' => DemoActivitySeeder::DOCTOR_EMAIL], DemoActivitySeeder::DOCTOR_EMAIL);

        app(PermissionRegistrar::class)->setPermissionsTeamId(DB::table('companies')->where('slug', 'demo-lab')->value('id'));
        $verifier = User::query()->where('email', DemoStaffSeeder::email('verifier'))->firstOrFail();
        $this->assertTrue($verifier->can('results.verify'));
        $this->assertFalse($verifier->can('results.approve'));
        $this->assertFalse($verifier->can('reports.sign'));
        $this->assertSame(1, $this->asSystem(fn () => User::query()->where('email', DemoStaffSeeder::email('reception2'))->firstOrFail()->branches()->count()), 'the second reception works in the second branch only');

        $this->flushSession();
        Auth::forgetGuards();
        app(CurrentTenant::class)->setBranchId(null);
    }

    /** @param  array<string, string>  $who */
    private function signIn(string $url, array $who, string $email): void
    {
        $this->flushSession();
        Auth::forgetGuards();
        $this->post($url, $who + ['password' => DemoSeeder::OWNER_PASSWORD])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($email, Auth::user()?->email, "{$email} signs in");
        $this->assertNotNull(DB::table('users')->where('email', $email)->value('id'));
    }

    /** @return array<string, int> */
    private function rowCounts(): array
    {
        $counts = [];
        $partitions = '/_(\d{4}|default)$/';
        foreach (DB::select("SELECT table_name AS name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' ORDER BY 1") as $t) {
            if (! preg_match($partitions, $t->name)) {
                $counts[$t->name] = DB::table($t->name)->count();
            }
        }

        return $counts;
    }
}
