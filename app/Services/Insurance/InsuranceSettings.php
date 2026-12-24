<?php

namespace App\Services\Insurance;

use App\Exceptions\LabRuleViolation;
use App\Models\Platform\Setting;
use App\Models\User;
use App\Services\Access\EffectivePermissions;
use App\Services\Lab\LabAudit;
use App\Support\Access\Features;
use App\Support\Access\ModuleCatalog;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/**
 * The company's own on/off switch of the Insurance & claims module (default OFF) plus its few defaults.
 *
 * "Enabled" = the plan includes the module (companies.enabled_modules; NULL = every module) AND the owner switched it on here.
 * The switch is wired into EffectivePermissions (see enabledModules()): while it is off every insurance.* / claims.* permission is blocked for
 * everybody, so menus, routes, attachments and the order-screen fields all disappear without a single `if` per screen. Data is never deleted.
 */
class InsuranceSettings
{
    public const KEY = 'insurance.enabled';

    public const DEFAULTS = ['insurance.alert_days' => 7, 'insurance.preauth_validity_days' => 15, 'insurance.submission_window_days' => 30];

    public function __construct(private readonly CurrentTenant $tenant, private readonly LabAudit $audit) {}

    /** The raw company switch (no tenant scope, so EffectivePermissions can ask it for any company). */
    public static function switchedOn(?string $companyId): bool
    {
        if ($companyId === null) {
            return false;
        }

        $value = DB::table('settings')->where('company_id', $companyId)->where('key', self::KEY)->whereNull('branch_id')->value('value');

        return $value !== null && json_decode((string) $value, true) === true;
    }

    /** Does the company's plan include the module? */
    public static function planAllows(?string $companyId): bool
    {
        if ($companyId === null) {
            return false;
        }

        $json = DB::table('companies')->where('id', $companyId)->value('enabled_modules');

        return $json === null || in_array('insurance', json_decode((string) $json, true) ?? [], true);
    }

    public static function enabled(?string $companyId = null): bool
    {
        $companyId ??= app(CurrentTenant::class)->companyId();

        return self::planAllows($companyId) && self::switchedOn($companyId);
    }

    /** @return array<string, mixed> */
    public function show(): array
    {
        $company = (string) $this->tenant->companyId();

        return [
            'enabled' => self::switchedOn($company), 'plan_allows' => self::planAllows($company), 'active' => self::enabled($company),
            'alert_days' => (int) Setting::lookup('insurance.alert_days', self::DEFAULTS['insurance.alert_days']),
            'preauth_validity_days' => (int) Setting::lookup('insurance.preauth_validity_days', self::DEFAULTS['insurance.preauth_validity_days']),
            'submission_window_days' => (int) Setting::lookup('insurance.submission_window_days', self::DEFAULTS['insurance.submission_window_days']),
        ];
    }

    /** @param  array{enabled?: bool, alert_days?: int, preauth_validity_days?: int, submission_window_days?: int}  $d */
    public function update(array $d, User $by): array
    {
        $company = (string) $this->tenant->companyId();
        if (($d['enabled'] ?? false) && ! self::planAllows($company)) {
            throw new LabRuleViolation('Insurance & claims is not part of your plan. Ask the platform administrator to include it.', 'plan_excludes_insurance', 403);
        }

        $was = self::switchedOn($company);

        $this->tenant->runAs($company, null, function () use ($d, $was, $company, $by): void {
            foreach (['alert_days', 'preauth_validity_days', 'submission_window_days'] as $k) {
                if (isset($d[$k])) {
                    Setting::put('insurance', "insurance.{$k}", (int) $d[$k]);
                }
            }
            if (array_key_exists('enabled', $d) && (bool) $d['enabled'] !== $was) {
                Setting::put('insurance', self::KEY, (bool) $d['enabled']);
                $this->audit->custom($company, null, $d['enabled'] ? 'insurance_enabled' : 'insurance_disabled', 'company', $company, ['enabled' => $was], ['enabled' => (bool) $d['enabled'], 'by' => $by->getKey()]);
                if ($d['enabled']) {
                    app(InsuranceSeeder::class)->seedDefaults($company);
                }
            }
        });

        app(EffectivePermissions::class)->flush();   // the switch changes what everybody may do, right now

        return $this->show();
    }

    /** One query for the plan list, the company's own insurance switch, the owner's switched-off features and "whoever verifies may also approve". @return array{modules: ?list<string>, features_off: list<string>, verifier_approves: bool} */
    public static function stateFor(?string $companyId): array
    {
        $row = DB::table('companies')->where('id', $companyId)->selectRaw(
            "enabled_modules, (SELECT s.value FROM settings s WHERE s.company_id = companies.id AND s.key = ? AND s.branch_id IS NULL LIMIT 1) AS insurance_switch, (SELECT string_agg(f.key, ',') FROM settings f WHERE f.company_id = companies.id AND f.branch_id IS NULL AND f.key LIKE 'features.%' AND f.value::text = 'false') AS features_off, EXISTS (SELECT 1 FROM settings v WHERE v.company_id = companies.id AND v.branch_id IS NULL AND v.key = ? AND v.value::text = 'true') AS verifier_approves",
            [self::KEY, EffectivePermissions::VERIFIER_SETTING]
        )->first();
        $plan = $row?->enabled_modules === null ? null : array_values(json_decode((string) $row->enabled_modules, true) ?? []);
        $on = $row?->insurance_switch !== null && json_decode((string) $row->insurance_switch, true) === true;

        return [
            'modules' => $on ? $plan : array_values(array_diff($plan ?? ModuleCatalog::keys(), ['insurance'])),
            'features_off' => Features::parseOff($row?->features_off),
            'verifier_approves' => (bool) ($row?->verifier_approves ?? false),
        ];
    }

    /** Does the company effectively have this plan module (plan list, insurance switch)? For code that runs without a user, such as public links. */
    public static function moduleOn(?string $companyId, string $module): bool
    {
        $modules = self::stateFor($companyId)['modules'];

        return $modules === null || in_array($module, $modules, true);
    }

    /** The modules a company effectively has, NULL = all. @return ?list<string> */
    public static function modulesFor(?string $companyId): ?array
    {
        return self::stateFor($companyId)['modules'];
    }

    /** Plan modules a company effectively has: the plan list minus the insurance module while the owner's switch is off. @param ?list<string> $plan @return ?list<string> */
    public static function effectiveModules(?string $companyId, ?array $plan): ?array
    {
        if (self::switchedOn($companyId)) {
            return $plan;
        }

        return array_values(array_diff($plan ?? ModuleCatalog::keys(), ['insurance']));
    }
}
