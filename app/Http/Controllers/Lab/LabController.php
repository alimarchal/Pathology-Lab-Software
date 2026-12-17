<?php

namespace App\Http\Controllers\Lab;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Base of the lab modules: every GET is an Inertia page for browsers and plain JSON for `Accept: application/json` (same props),
 * every mutation answers `{message, data}` JSON or flashes + redirects back. Business rules live in services (LabRuleViolation -> 409/422).
 */
abstract class LabController extends Controller
{
    protected function allow(string $ability, mixed $arguments): void
    {
        Gate::authorize($ability, $arguments);
    }

    /** @param  array<string, mixed>  $props */
    protected function page(Request $request, string $component, array $props): Response|JsonResponse
    {
        return $request->expectsJson() ? response()->json($props) : Inertia::render($component, $props);
    }

    /** @param  array<string, mixed>  $data */
    protected function done(Request $request, string $message, array $data = [], int $status = 200): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json(['message' => $message, 'data' => $data], $status) : back()->with('success', $message);
    }

    protected function perPage(Request $request, int $default = 25): int
    {
        return max(1, min((int) $request->integer('per_page', $default), 100));
    }
}
