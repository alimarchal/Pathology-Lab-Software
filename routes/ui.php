<?php

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
|--------------------------------------------------------------------------
| UI-only routes (no backend logic)
|--------------------------------------------------------------------------
| /ui-kit renders every shared UI component for visual QA. Local environment only: the routes do not exist in production/testing.
*/
if (app()->environment('local')) {
    Route::middleware('auth')->prefix('ui-kit')->group(function () {
        Route::get('/', fn () => Inertia::render('UiKit'))->name('ui-kit');
        Route::get('/errors/{status}', fn (int $status) => Inertia::render('Errors/Error', ['status' => $status])->toResponse(request())->setStatusCode(in_array($status, [403, 404, 419, 500, 503], true) ? $status : 404))
            ->whereIn('status', ['403', '404', '419', '500', '503'])->name('ui-kit.error');
        // Deterministic 422 for the form-kit demo (shape = Laravel validation errors).
        Route::post('/demo-422', fn () => response()->json(['message' => 'The email field must be a valid email address.', 'errors' => ['email' => ['The email field must be a valid email address.'], 'note' => ['The note field is required.']]], 422));
    });
}
