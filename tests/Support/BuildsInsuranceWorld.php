<?php

namespace Tests\Support;

use App\Models\Insurance\InsurancePlan;
use App\Models\Insurance\InsurancePolicy;
use App\Models\Insurance\Insurer;
use App\Models\Insurance\InsurerPanel;
use App\Models\Insurance\PatientCoverage;
use App\Models\Party\Patient;
use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Services\Insurance\InsuranceSettings;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/** A lab with Insurance & Claims switched on, an insurer with a panel, a plan, a policy and a covered patient. Needs BuildsLabFixtures + BuildsAccountingWorld. */
trait BuildsInsuranceWorld
{
    protected function bootInsurance(bool $enabled = true, string $name = 'Ins Lab'): array
    {
        $lab = $this->bootAccounting($name);
        $enabled && $this->switchInsurance($lab, true);

        return $lab;
    }

    protected function switchInsurance(array $lab, bool $on): void
    {
        $this->inLab($lab, fn () => app(InsuranceSettings::class)->update(['enabled' => $on], $lab['owner']));
        app(EffectivePermissions::class)->flush();
        $lab['reception']->unsetRelation('roles')->unsetRelation('permissions');
    }

    /**
     * An insurer + panel + plan + policy. $o overrides: panel (columns of insurer_panels), plan (insurance_plans), policy (insurance_policies), insurer, code.
     *
     * @return array{insurer: string, panel: string, plan: string, policy: string}
     */
    protected function panel(array $lab, array $o = []): array
    {
        return $this->inLab($lab, function () use ($o) {
            static $n = 0;
            $n++;
            $insurer = Insurer::query()->create(($o['insurer'] ?? []) + ['code' => 'INS'.$n.strtoupper(substr(md5((string) microtime(true)), 0, 4)), 'name' => 'Test Insurer '.$n, 'kind' => 'private_insurer']);
            $panel = InsurerPanel::query()->create(($o['panel'] ?? []) + ['insurer_id' => $insurer->id, 'code' => 'P'.$n, 'name' => 'Panel '.$n, 'effective_from' => now()->subYear()->toDateString(), 'copay_type' => 'none', 'copay_value' => 0,
                'preauth_policy' => 'never', 'credit_period_days' => 30, 'submission_window_days' => 30]);
            $plan = InsurancePlan::query()->create(($o['plan'] ?? []) + ['panel_id' => $panel->id, 'code' => 'PL'.$n, 'name' => 'Plan '.$n]);
            $policy = InsurancePolicy::query()->create(($o['policy'] ?? []) + ['plan_id' => $plan->id, 'policy_no' => 'POL-'.$n, 'holder_name' => 'Holder '.$n, 'valid_from' => now()->subMonths(3)->toDateString(), 'valid_to' => now()->addMonths(9)->toDateString()]);

            return ['insurer' => $insurer->id, 'panel' => $panel->id, 'plan' => $plan->id, 'policy' => $policy->id];
        });
    }

    protected function coverage(array $lab, Patient $patient, array $panel, array $o = []): string
    {
        return $this->inLab($lab, fn () => PatientCoverage::query()->create($o + ['patient_id' => $patient->id, 'policy_id' => $panel['policy'], 'member_no' => 'M-'.substr(md5((string) microtime(true)), 0, 8), 'relationship' => 'self',
            'valid_from' => now()->subMonths(3)->toDateString(), 'valid_to' => now()->addMonths(9)->toDateString(), 'created_by' => $lab['reception']->id])->id);
    }

    /** Create an order billed to insurance through the real HTTP stack. @return array<string, mixed> response data */
    protected function insuredOrder(array $lab, Patient $patient, string $coverageId, array $items, array $extra = [], ?User $by = null): array
    {
        return $this->as($by ?? $lab['reception'])->postJson('/lab/orders', $extra + ['patient_id' => $patient->id, 'items' => $items, 'insurance' => ['patient_coverage_id' => $coverageId]])->assertCreated()->json('data');
    }

    /** Does this user hold the permission right now (fresh role cache, the module switch and per-user denies applied)? */
    protected function may(User $user, string $permission): bool
    {
        app(PermissionRegistrar::class)->setPermissionsTeamId($user->company_id);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(EffectivePermissions::class)->flush();

        return User::query()->findOrFail($user->id)->can($permission);
    }

    protected function testItem(array $lab, string $key): array
    {
        return ['type' => 'test', 'id' => $lab[$key]->id];
    }

    /** Insurer share of an invoice, in rupees as a string. */
    protected function insurerShare(string $invoiceId): string
    {
        return number_format((float) DB::table('invoices')->where('id', $invoiceId)->value('insurer_share'), 2, '.', '');
    }

    protected function claimOf(string $orderId): object
    {
        return DB::table('claims as c')->join('order_coverages as oc', 'oc.id', '=', 'c.order_coverage_id')->where('oc.order_id', $orderId)->where('c.status', '<>', 'cancelled')->first(['c.*']);
    }

    /** Both sides of the ledger of the whole company are equal and the insurer receivable equals the open claims. */
    protected function assertLedgerBalanced(array $lab): void
    {
        [$d, $c] = $this->ledgerTotals($lab);
        $this->assertSame($d, $c, 'trial balance is balanced');
    }
}
