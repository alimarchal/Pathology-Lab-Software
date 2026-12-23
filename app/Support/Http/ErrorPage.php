<?php

namespace App\Support\Http;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Turns the framework's plain 403/404/500/503 page into `Errors/Error`, for a person who opened an address directly. Status code and headers' meaning stay. */
final class ErrorPage
{
    public static function for(Response $response, Request $request): Response
    {
        $status = $response->getStatusCode();
        $codes = config('app.debug') ? [403, 404] : [403, 404, 500, 503]; // a developer keeps the detailed 500 page
        $html = str_contains((string) $response->headers->get('Content-Type', 'text/html'), 'text/html');

        if (! in_array($status, $codes, true) || ! $request->isMethod('GET') || $request->header('X-Inertia') || $request->is('api/*', 'install', 'install/*') || $request->expectsJson() || ! $html) {
            return $response;
        }

        try {
            $user = $request->user();
            $bare = $user === null || $user->company_id === null || $user->isPortalUser() || $user->isReferrerUser();

            return Inertia::render('Errors/Error', ['status' => $status, 'bare' => $bare])->toResponse($request)->setStatusCode($status);
        } catch (Throwable) {
            return $response; // the error page itself cannot be drawn (database down ...): the plain page is still better than nothing
        }
    }
}
