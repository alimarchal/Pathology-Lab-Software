<?php

namespace App\Services\Insurance;

use App\Models\Insurance\DenialReason;
use App\Models\Insurance\InsurancePlan;
use App\Models\Insurance\InsurancePolicy;
use App\Models\Insurance\Insurer;
use App\Models\Insurance\InsurerPanel;
use App\Models\Platform\Setting;
use App\Services\Access\EffectivePermissions;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/**
 * Defaults of the Insurance module. seedDefaults() runs when a company switches the module on (idempotent, adds only what is missing).
 * seedDemo() is called by DemoSeeder only: clearly fake payers (named "Sample ..."), no real insurer, no invented prices (panels carry a percentage
 * off the lab's own standard prices, never a price list of made-up numbers).
 */
class InsuranceSeeder
{
    /** code => [name, category, appealable] */
    public const DENIAL_REASONS = [
        'ELG-01' => ['Policy expired or not active on the service date', 'eligibility', false],
        'ELG-02' => ['Member not found or ID does not match', 'eligibility', true],
        'COV-01' => ['Test is not covered under this plan', 'coverage', true],
        'COV-02' => ['Annual or visit limit exhausted', 'coverage', false],
        'COV-03' => ['Waiting period not completed', 'coverage', false],
        'PRE-01' => ['Pre-authorisation missing', 'preauth', true],
        'PRE-02' => ['Pre-authorisation expired or amount exceeded', 'preauth', true],
        'DOC-01' => ['Prescription or referral missing', 'documentation', true],
        'DOC-02' => ['Documents illegible or incomplete', 'documentation', true],
        'PRC-01' => ['Price above the contracted rate', 'pricing', true],
        'PRC-02' => ['Co-pay calculated incorrectly', 'pricing', true],
        'DUP-01' => ['Duplicate claim', 'duplicate', false],
        'TFL-01' => ['Submitted after the filing deadline', 'timely_filing', false],
        'CLN-01' => ['Medical necessity not established', 'clinical', true],
        'OTH-01' => ['Other (see note)', 'other', true],
    ];

    public function __construct(private readonly CurrentTenant $tenant) {}

    /** @return int number of reason codes created */
    public function seedDefaults(string $companyId): int
    {
        return (int) $this->tenant->runAs($companyId, null, function () {
            $have = DenialReason::query()->pluck('code')->map(fn ($c) => strtolower($c))->all();
            $made = 0;
            $i = 0;
            foreach (self::DENIAL_REASONS as $code => [$name, $category, $appealable]) {
                $i++;
                if (in_array(strtolower($code), $have, true)) {
                    continue;
                }
                DenialReason::query()->create(['code' => $code, 'name' => $name, 'category' => $category, 'is_appealable' => $appealable, 'sort_order' => $i * 10]);
                $made++;
            }

            return $made;
        });
    }

    /**
     * Mock payers for the demo lab, so screenshots and the walk-through have something to show. Switches the module on for that company.
     *
     * @return array{insurers: int}
     */
    public function seedDemo(string $companyId): array
    {
        DB::table('companies')->where('id', $companyId)->exists() || throw new \RuntimeException('Unknown company.');
        // the demo company gets the module (plan list untouched when it already has one)
        $this->tenant->runAs($companyId, null, function () use ($companyId): void {
            Setting::put('insurance', InsuranceSettings::KEY, true);
            $plan = DB::table('companies')->where('id', $companyId)->value('enabled_modules');
            if ($plan !== null && ! in_array('insurance', json_decode((string) $plan, true) ?? [], true)) {
                DB::table('companies')->where('id', $companyId)->update(['enabled_modules' => json_encode([...(json_decode((string) $plan, true) ?? []), 'insurance'])]);
            }
        });
        app(EffectivePermissions::class)->flush();
        $this->seedDefaults($companyId);

        return $this->tenant->runAs($companyId, null, function () {
            $made = 0;
            $samples = [
                ['SAMPLE-PVT', 'Sample Private Health Insurance', 'private_insurer', 'percent', 20, 'per_test', 30, 30],
                ['SAMPLE-TPA', 'Sample TPA Services', 'tpa', 'fixed', 100, 'threshold', 45, 21],
                ['SAMPLE-GOV', 'Sample Government Health Scheme', 'government_scheme', 'none', 0, 'never', 60, 60],
            ];
            foreach ($samples as [$code, $name, $kind, $copayType, $copay, $preauth, $credit, $window]) {
                if (Insurer::query()->whereRaw('lower(code) = ?', [strtolower($code)])->exists()) {
                    continue;
                }
                $insurer = Insurer::query()->create(['code' => $code, 'name' => $name, 'kind' => $kind, 'notes' => 'Demo data - not a real contract.']);
                $panel = InsurerPanel::query()->create([
                    'insurer_id' => $insurer->id, 'code' => $code.'-P1', 'name' => $name.' - standard panel', 'effective_from' => now()->startOfYear()->toDateString(),
                    'discount_percent' => $kind === 'government_scheme' ? 10 : 5, 'copay_type' => $copayType, 'copay_value' => $copay, 'preauth_policy' => $preauth,
                    'preauth_threshold' => $preauth === 'threshold' ? 5000 : null, 'credit_period_days' => $credit, 'submission_window_days' => $window,
                    'submission_cadence' => $kind === 'government_scheme' ? 'weekly' : 'monthly',
                ]);
                $plan = InsurancePlan::query()->create(['panel_id' => $panel->id, 'code' => 'STD', 'name' => 'Standard', 'annual_limit' => 100000]);
                InsurancePolicy::query()->create(['plan_id' => $plan->id, 'policy_no' => 'DEMO-'.$code, 'holder_name' => 'Sample Employer (Pvt) Ltd', 'employer_name' => 'Sample Employer (Pvt) Ltd',
                    'valid_from' => now()->startOfYear()->toDateString(), 'valid_to' => now()->endOfYear()->toDateString()]);
                $made++;
            }

            return ['insurers' => $made];
        });
    }
}
