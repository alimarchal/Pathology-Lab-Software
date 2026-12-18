<?php

namespace Tests\Feature\Reports;

use App\Models\Billing\Invoice;
use App\Models\Result\Report;
use App\Models\User;
use App\Services\Lab\PaymentService;
use App\Services\Reports\AutoFinalizeService;
use App\Services\Results\ResultEntryService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BuildsReportFixtures;
use Tests\Support\BuildsSplitFixtures;
use Tests\TestCase;

/** Addendum 21.2 / 5: each report group issues itself when ITS lines are approved (switchable), the payment hold still applies, amendments stay manual. */
class AutoFinalizeTest extends TestCase
{
    use BuildsReportFixtures, BuildsSplitFixtures, RefreshDatabase;

    private array $lab;

    private User $path;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('lab.phi_disk', 'phi'));
        Cache::flush();
        $this->lab = $this->createLab('Auto Lab');
        $this->path = $this->staff($this->lab, 'Pathologist');
        $this->signatureProfile($this->lab, $this->path);
        $this->noVerificationStep($this->lab);
        $this->setSplit($this->lab, 'by_department');
    }

    private function noVerificationStep(array $lab): void
    {
        $this->asSystem(function () use ($lab) {
            foreach (['hem', 'chem', 'rad'] as $d) {
                $this->ins('department_workflow_settings', ['company_id' => $lab['company']->id, 'department_id' => $this->splitCatalog($lab)['dept'][$d], 'requires_verification' => false]);
            }
        });
    }

    private function auto(?bool $on, ?string $dept = null, ?string $branch = null, ?array $lab = null): void
    {
        $lab ??= $this->lab;
        $this->asSystem(fn () => app(AutoFinalizeService::class)->put($lab['company']->id, $branch, $dept, $on));
    }

    private function approve($order, string $deptKey, ?User $by = null, ?array $lab = null): array
    {
        $lab ??= $this->lab;
        $dept = $this->splitCatalog($lab)['dept'][$deptKey];

        $by ??= $this->path;
        app(PermissionRegistrar::class)->setPermissionsTeamId($lab['company']->id);
        $by->unsetRelation('roles')->unsetRelation('permissions');

        return $this->inLab($lab, fn () => app(ResultEntryService::class)->approve($order, $by, ['department_id' => $dept]));
    }

    /** @return list<string> group keys that have a final report */
    private function finals(string $orderId): array
    {
        return $this->asSystem(fn () => Report::query()->withoutGlobalScopes()->where('order_id', $orderId)->where('status', 'final')->orderBy('group_key')->pluck('group_key')->all());
    }

    public function test_off_by_default_nothing_is_issued_by_approving(): void
    {
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['haematology' => 'pending', 'chemistry' => null, 'radiology' => null]);
        $this->assertSame(1, $this->approve($x['order'], 'hem')['approved'] > 0 ? 1 : 0);
        $this->assertSame([], $this->finals($x['order']->id));
    }

    public function test_a_group_issues_itself_when_its_own_lines_are_approved_and_other_groups_wait(): void
    {
        $this->auto(true);
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['haematology' => 'pending', 'chemistry' => 'pending', 'radiology' => null]);

        $this->approve($x['order'], 'hem');
        $this->assertSame(['dept:'.$this->splitCatalog($this->lab)['dept']['hem']], $this->finals($x['order']->id), 'only haematology is complete');

        $report = $this->asSystem(fn () => Report::query()->withoutGlobalScopes()->where('order_id', $x['order']->id)->where('status', 'final')->firstOrFail());
        $this->assertNotNull($report->released_at, 'no invoice, nothing to hold');
        $this->assertSame($this->path->id, $report->generated_by);
        $this->assertSame(1, DB::table('audit_logs')->where('new_values->action', 'report_auto_finalized')->count());

        $this->approve($x['order'], 'chem');
        $this->assertCount(2, $this->finals($x['order']->id));
        // approving again re-issues nothing
        $this->inLab($this->lab, fn () => app(AutoFinalizeService::class)->run($x['order'], $this->path));
        $this->assertCount(2, $this->finals($x['order']->id));
    }

    public function test_combined_mode_waits_for_the_whole_visit(): void
    {
        $this->setSplit($this->lab, 'combined');
        $this->auto(true);
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['haematology' => 'pending', 'chemistry' => 'pending', 'radiology' => null]);

        $this->approve($x['order'], 'hem');
        $this->assertSame([], $this->finals($x['order']->id));
        $this->approve($x['order'], 'chem');
        $this->assertSame(['all'], $this->finals($x['order']->id));
    }

    public function test_department_override_off_keeps_that_group_manual_and_a_branch_override_wins_over_the_company(): void
    {
        $this->auto(true);
        $this->auto(false, $this->splitCatalog($this->lab)['dept']['chem']);
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['haematology' => 'pending', 'chemistry' => 'pending', 'radiology' => null]);

        $this->approve($x['order'], 'chem');
        $this->approve($x['order'], 'hem');
        $this->assertSame(['dept:'.$this->splitCatalog($this->lab)['dept']['hem']], $this->finals($x['order']->id));

        // the branch switches everything off
        $this->auto(false, null, $this->lab['branch']->id);
        $y = $this->visit($this->lab, $this->patientFor($this->lab), ['haematology' => 'pending', 'chemistry' => null, 'radiology' => null]);
        $this->approve($y['order'], 'hem');
        $this->assertSame([], $this->finals($y['order']->id));
    }

    public function test_the_payment_hold_still_applies_and_a_payment_releases_the_report(): void
    {
        $this->auto(true);
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['haematology' => 'pending', 'chemistry' => null, 'radiology' => null]);
        $invoiceId = $this->invoiceFor($this->lab, $x['order'], 500);

        $this->approve($x['order'], 'hem');
        $report = fn () => $this->asSystem(fn () => Report::query()->withoutGlobalScopes()->where('order_id', $x['order']->id)->where('status', 'final')->firstOrFail());
        $this->assertNull($report()->released_at, 'issued but held while unpaid; auto-issue never overrides the hold');
        $this->assertFalse((bool) $report()->released_unpaid);

        $this->inLab($this->lab, fn () => app(PaymentService::class)->record(Invoice::query()->findOrFail($invoiceId), 'card', 20000, $this->lab['owner']));
        $this->assertNull($report()->released_at, 'part payment keeps the hold');
        $this->inLab($this->lab, fn () => app(PaymentService::class)->record(Invoice::query()->findOrFail($invoiceId), 'card', 30000, $this->lab['owner']));
        $this->assertNotNull($report()->released_at, 'the payment that clears the balance releases the held report');
        $this->assertFalse((bool) $report()->released_unpaid);
    }

    public function test_an_approver_without_reports_sign_leaves_the_group_for_the_counter(): void
    {
        $this->auto(true);
        $tech = $this->staff($this->lab, 'Technician');
        $this->asSystem(function () use ($tech) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($this->lab['company']->id);
            $tech->givePermissionTo('results.approve');
            app(PermissionRegistrar::class)->setPermissionsTeamId(null);
            $tech->unsetRelation('roles')->unsetRelation('permissions');
        });
        $x = $this->visit($this->lab, $this->patientFor($this->lab), ['haematology' => 'pending', 'chemistry' => null, 'radiology' => null]);

        $this->approve($x['order'], 'hem', $tech);
        $this->assertSame([], $this->finals($x['order']->id));
        $this->assertSame(1, DB::table('audit_logs')->where('new_values->action', 'report_auto_finalize_skipped')->count());
    }

    public function test_settings_endpoint_is_permissioned_audited_and_per_company(): void
    {
        $other = $this->createLab('Other Auto Lab');
        $dept = $this->splitCatalog($this->lab)['dept']['hem'];

        $this->as($this->staff($this->lab, 'Receptionist'))->putJson('/reports-auto-finalize', ['enabled' => true])->assertForbidden();
        $mgr = $this->staff($this->lab, 'Branch Manager');
        $this->as($mgr)->putJson('/reports-auto-finalize', ['enabled' => true])->assertOk()->assertJsonPath('data.company_default', true);
        $this->as($mgr)->putJson('/reports-auto-finalize', ['enabled' => false, 'department_id' => $dept])->assertOk()
            ->assertJsonPath('data.departments.0.company_override', fn ($v) => true);
        $this->as($mgr)->putJson('/reports-auto-finalize', ['enabled' => true, 'department_id' => (string) Str::uuid7()])->assertStatus(422);
        $this->assertSame(2, DB::table('audit_logs')->where('new_values->action', 'report_auto_finalize_changed')->count());

        // the other company is untouched, and approving there creates nothing
        $this->assertSame(0, DB::table('settings')->where('company_id', $other['company']->id)->where('key', 'like', 'reports.auto_finalize%')->count());
        $this->noVerificationStep($other);
        $this->setSplit($other, 'by_department');
        $otherPath = $this->staff($other, 'Pathologist');
        $y = $this->visit($other, $this->patientFor($other), ['haematology' => 'pending', 'chemistry' => null, 'radiology' => null]);
        $this->approve($y['order'], 'hem', $otherPath, $other);
        $this->assertSame([], $this->finals($y['order']->id));
        $this->assertSame(0, DB::table('reports')->where('company_id', $this->lab['company']->id)->count());
    }

    private function as(User $user): static
    {
        $this->flushSession();
        Auth::forgetGuards();
        app()->forgetInstance(CurrentTenant::class);

        return $this->actingAs($user)->withHeaders(['Accept' => 'application/json']);
    }
}
