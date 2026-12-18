<?php

namespace App\Http\Controllers\Insurance;

use App\Http\Controllers\Lab\LabController;
use App\Services\Insurance\InsuranceSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** The owner's switch for the whole Insurance & Claims section (Settings > Insurance). Reachable while the section is off, that is the point. */
class InsuranceSettingsController extends LabController
{
    public function __construct(private readonly InsuranceSettings $settings) {}

    public function show(Request $request): Response|JsonResponse
    {
        return $this->page($request, 'Insurance/Settings', ['settings' => $this->settings->show()]);
    }

    public function update(Request $request): JsonResponse|RedirectResponse
    {
        $d = $request->validate([
            'enabled' => ['sometimes', 'boolean'], 'alert_days' => ['sometimes', 'integer', 'between:1,60'],
            'preauth_validity_days' => ['sometimes', 'integer', 'between:1,180'], 'submission_window_days' => ['sometimes', 'integer', 'between:1,365'],
        ]);
        $s = $this->settings->update($d, $request->user());

        return $this->done($request, ($d['enabled'] ?? null) === true ? 'Insurance & claims is on.' : (($d['enabled'] ?? null) === false ? 'Insurance & claims is off. Nothing was deleted.' : 'Saved.'), $s);
    }
}
