<?php

namespace App\Http\Controllers\Feedback;

use App\Http\Controllers\Controller;
use App\Services\Feedback\FeedbackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** The patient's feedback form. No login: the link itself is the credential (unguessable, one use, expires). Shows nothing about the patient or order. */
class PublicFeedbackController extends Controller
{
    public function show(string $token, FeedbackService $svc): Response
    {
        $r = $svc->resolve($token);

        return Inertia::render('Public/Feedback', [
            'state' => $r['state'], 'lab' => $r['state'] === 'invalid' ? null : $r['request']->lab_name, 'token' => $r['state'] === 'open' ? $token : null,
        ])->toResponse(request())->header('X-Robots-Tag', 'noindex, nofollow')->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $token, FeedbackService $svc): JsonResponse
    {
        $data = $request->validate(['rating' => ['required', 'integer', 'between:1,5'], 'comment' => ['nullable', 'string', 'max:1000']]);

        if (! $svc->submit($token, (int) $data['rating'], $data['comment'] ?? null)) {
            return response()->json(['message' => 'This feedback link is no longer valid.'], 410);
        }

        return response()->json(['data' => ['thanks' => true]], 201);
    }
}
