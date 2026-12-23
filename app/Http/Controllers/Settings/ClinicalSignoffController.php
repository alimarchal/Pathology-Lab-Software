<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\Access\GrantGuard;
use App\Services\Catalog\ClinicalSignoffService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Settings > Clinical sign-off (Owner / Pathologist). Signing needs results.approve; the "block approval" switch is the owner's. */
class ClinicalSignoffController extends Controller
{
    public function __construct(private readonly ClinicalSignoffService $service, private readonly CurrentTenant $tenant) {}

    public function show(Request $request): Response|JsonResponse
    {
        $props = $this->payload($request);

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Settings/ClinicalSignoff', $props);
    }

    public function sign(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()->isPathologistApprover(), 403, 'Only a pathologist (results.approve) can sign off.');
        $d = $request->validate([
            'scope' => ['required', Rule::in(['all', 'department', 'unassigned'])],
            'department_id' => ['required_if:scope,department', 'nullable', 'uuid'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $s = $this->service->signOff($request->user(), $d['scope'], $d['department_id'] ?? null, $d['note'] ?? null);

        return $request->expectsJson()
            ? response()->json($this->payload($request) + ['signed' => ['ranges' => $s->ranges_signed, 'templates' => $s->templates_signed]], 201)
            : back()->with('success', "{$s->ranges_signed} range(s) and {$s->templates_signed} template(s) signed off.");
    }

    public function block(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless($this->isOwner($request), 403, 'Only the owner can change this setting.');
        $d = $request->validate(['enabled' => ['required', 'boolean']]);
        $this->service->setBlock($request->user(), (bool) $d['enabled']);

        return $request->expectsJson() ? response()->json($this->payload($request)) : back()->with('success', 'Saved.');
    }

    private function isOwner(Request $request): bool
    {
        $u = $request->user();

        return $u->hasRole(GrantGuard::OWNER_ROLE) || $u->isPlatformAdmin();
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        return $this->service->overview((string) $this->tenant->companyId()) + [
            'can_sign' => $request->user()->isPathologistApprover(),
            'can_block' => $this->isOwner($request),
        ];
    }
}
