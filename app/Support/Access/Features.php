<?php

namespace App\Support\Access;

use App\Services\Messaging\WhatsApp\WhatsAppService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;

/**
 * The central registry of owner-switchable FEATURES (finer than plan modules, which are sold per plan). A feature is ON unless the
 * owner switched it off in Settings > Features (stored as `features.<key>` = false in `settings`). A feature that is off blocks every
 * permission it owns for everybody (see EffectivePermissions), so menus, hub cards, palette entries, order-screen fields and routes
 * vanish without an `if` per screen. ModuleCatalog and EffectivePermissions stay the single source of truth for "may this user do X":
 * this registry only feeds them.
 *
 * Runtime features (WhatsApp, AI) are not stored here: they are on only when their integration is configured and switched on in its own
 * settings; ask `Features::whatsapp()` / `AiSettings::isActive()`.
 */
final class Features
{
    /**
     * key => label, hint, the permission groups ("referrers" = every referrers.*) and exact permission names the feature owns.
     *
     * @var array<string, array{label: string, hint: string, groups: list<string>, permissions: list<string>}>
     */
    public const SWITCHABLE = [
        'ranges_import' => ['label' => 'Reference range import', 'hint' => 'Bulk import of your own sourced reference ranges (Settings > Catalog).', 'groups' => [], 'permissions' => ['catalog.ranges_import']],
        'imaging' => ['label' => 'Imaging and narrative reports', 'hint' => 'X-ray, ultrasound, ECG and histopathology reporting.', 'groups' => ['imaging'], 'permissions' => []],
        'transfers' => ['label' => 'Sample transfers between branches', 'hint' => 'Manifests, courier notes and the Transfers tab.', 'groups' => [], 'permissions' => ['samples.transfer', 'samples.receive_transfer']],
        'referrers' => ['label' => 'Referring doctors', 'hint' => 'Referrer list, order field and referral reports.', 'groups' => ['referrers'], 'permissions' => []],
        'coupons' => ['label' => 'Coupons and discount codes', 'hint' => 'Coupon list and the coupon field on the order.', 'groups' => ['coupons'], 'permissions' => []],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::SWITCHABLE);
    }

    /** Does this feature own the permission? */
    public static function owns(string $feature, string $permission): bool
    {
        $def = self::SWITCHABLE[$feature] ?? null;

        if ($def === null) {
            return false;
        }

        return in_array($permission, $def['permissions'], true) || in_array(strstr($permission, '.', true) ?: $permission, $def['groups'], true);
    }

    /** @param list<string> $off feature keys the company switched off */
    public static function permissionOff(string $permission, array $off): bool
    {
        foreach ($off as $feature) {
            if (self::owns($feature, $permission)) {
                return true;
            }
        }

        return false;
    }

    /** Is the optional feature switched on for this company? (default yes) */
    public static function enabled(string $feature, ?string $companyId = null): bool
    {
        $companyId ??= app(CurrentTenant::class)->companyId();

        return ! in_array($feature, self::offFor($companyId), true);
    }

    /** @return list<string> */
    public static function offFor(?string $companyId): array
    {
        if ($companyId === null) {
            return [];
        }

        return self::parseOff(DB::table('settings')->where('company_id', $companyId)->whereNull('branch_id')->where('key', 'like', 'features.%')->whereRaw('value::text = ?', ['false'])->pluck('key')->implode(','));
    }

    /** @return list<string> feature keys from a comma list of `features.<key>` setting keys; unknown keys are ignored */
    public static function parseOff(?string $csv): array
    {
        $out = [];

        foreach (array_filter(explode(',', (string) $csv)) as $k) {
            $key = substr($k, strlen('features.'));

            if (isset(self::SWITCHABLE[$key])) {
                $out[] = $key;
            }
        }

        return array_values(array_unique($out));
    }

    /** WhatsApp is a feature only when the integration is configured (keys present, not switched off in .env) AND switched on in settings. */
    public static function whatsapp(): bool
    {
        static $memo = [];
        $company = (string) app(CurrentTenant::class)->companyId();

        if ($company === '') {
            return false;
        }

        if (app()->runningUnitTests()) {
            return app(WhatsAppService::class)->active();   // tests flip settings between calls: never memoise there
        }

        return $memo[$company] ??= app(WhatsAppService::class)->active();
    }

    /** What the UI needs to know: switchable features with their state, plus the runtime ones. @return array<string, bool> */
    public static function flags(): array
    {
        $company = app(CurrentTenant::class)->companyId();
        $off = self::offFor($company);
        $out = [];

        foreach (self::keys() as $k) {
            $out[$k] = ! in_array($k, $off, true);
        }

        $out['whatsapp'] = $company !== null && self::whatsapp();

        return $out;
    }
}
