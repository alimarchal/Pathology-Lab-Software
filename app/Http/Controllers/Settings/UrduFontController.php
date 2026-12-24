<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\Access\EffectivePermissions;
use App\Services\Lab\LabAudit;
use App\Services\Reports\Pdf\NastaliqText;
use App\Support\Fonts\UrduFonts;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings > Urdu font. The company picks the font used on every screen and every printed document (settings.update); each person may
 * override it for their own screens while the company allows it. Stored in the existing `settings` table; both changes are audited.
 */
class UrduFontController extends Controller
{
    public function __construct(private readonly LabAudit $audit, private readonly CurrentTenant $tenant, private readonly EffectivePermissions $effective) {}

    public function show(Request $request): Response|JsonResponse
    {
        $user = $request->user();
        $company = UrduFonts::company();
        $props = [
            'catalog' => UrduFonts::catalog(),
            'sample' => UrduFonts::SAMPLE,
            'print_fonts' => UrduFonts::printFonts(),
            'print_shaper' => NastaliqText::available(),
            'default' => UrduFonts::DEFAULT,
            'company' => $company,
            'mine' => ['choice' => UrduFonts::userChoice($user), 'effective' => UrduFonts::forUser($user)],
            'can_company' => in_array('settings.update', $this->effective->names($user), true),
        ];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Settings/UrduFont', $props);
    }

    /** Company font (and whether people may pick their own). Needs settings.update. `font: null` resets to the default. */
    public function updateCompany(Request $request): JsonResponse|RedirectResponse
    {
        $d = $request->validate([
            'font' => ['sometimes', 'nullable', 'string', Rule::in(UrduFonts::ids())],
            'user_override' => ['sometimes', 'boolean'],
            'enabled' => ['sometimes', 'boolean'],
            'print_font' => ['sometimes', 'nullable', 'string', Rule::in(UrduFonts::printFonts())],
            'print_spacing' => ['sometimes', 'string', Rule::in(array_keys(UrduFonts::SPACINGS))],
        ]);

        $old = UrduFonts::company();
        $new = ['font' => array_key_exists('font', $d) ? UrduFonts::normalise($d['font']) : $old['font'], 'user_override' => (bool) ($d['user_override'] ?? $old['user_override']), 'enabled' => (bool) ($d['enabled'] ?? $old['enabled']),
            'print_font' => array_key_exists('print_font', $d) ? $d['print_font'] : $old['print_font'], 'print_spacing' => $d['print_spacing'] ?? $old['print_spacing']];
        $row = UrduFonts::write(UrduFonts::KEY, $new);
        UrduFonts::forget($request->user());

        if ($old !== $new) {
            $this->audit->custom((string) $this->tenant->companyId(), null, 'urdu_font.company_changed', 'setting', (string) $row->id, $old, $new);
        }

        return $this->done($request, 'Urdu font saved.', $new);
    }

    /** The signed-in person's own font; `font: null` goes back to the company font. */
    public function updateMine(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $d = $request->validate(['font' => ['nullable', 'string', Rule::in(UrduFonts::ids())]]);

        $company = UrduFonts::company();

        if (! $company['user_override'] || ! $company['enabled']) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Your lab uses one Urdu font for everyone.', 'reason' => 'user_override_off'], 409)
                : back()->with('error', 'Your lab uses one Urdu font for everyone.');
        }

        $old = UrduFonts::userChoice($user);
        $new = $d['font'] ?? null;
        $key = UrduFonts::userKey($user->id);

        if ($new === null) {
            UrduFonts::erase($key);
        } else {
            UrduFonts::write($key, ['font' => $new]);
        }

        UrduFonts::forget($user);

        if ($old !== $new) {
            $this->audit->custom((string) $this->tenant->companyId(), null, 'urdu_font.user_changed', 'user', $user->id, ['font' => $old], ['font' => $new]);
        }

        return $this->done($request, $new === null ? 'Back to the company font.' : 'Urdu font saved.', ['choice' => $new, 'effective' => UrduFonts::forUser($user)]);
    }

    /** @param  array<string, mixed>  $data */
    private function done(Request $request, string $message, array $data): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json(['message' => $message, 'data' => $data]) : back()->with('success', $message);
    }
}
