<?php

/*
| REST API v1 (Laravel Sanctum bearer tokens). Prefix /api comes from bootstrap/app.php, /v1 from here.
|
| Pipeline for authenticated routes: throttle:api-ip (anonymous floor) -> auth:sanctum -> api.tenant (company, branch, active user) ->
| throttle:api (per-token limit stored on the token). Data routes also need `ability:staff,patient`, which a temporary-password token
| (ability password:change only) does not have. Per-route permission: `token.permission:x.y` = token ability AND live permission.
| Errors always use App\Support\Api\ApiErrors' single JSON shape.
*/

use App\Http\Controllers\Api\V1\AccessController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\PingController;
use App\Http\Controllers\AttachmentController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('ping', PingController::class)->middleware('throttle:api-ip')->name('ping');

    Route::post('auth/login', [AuthController::class, 'login'])->middleware(['throttle:api-ip', 'throttle:api-login'])->name('auth.login');

    Route::middleware(['throttle:api-ip', 'auth:sanctum', 'api.tenant', 'throttle:api'])->group(function () {
        // allowed even while a temporary password is pending
        Route::post('auth/password', [AuthController::class, 'password'])->middleware('throttle:password-change')->name('auth.password');
        Route::delete('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        Route::middleware('ability:staff,patient')->group(function () {
            Route::get('me', [AuthController::class, 'me'])->name('me');
            Route::get('access', AccessController::class)->name('access');

            Route::get('auth/tokens', [AuthController::class, 'tokens'])->name('tokens.index');
            Route::post('auth/tokens', [AuthController::class, 'createToken'])->name('tokens.store');
            Route::delete('auth/tokens/{token}', [AuthController::class, 'revokeToken'])->whereUuid('token')->name('tokens.destroy');

            // files: kind-specific permission is checked inside the controller (token ability AND live permission)
            Route::prefix('attachments')->name('attachments.')->middleware('throttle:upload')->group(function () {
                Route::get('/', [AttachmentController::class, 'index'])->name('index');
                Route::post('/', [AttachmentController::class, 'store'])->name('store');
                Route::post('uploads', [AttachmentController::class, 'initUpload'])->name('uploads.init');
                Route::post('uploads/{attachment}/complete', [AttachmentController::class, 'completeUpload'])->whereUuid('attachment')->name('uploads.complete');
                Route::post('{attachment}/link', [AttachmentController::class, 'link'])->whereUuid('attachment')->name('link');
                Route::delete('{attachment}', [AttachmentController::class, 'destroy'])->whereUuid('attachment')->name('destroy');
            });
        });
    });
});
