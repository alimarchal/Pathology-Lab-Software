<?php

namespace Tests\Feature\Portal;

use App\Models\Party\PatientPortalAccount;
use App\Models\User;
use App\Services\PatientPortalService;
use App\Services\Reports\ReportLifecycleService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsReportFixtures;
use Tests\TestCase;

/** The stock mode: a six-digit password that keeps working, printed on the invoice and not on the lab report. */
class EasyPortalPasswordTest extends TestCase
{
    use BuildsReportFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        config(['inertia.testing.ensure_pages_exist' => false]);
        $this->lab = $this->createLab('Easy Lab');
    }

    /** @return array{0: PatientPortalAccount, 1: string, 2: object} account, login code, report */
    private function patient(): array
    {
        $x = $this->orderWithApprovedCbc($this->lab, null, ['dob' => '1990-05-17', 'phone' => '0300-1234567']);
        $report = $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalize($x['order'], $this->lab['owner']));
        $a = $this->asSystem(fn () => PatientPortalAccount::query()->withoutGlobalScopes()->where('patient_id', $x['patient']->id)->firstOrFail());

        return [$a, explode('@', $this->asSystem(fn () => User::query()->findOrFail($a->user_id)->email))[0], $report];
    }

    private function signIn(string $code, string $password, ?string $second = null)
    {
        $this->flushSession();
        Auth::forgetGuards();
        app()->forgetInstance(CurrentTenant::class);

        return $this->post('/portal/login', ['login' => $code, 'password' => $password] + ($second === null ? [] : ['second_check' => $second]));
    }

    public function test_six_digits_work_again_and_again_without_a_forced_change(): void
    {
        [$a, $code] = $this->patient();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $a->temp_password_enc);

        $this->signIn($code, $a->temp_password_enc)->assertSessionHasErrors('second_check'); // the one question, on the first sign-in only
        $this->signIn($code, $a->temp_password_enc, '4567')->assertRedirect(route('portal.home'));
        $this->get('/portal')->assertOk(); // straight to the reports, no "choose a password" page
        $this->post('/portal/logout');

        DB::table('patient_portal_accounts')->where('id', $a->id)->update(['temp_password_expires_at' => now()->subYear()]);
        $this->assertSame(0, app(PatientPortalService::class)->purgeExpiredTemporaryPasswords(), 'the printed password is not swept away');
        $this->signIn($code, $a->temp_password_enc)->assertRedirect(route('portal.home'));
    }

    public function test_the_login_prints_on_the_invoice_not_on_the_report_unless_the_lab_asks_for_it(): void
    {
        [$a, , $report] = $this->patient();
        $text = fn () => $this->pdfText($this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->regenerate($report->refresh(), false)));
        $this->assertStringNotContainsString('Online access', $text());
        $this->assertStringNotContainsString($a->temp_password_enc, $text());

        $this->actingAs($this->lab['owner'])->putJson('/settings/general', ['print_portal_credentials' => true])->assertOk()->assertJsonPath('data.settings.invoice_portal_credentials', true);
        $this->assertStringContainsString($a->temp_password_enc, $text());
        $this->assertStringNotContainsString('and a new password', $text());
    }

    public function test_the_portal_lists_the_latest_visit_first(): void
    {
        [$a, $code] = $this->patient();
        $first = DB::table('orders')->where('patient_id', $a->patient_id)->value('id');
        $second = $this->orderWithApprovedCbc($this->lab, null, [], ['patient_id' => $a->patient_id]);
        $this->inLab($this->lab, fn () => app(ReportLifecycleService::class)->finalize($second['order'], $this->lab['owner']));
        $this->asSystem(fn () => DB::table('orders')->where('id', $first)->update(['ordered_at' => now()->subMonths(2)]));

        $this->signIn($code, $a->temp_password_enc, '4567');
        $reports = $this->get('/portal')->assertOk()->viewData('page')['props']['reports'];
        $this->assertSame([$second['order']->id, $first], array_column($reports, 'order_id'));
        $this->assertNotEmpty($reports[0]['label']);
    }
}
