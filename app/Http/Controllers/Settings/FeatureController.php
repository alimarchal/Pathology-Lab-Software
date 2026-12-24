<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Platform\Setting;
use App\Services\Access\EffectivePermissions;
use App\Services\Access\GrantGuard;
use App\Services\Ai\AiSettings;
use App\Services\Insurance\InsuranceSettings;
use App\Services\Lab\LabAudit;
use App\Support\Access\Features;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings > Features: the owner's on/off switches for optional parts of the product. A feature that is off disappears everywhere (menus,
 * cards, fields, search, routes); its data is never deleted. Integrations that need keys (WhatsApp, AI, Insurance) show their STATUS here and
 * are switched on in their own settings page.
 */
class FeatureController extends Controller
{
    public function __construct(private readonly LabAudit $audit, private readonly CurrentTenant $tenant, private readonly EffectivePermissions $effective) {}

    public function show(Request $request): Response|JsonResponse
    {
        $props = $this->payload($request);

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Settings/Features', $props);
    }

    public function update(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($this->canSwitch($request), 403);
        $d = $request->validate(['feature' => ['required', 'string', Rule::in(Features::keys())], 'enabled' => ['required', 'boolean']]);
        $company = (string) $this->tenant->companyId();
        $was = Features::enabled($d['feature'], $company);

        if ($was !== (bool) $d['enabled']) {
            $row = $this->tenant->runAs($company, null, fn () => Setting::put('features', 'features.'.$d['feature'], (bool) $d['enabled']));   // company-wide, never per branch
            $this->audit->custom($company, null, $d['enabled'] ? 'feature_enabled' : 'feature_disabled', 'setting', (string) $row->id, ['feature' => $d['feature'], 'enabled' => $was], ['feature' => $d['feature'], 'enabled' => (bool) $d['enabled'], 'by' => $request->user()->getKey()]);
            $this->effective->flush();   // changes what everybody may do, right now
        }

        return $request->expectsJson() ? response()->json($this->payload($request)) : back()->with('success', 'Feature saved.');
    }

    /** Only the lab's owner flips feature switches (platform staff acting for the company may too). */
    private function canSwitch(Request $request): bool
    {
        $u = $request->user();

        return $u->hasRole(GrantGuard::OWNER_ROLE) || $u->isPlatformAdmin();
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        $company = $this->tenant->companyId();
        $off = Features::offFor($company);
        $items = [];

        foreach (Features::SWITCHABLE as $key => $def) {
            $items[] = ['key' => $key, 'label' => $def['label'], 'hint' => $def['hint'], 'enabled' => ! in_array($key, $off, true)];
        }

        $ai = app(AiSettings::class);

        return [
            'features' => $items,
            'can_switch' => $this->canSwitch($request),
            'integrations' => [
                ['key' => 'whatsapp', 'active' => Features::whatsapp(), 'href' => route('integrations.index', [], false)],
                ...($request->user()->can('ai.configure') ? [['key' => 'ai', 'active' => $ai->isActive(), 'href' => route('ai.settings.show', [], false)]] : []),
                ['key' => 'insurance', 'active' => InsuranceSettings::enabled($company), 'href' => route('insurance.settings', [], false)],
            ],
        ];
    }
}
