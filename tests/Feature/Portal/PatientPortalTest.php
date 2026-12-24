<?php

namespace Tests\Feature\Portal;

use App\Models\Billing\Invoice;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Models\Party\PatientPortalAccount;
use App\Models\Result\Report;
use App\Models\Result\ReportAccessToken;
use App\Models\User;
use App\Services\PatientPortalService;
use App\Services\ReportAccessService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\AssertsPostgresRejects;
use Tests\TestCase;

/** Patient logins limited to their own records, and the signed/PIN-protected report links. */
class PatientPortalTest extends TestCase
{
    use AssertsPostgresRejects, RefreshDatabase;

    private array $lab;

    private Patient $ayesha;

    private Patient $bilal;

    protected function setUp(): void
    {
        parent::setUp();
        // the strict mode: the printed password expires and an own one must be chosen (the stock default is covered by EasyPortalPasswordTest)
        config(['lab.defaults' => ['portal.force_password_change' => true, 'reports.print_portal_credentials' => true] + config('lab.defaults')]);
        $this->lab = $this->createLab('Portal Lab');
        $this->ayesha = $this->asSystem(fn () => Patient::factory()->forBranch($this->lab['branch'])->create(['name' => 'Ayesha', 'dob' => '1990-05-17']));
        $this->bilal = $this->asSystem(fn () => Patient::factory()->forBranch($this->lab['branch'])->create(['name' => 'Bilal']));
    }

    public function test_issuing_a_login_creates_a_patient_user_with_a_temporary_password_and_the_patient_role(): void
    {
        $this->actingAs($this->lab['owner']);
        $issued = app(PatientPortalService::class)->issue($this->ayesha, $this->lab['owner']);

        $user = $this->asSystem(fn () => User::query()->findOrFail($issued['user']->id));
        $this->assertSame('patient', $user->account_type);
        $this->assertSame($this->lab['company']->id, $user->company_id);
        $this->assertTrue(Hash::check($issued['temp_password'], $user->password));
        $this->assertNotSame($issued['temp_password'], $user->getRawOriginal('password'));
        $this->assertTrue($issued['account']->must_change_password);
        $this->assertTrue($issued['account']->temp_password_expires_at->isFuture());

        app(PermissionRegistrar::class)->setPermissionsTeamId($this->lab['company']->id);
        $this->assertTrue($user->fresh()->hasRole('Patient'));
        $this->assertTrue($user->fresh()->can('portal.view_own'));
        $this->assertFalse($user->fresh()->can('patients.view'));
        $this->assertFalse($user->fresh()->can('reports.sign'));

        // one login per patient
        $this->expectException(\DomainException::class);
        app(PatientPortalService::class)->issue($this->ayesha, $this->lab['owner']);
    }

    public function test_first_login_flag_clears_on_password_change_and_expiry_is_detectable(): void
    {
        $this->actingAs($this->lab['owner']);
        $svc = app(PatientPortalService::class);
        $issued = $svc->issue($this->ayesha);

        $this->assertFalse($svc->temporaryPasswordExpired($issued['account']));
        $issued['account']->forceFill(['temp_password_expires_at' => now()->subMinute()])->save();
        $this->assertTrue($svc->temporaryPasswordExpired($issued['account']->fresh()));

        $new = $svc->resetPassword($issued['account']->fresh());
        $this->assertNotSame($issued['temp_password'], $new);
        $this->assertFalse($svc->temporaryPasswordExpired($issued['account']->fresh()));

        $svc->completePasswordChange($issued['account']->fresh(), 'my-own-long-password');
        $account = $issued['account']->fresh();
        $this->assertFalse($account->must_change_password);
        $this->assertNull($account->temp_password_expires_at);
        $this->assertTrue(Hash::check('my-own-long-password', DB::table('users')->where('id', $issued['user']->id)->value('password')));
    }

    public function test_a_portal_user_only_ever_sees_their_own_patient_orders_invoices_and_reports(): void
    {
        $orderA = $this->asSystem(fn () => Order::factory()->forBranch($this->lab['branch'])->create(['patient_id' => $this->ayesha->id]));
        $orderB = $this->asSystem(fn () => Order::factory()->forBranch($this->lab['branch'])->create(['patient_id' => $this->bilal->id]));
        $invA = $this->asSystem(fn () => Invoice::factory()->forBranch($this->lab['branch'])->create(['patient_id' => $this->ayesha->id]));
        $this->asSystem(fn () => Invoice::factory()->forBranch($this->lab['branch'])->create(['patient_id' => $this->bilal->id]));
        $reportA = $this->asSystem(fn () => Report::factory()->state(['company_id' => $this->lab['company']->id, 'order_id' => $orderA->id])->create());
        $this->asSystem(fn () => Report::factory()->state(['company_id' => $this->lab['company']->id, 'order_id' => $orderB->id])->create());

        $this->actingAs($this->lab['owner']);
        $issued = app(PatientPortalService::class)->issue($this->ayesha);
        $this->assertSame(2, Patient::query()->count(), 'staff still see everyone');

        Auth::forgetGuards();
        $this->actingAs($this->asSystem(fn () => User::query()->findOrFail($issued['user']->id)));
        app()->forgetInstance(CurrentTenant::class);

        $this->assertSame([$this->ayesha->id], Patient::query()->pluck('id')->all());
        $this->assertNull(Patient::query()->find($this->bilal->id));
        $this->assertSame([$orderA->id], Order::query()->pluck('id')->all());
        $this->assertSame([$invA->id], Invoice::query()->pluck('id')->all());
        $this->assertSame([$reportA->id], Report::query()->pluck('id')->all());
    }

    public function test_a_portal_user_with_a_disabled_account_sees_nothing(): void
    {
        $this->actingAs($this->lab['owner']);
        $issued = app(PatientPortalService::class)->issue($this->ayesha);
        $issued['account']->update(['is_active' => false]);

        $this->actingAs($this->asSystem(fn () => User::query()->findOrFail($issued['user']->id)));
        app()->forgetInstance(CurrentTenant::class);
        $this->assertSame(0, Patient::query()->count());
    }

    public function test_account_integrity_one_login_per_patient_and_same_company_only(): void
    {
        $other = $this->createLab('Other');
        $foreignPatient = $this->asSystem(fn () => Patient::factory()->forBranch($other['branch'])->create());

        $this->actingAs($this->lab['owner']);
        $issued = app(PatientPortalService::class)->issue($this->ayesha);

        $this->assertPgRejects(fn () => $this->asSystem(fn () => PatientPortalAccount::factory()->state(['company_id' => $this->lab['company']->id, 'patient_id' => $this->ayesha->id, 'user_id' => $this->lab['owner']->id])->create()), 'patient_portal_accounts_patient_uq');
        $this->assertPgRejects(fn () => $this->asSystem(fn () => PatientPortalAccount::factory()->state(['company_id' => $this->lab['company']->id, 'patient_id' => $foreignPatient->id, 'user_id' => $this->lab['owner']->id])->create()), 'violates foreign key');
        $this->assertPgRejects(fn () => DB::table('patient_portal_accounts')->where('id', $issued['account']->id)->update(['temp_password_expires_at' => null]), 'patient_portal_accounts_check');
        $this->assertPgRejects(fn () => DB::table('users')->where('id', $this->lab['owner']->id)->update(['account_type' => 'robot']), 'account_type');
        // account_type is not mass-assignable
        $u = new User(['name' => 'x', 'email' => 'x@y.test', 'password' => 'secret-password', 'account_type' => 'patient']);
        $this->assertNull($u->account_type);
    }

    // ---- signed report links ------------------------------------------------------------------------------------

    private function finalReport(): Report
    {
        $order = $this->asSystem(fn () => Order::factory()->forBranch($this->lab['branch'])->create(['patient_id' => $this->ayesha->id]));

        return $this->asSystem(fn () => Report::factory()->final($this->lab['owner'])->state(['company_id' => $this->lab['company']->id, 'order_id' => $order->id])->create());
    }

    public function test_only_a_hash_of_the_link_secret_is_stored_and_the_link_resolves_without_a_tenant(): void
    {
        $this->actingAs($this->lab['owner']);
        $svc = app(ReportAccessService::class);
        $issued = $svc->issue($this->finalReport(), ['verify'], by: $this->lab['owner']);

        [$id, $secret] = explode('.', $issued['link_key']);
        $stored = DB::table('report_access_tokens')->where('id', $id)->first();
        $this->assertSame(hash('sha256', $secret), trim($stored->token_hash));
        $this->assertStringNotContainsString($secret, json_encode($stored));
        $this->assertArrayNotHasKey('token_hash', $issued['token']->toArray());

        Auth::forgetGuards(); // the visitor is anonymous
        app()->forgetInstance(CurrentTenant::class);
        $found = $svc->locate($issued['link_key']);
        $this->assertSame($id, $found?->id);
        $this->assertNull($svc->locate($id.'.'.str_repeat('x', 40)));
        $this->assertNull($svc->locate('garbage'));
        $this->assertTrue($svc->authorise($found, 'verify'));
        $this->assertFalse($svc->authorise($found, 'download'), 'scope not granted');
        $this->assertSame(1, $found->fresh()->access_count);
    }

    public function test_expired_and_revoked_links_stop_working(): void
    {
        $this->actingAs($this->lab['owner']);
        $svc = app(ReportAccessService::class);
        $report = $this->finalReport();

        $expired = $svc->issue($report, ['verify'], now()->subMinute());
        $this->assertNull($svc->locate($expired['link_key']));

        $live = $svc->issue($report, ['verify']);
        $this->assertNotNull($svc->locate($live['link_key']));
        $svc->revoke($live['token'], $this->lab['owner']);
        $this->assertNull($svc->locate($live['link_key']));
    }

    public function test_pin_and_dob_gate_the_report_and_wrong_answers_lock_the_link(): void
    {
        $this->actingAs($this->lab['owner']);
        $svc = app(ReportAccessService::class);
        $issued = $svc->issue($this->finalReport(), ['verify', 'view'], requireDob: true, withPin: true);
        $token = $issued['token'];

        $this->assertTrue($svc->authorise($token, 'verify'), 'verification needs no proof');
        $this->assertFalse($svc->authorise($token, 'view', $issued['pin'], '1990-05-18'), 'wrong date of birth');
        $this->assertFalse($svc->authorise($token, 'view', '000000', '1990-05-17'), 'wrong pin');
        $this->assertTrue($svc->authorise($token, 'view', $issued['pin'], '1990-05-17'));
        $this->assertSame(0, $token->fresh()->failed_attempts, 'success resets the counter');

        for ($i = 0; $i < ReportAccessService::MAX_ATTEMPTS; $i++) {
            $svc->authorise($token, 'view', '111111', '1990-05-17');
        }
        $this->assertTrue($token->fresh()->locked_until->isFuture());
        $this->assertFalse($svc->authorise($token, 'view', $issued['pin'], '1990-05-17'), 'correct proof is refused while locked');
        $this->assertFalse(Hash::check('x', $token->fresh()->pin_hash ?? ''));
    }

    public function test_tokens_are_tenant_scoped_for_staff_and_cannot_cross_companies(): void
    {
        $this->actingAs($this->lab['owner']);
        $issued = app(ReportAccessService::class)->issue($this->finalReport());

        $other = $this->createLab('Other');
        $this->actingAs($other['owner']);
        $this->assertSame(0, ReportAccessToken::query()->count());

        $this->assertPgRejects(fn () => DB::table('report_access_tokens')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $other['company']->id, 'report_id' => $issued['token']->report_id,
            'token_hash' => hash('sha256', 'x'), 'expires_at' => now()->addDay(),
        ]), 'violates foreign key');
        $this->assertPgRejects(fn () => DB::table('report_access_tokens')->where('id', $issued['token']->id)->update(['scopes' => json_encode([])]), 'report_access_tokens_scopes_check');
    }
}
